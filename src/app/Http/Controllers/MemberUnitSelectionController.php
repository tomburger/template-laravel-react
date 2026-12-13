<?php

namespace App\Http\Controllers;

use App\Http\Resources\MemberAllocationData;
use App\Models\Allocation;
use App\Models\Location;
use App\Models\Season;
use App\Services\AllocationService;
use App\Services\PricingService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MemberUnitSelectionController extends Controller
{
    /**
     * List locations, layouts and active occupants for an enrolled member.
     *
     * @endpoint
     * @authenticated
     * @urlParam season integer required The open or reserved season ID.
     */
    public function index(Request $request, Season $season, LocationLayoutController $layouts): JsonResponse
    {
        $member = $this->currentMember($request);
        abort_unless(in_array($season->status, [Season::STATUS_OPEN, Season::STATUS_RESERVED], true), 409, 'This season is not open or reserved.');
        $memberSeason = $season->memberSeasons()->where('member_id', $member->id)->first();
        abort_unless($memberSeason, 403, 'Season enrollment is required.');

        $enrollments = $season->unitSeasons()
            ->with('unit')
            ->with(['allocations' => fn ($query) => $query
                ->where('status', '!=', Allocation::STATUS_CANCELLED)
                ->whereHas('memberSeason', fn ($members) => $members->where('season_id', $season->id))
                ->with('memberSeason.member')])
            ->withExists(['allocations as occupied' => fn ($query) => $query->where('status', '!=', Allocation::STATUS_CANCELLED)])
            ->get()
            ->keyBy('unit_id');
        $locationIds = $enrollments->map(fn ($item) => $item->unit->location_id)->unique();
        $locations = Location::whereIn('id', $locationIds)->with('units')->orderBy('name')->get()
            ->map(function (Location $location) use ($enrollments, $layouts) {
                return [
                    'id' => $location->id,
                    'name' => $location->name,
                    'layout' => $layouts->layoutData($location),
                    'units' => $location->units->sortBy('code')->values()->map(function ($unit) use ($enrollments) {
                        $enrollment = $enrollments->get($unit->id);

                        return [
                            'id' => $unit->id,
                            'code' => $unit->code,
                            'category' => $enrollment ? $enrollment->category : $unit->category,
                            'unit_season_id' => $enrollment?->id,
                            'availability' => ! $enrollment ? 'not_enrolled' : ($enrollment->occupied ? 'occupied' : 'available'),
                            'occupants' => $enrollment
                                ? $enrollment->allocations->map(fn (Allocation $allocation) => $allocation->memberSeason->member->last_name.' '.$allocation->memberSeason->member->first_name)->unique()->values()
                                : [],
                        ];
                    }),
                ];
            });

        return response()->json([
            'locations' => $locations,
            'can_allocate' => $season->status === Season::STATUS_OPEN
                && ! $memberSeason->allocations()->where('status', '!=', Allocation::STATUS_CANCELLED)->exists(),
        ]);
    }

    /**
     * Allocate an available unit to the authenticated member in an open season.
     *
     * @endpoint
     * @authenticated
     * @urlParam season integer required The open season ID.
     * @bodyParam unit_season_id integer required The enrolled unit ID.
     * @responseField id integer The created allocation ID.
     * @responseField allocation object The created allocation's payment details.
     */
    public function store(Request $request, Season $season, PricingService $pricing, AllocationService $allocations): JsonResponse
    {
        $member = $this->currentMember($request);
        $data = $request->validate(['unit_season_id' => ['required', 'integer']]);

        try {
            $result = DB::transaction(function () use ($season, $member, $data, $pricing, $allocations) {
                $allocations->lockSeason($season->id);
                $season = Season::findOrFail($season->id);
                abort_unless($season->status === Season::STATUS_OPEN, 409, 'This season is no longer open.');
                $enrollment = $season->memberSeasons()->where('member_id', $member->id)->first();
                abort_unless($enrollment, 403, 'Season enrollment is required.');
                abort_if($enrollment->allocations()->where('status', '!=', Allocation::STATUS_CANCELLED)->exists(), 409, 'You already have an active allocation in this season.');
                $unit = $season->unitSeasons()->find($data['unit_season_id']);
                abort_unless($unit, 422, 'The unit is not enrolled in this season.');
                abort_if($unit->allocations()->where('status', '!=', Allocation::STATUS_CANCELLED)->exists(), 409, 'This unit is already allocated in this season.');
                $rule = $pricing->resolve($season->id, $unit->category, $enrollment->category);
                abort_unless($rule, 422, 'No pricing rule matches this unit and member.');

                $allocation = Allocation::create([
                    'member_season_id' => $enrollment->id,
                    'unit_season_id' => $unit->id,
                    'status' => Allocation::statusForRulePrice($rule->price),
                    'amount_due' => $rule->price,
                    'variable_symbol' => $allocations->nextVariableSymbol($season, $unit->unit->location),
                ]);

                $allocation->load(['memberSeason.season', 'unitSeason.unit.location']);

                return ['id' => $allocation->id, 'allocation' => MemberAllocationData::fromAllocation($allocation)];
            });
        } catch (UniqueConstraintViolationException $exception) {
            report($exception);
            return response()->json(['message' => 'The allocation could not be completed because another allocation was created. Please retry.'], 409);
        }

        return response()->json($result, 201);
    }
}
