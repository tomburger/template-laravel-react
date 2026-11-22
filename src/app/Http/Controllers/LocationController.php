<?php

namespace App\Http\Controllers;

use App\Http\Requests\LocationRequest;
use App\Models\Location;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Arr;

class LocationController extends Controller
{
    /**
     * List locations
     *
     * @endpoint
     * @authenticated
     * @responseField locations object[] List of locations with units_count
     */
    public function index(): JsonResponse
    {
        return response()->json([
            'locations' => Location::with('owners:id,name,email')->withCount('units')->orderBy('name')->get(),
        ]);
    }

    /**
     * Create location
     *
     * @endpoint
     * @authenticated
     * @bodyParam name string required Location name.
     * @bodyParam variable_symbol_code string required Unique two-digit location code.
     * @bodyParam payment_account string nullable Czech account number, optionally including a prefix.
     * @bodyParam payment_bank_code string nullable Four-digit Czech bank code.
     * @bodyParam payment_iban string nullable Recipient IBAN for QR payments.
     */
    public function store(LocationRequest $request): JsonResponse
    {
        $data = $request->validated();
        $location = DB::transaction(function () use ($data) {
            $location = Location::create(Arr::only($data, ['name', 'variable_symbol_code', 'payment_iban', 'payment_account', 'payment_bank_code']));
            $location->owners()->sync($data['owner_ids']);

            return $location;
        });

        return response()->json(['location' => $location->load('owners:id,name,email')->loadCount('units')], 201);
    }

    /**
     * Update location
     *
     * @endpoint
     * @authenticated
     * @urlParam location integer required The location ID.
     * @bodyParam name string required Location name.
     * @bodyParam variable_symbol_code string nullable Unique two-digit location code.
     * @bodyParam payment_account string nullable Czech account number, optionally including a prefix.
     * @bodyParam payment_bank_code string nullable Four-digit Czech bank code.
     * @bodyParam payment_iban string nullable Recipient IBAN for QR payments.
     */
    public function update(LocationRequest $request, Location $location): JsonResponse
    {
        $data = $request->validated();
        DB::transaction(function () use ($location, $data) {
            $location->update(Arr::only($data, ['name', 'variable_symbol_code', 'payment_iban', 'payment_account', 'payment_bank_code']));
            if (isset($data['owner_ids'])) {
                $location->owners()->sync($data['owner_ids']);
            }
        });

        return response()->json(['location' => $location->load('owners:id,name,email')->loadCount('units')]);
    }

    /**
     * Delete location
     *
     * A location with units cannot be deleted.
     *
     * @endpoint
     * @authenticated
     * @urlParam location integer required The location ID.
     */
    public function destroy(Location $location): JsonResponse
    {
        if ($location->units()->exists()) {
            return response()->json(['message' => 'Location has units and cannot be deleted'], 409);
        }

        $location->delete();

        return response()->json(['message' => 'Location deleted']);
    }
}
