<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\AllocationSwapRequest;
use App\Models\Location;
use App\Models\Member;
use App\Models\PricingRule;
use App\Models\Season;
use App\Models\User;
use App\Services\AllocationSwapService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

class AllocationSwapTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $app['config']->set('cache.limiter', 'array');
        $this->mockConsoleOutput = false;

        return $app;
    }

    private function fixture(): array
    {
        $season = Season::create([
            'name' => 'Season', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open',
        ]);
        $location = Location::create(['name' => 'Garden']);
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $season->owners()->attach($owner);
        $members = [];
        $allocations = [];
        foreach (['A', 'B', 'C'] as $code) {
            $user = User::create(['name' => "User $code", 'email' => strtolower($code).'@example.test', 'password' => 'password']);
            $member = Member::create(['id' => $user->id, 'first_name' => "Member $code", 'last_name' => 'Grower']);
            $memberSeason = $season->memberSeasons()->create(['member_id' => $member->id]);
            $unit = $season->unitSeasons()->create([
                'unit_id' => $location->units()->create(['code' => $code])->id,
                'category' => $code,
            ]);
            $allocations[$code] = Allocation::create([
                'member_season_id' => $memberSeason->id,
                'unit_season_id' => $unit->id,
                'status' => 'confirmed',
                'amount_due' => '100.00',
                'variable_symbol' => (string) $user->id,
            ]);
            $members[$code] = $user;
        }
        PricingRule::create(['season_id' => $season->id, 'unit_category' => 'A', 'priority' => 1, 'price' => '120.00']);
        PricingRule::create(['season_id' => $season->id, 'unit_category' => 'B', 'priority' => 1, 'price' => '150.00']);
        PricingRule::create(['season_id' => $season->id, 'unit_category' => 'C', 'priority' => 1, 'price' => '180.00']);

        return [$season, $owner, $members, $allocations];
    }

    private function propose(User $proposer, Allocation $allocation, Allocation $recipientAllocation): AllocationSwapRequest
    {
        $this->actingAs($proposer, 'sanctum');
        $map = $this->getJson("/api/allocations/{$allocation->id}/switch")->assertOk();
        $swap = collect($map->json('location.units'))->firstWhere('swap.allocation_id', $recipientAllocation->id)['swap'];
        $response = $this->postJson("/api/allocations/{$allocation->id}/swaps", [
            'recipient_allocation_id' => $recipientAllocation->id,
            'proposer_fingerprint' => $swap['proposer_fingerprint'],
            'recipient_fingerprint' => $swap['recipient_fingerprint'],
        ])->assertCreated();

        return AllocationSwapRequest::findOrFail($response->json('request.id'));
    }

    private function settle(Allocation $allocation, string $externalId, string $amount): int
    {
        $paymentId = DB::table('payments')->insertGetId([
            'external_id' => $externalId,
            'paid_at' => '2026-01-01',
            'amount' => $amount,
            'source' => 'manual',
        ]);
        DB::table('settlements')->insert([
            'payment_id' => $paymentId, 'allocation_id' => $allocation->id, 'amount' => $amount,
        ]);

        return $paymentId;
    }

    public function test_proposer_creates_request_recipient_reviews_on_map_and_both_prices_apply_on_acceptance(): void
    {
        [$season, , $members, $allocations] = $this->fixture();
        $first = $allocations['A'];
        $second = $allocations['B'];
        $firstPayment = $this->settle($first, 'first-payment', '100.00');
        $secondPayment = $this->settle($second, 'second-payment', '130.00');
        $request = $this->propose($members['A'], $first, $second);

        $this->assertSame(AllocationSwapRequest::STATUS_PENDING, $request->status);
        $this->actingAs($members['B'], 'sanctum')
            ->getJson('/api/user/allocation-swaps')
            ->assertOk()
            ->assertJsonPath('requests.0.direction', 'incoming')
            ->assertJsonPath('requests.0.proposer_unit', 'A')
            ->assertJsonPath('requests.0.recipient_unit', 'B');
        $this->getJson("/api/allocation-swaps/{$request->id}")
            ->assertOk()
            ->assertJsonPath('location.units.0.highlight', 'swap_proposer')
            ->assertJsonPath('location.units.1.highlight', 'swap_recipient')
            ->assertJsonPath('proposer.new_price', '150.00')
            ->assertJsonPath('recipient.new_price', '120.00');

        $this->postJson("/api/allocation-swaps/{$request->id}/accept")
            ->assertOk()
            ->assertJsonPath('allocations.0.status', 'pending')
            ->assertJsonPath('allocations.1.status', 'confirmed');
        $this->assertSame($second->unit_season_id, $first->fresh()->unit_season_id);
        $this->assertSame($first->unit_season_id, $second->fresh()->unit_season_id);
        $this->assertSame('150.00', $first->fresh()->amount_due);
        $this->assertSame('120.00', $second->fresh()->amount_due);
        $this->assertSame((string) $first->variable_symbol, $first->fresh()->variable_symbol);
        $this->assertDatabaseHas('settlements', ['payment_id' => $firstPayment, 'allocation_id' => $first->id, 'amount' => 100]);
        $this->assertDatabaseHas('settlements', ['payment_id' => $secondPayment, 'allocation_id' => $second->id, 'amount' => 120]);
        $this->assertSame(AllocationSwapRequest::STATUS_ACCEPTED, $request->fresh()->status);
        $this->assertSame($season->id, $request->season_id);
    }

    public function test_overlapping_proposals_are_allowed_but_invalidated_after_one_is_accepted(): void
    {
        [, , $members, $allocations] = $this->fixture();
        $first = $this->propose($members['A'], $allocations['A'], $allocations['B']);
        $overlap = $this->propose($members['C'], $allocations['C'], $allocations['A']);

        $this->actingAs($members['B'], 'sanctum')
            ->postJson("/api/allocation-swaps/{$first->id}/accept")
            ->assertOk();
        $this->assertSame(AllocationSwapRequest::STATUS_INVALIDATED, $overlap->fresh()->status);
        $this->actingAs($members['A'], 'sanctum')
            ->getJson("/api/allocation-swaps/{$overlap->id}")
            ->assertStatus(409);
    }

    public function test_changed_price_or_payment_invalidates_a_pending_request(): void
    {
        [, , $members, $allocations] = $this->fixture();
        $paymentId = $this->settle($allocations['A'], 'stale-payment', '100.00');
        $request = $this->propose($members['A'], $allocations['A'], $allocations['B']);
        DB::table('payments')->where('id', $paymentId)->update(['amount' => '99.00']);

        $this->actingAs($members['A'], 'sanctum')
            ->getJson('/api/user/allocation-swaps')
            ->assertOk()
            ->assertJsonCount(0, 'requests');
        $this->assertSame(AllocationSwapRequest::STATUS_INVALIDATED, $request->fresh()->status);

        $second = $this->propose($members['A'], $allocations['A'], $allocations['B']);
        PricingRule::where('season_id', $allocations['A']->unitSeason->season_id)
            ->where('unit_category', 'B')
            ->update(['price' => '151.00']);
        $this->actingAs($members['B'], 'sanctum')
            ->postJson("/api/allocation-swaps/{$second->id}/accept")
            ->assertStatus(409);
        $this->assertSame(AllocationSwapRequest::STATUS_INVALIDATED, $second->fresh()->status);
        $this->assertSame($allocations['A']->unit_season_id, $allocations['A']->fresh()->unit_season_id);
    }

    public function test_recipient_can_reject_proposer_can_withdraw_and_only_old_pending_requests_are_removable_by_owners(): void
    {
        [$season, $owner, $members, $allocations] = $this->fixture();
        $rejected = $this->propose($members['A'], $allocations['A'], $allocations['B']);
        $this->actingAs($members['A'], 'sanctum')
            ->postJson("/api/allocation-swaps/{$rejected->id}/reject")
            ->assertForbidden();
        $this->actingAs($members['B'], 'sanctum')
            ->postJson("/api/allocation-swaps/{$rejected->id}/reject")
            ->assertOk();
        $this->assertSame(AllocationSwapRequest::STATUS_REJECTED, $rejected->fresh()->status);

        $withdrawn = $this->propose($members['A'], $allocations['A'], $allocations['B']);
        $this->actingAs($members['B'], 'sanctum')
            ->postJson("/api/allocation-swaps/{$withdrawn->id}/withdraw")
            ->assertForbidden();
        $this->actingAs($members['A'], 'sanctum')
            ->postJson("/api/allocation-swaps/{$withdrawn->id}/withdraw")
            ->assertOk();
        $this->assertSame(AllocationSwapRequest::STATUS_WITHDRAWN, $withdrawn->fresh()->status);

        $pending = $this->propose($members['A'], $allocations['A'], $allocations['B']);
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/seasons/{$season->id}/allocation-swaps")
            ->assertOk()
            ->assertJsonPath('requests.0.can_remove', false);
        $this->deleteJson("/api/seasons/{$season->id}/allocation-swaps/{$pending->id}")
            ->assertStatus(409);
        DB::table('allocation_swap_requests')->where('id', $pending->id)->update([
            'created_at' => now()->subDays(8), 'updated_at' => now()->subDays(8),
        ]);
        $this->getJson("/api/seasons/{$season->id}/allocation-swaps")
            ->assertOk()
            ->assertJsonPath('requests.0.can_remove', true);
        $this->deleteJson("/api/seasons/{$season->id}/allocation-swaps/{$pending->id}")
            ->assertOk()
            ->assertJsonPath('status', AllocationSwapRequest::STATUS_OWNER_REMOVED);
        $this->assertSame(AllocationSwapRequest::STATUS_OWNER_REMOVED, $pending->fresh()->status);
    }

    public function test_ambiguous_recipient_plot_cannot_be_offered_for_swap(): void
    {
        [, , $members, $allocations] = $this->fixture();
        Allocation::create([
            'member_season_id' => $allocations['C']->member_season_id,
            'unit_season_id' => $allocations['B']->unit_season_id,
            'status' => 'pending',
            'amount_due' => '50.00',
            'variable_symbol' => 'another',
        ]);
        $map = $this->actingAs($members['A'], 'sanctum')
            ->getJson("/api/allocations/{$allocations['A']->id}/switch")
            ->assertOk();
        $unitB = collect($map->json('location.units'))->firstWhere('code', 'B');
        $this->assertNull($unitB['swap']);
    }

    public function test_swap_requires_both_allocations_in_the_same_location_and_season(): void
    {
        [$season, , $members, $allocations] = $this->fixture();
        $otherLocation = Location::create(['name' => 'Other Garden']);
        $otherLocationUnit = $season->unitSeasons()->create([
            'unit_id' => $otherLocation->units()->create(['code' => 'X'])->id,
            'category' => 'A',
        ]);
        $otherLocationAllocation = Allocation::create([
            'member_season_id' => $allocations['B']->member_season_id,
            'unit_season_id' => $otherLocationUnit->id,
            'status' => 'confirmed',
            'amount_due' => '100.00',
            'variable_symbol' => 'other-location',
        ]);
        $otherSeason = Season::create([
            'name' => 'Other season', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'open',
        ]);
        $otherSeasonMember = $otherSeason->memberSeasons()->create(['member_id' => $members['B']->id]);
        $otherSeasonUnit = $otherSeason->unitSeasons()->create([
            'unit_id' => $allocations['B']->unitSeason->unit_id,
            'category' => 'B',
        ]);
        $otherSeasonAllocation = Allocation::create([
            'member_season_id' => $otherSeasonMember->id,
            'unit_season_id' => $otherSeasonUnit->id,
            'status' => 'confirmed',
            'amount_due' => '100.00',
            'variable_symbol' => 'other-season',
        ]);
        $swaps = app(AllocationSwapService::class);

        $this->assertNull($swaps->snapshot($allocations['A'], $otherLocationAllocation));
        $this->assertNull($swaps->snapshot($allocations['A'], $otherSeasonAllocation));
    }

    public function test_allocation_changes_invalidate_pending_requests_and_owners_only_see_their_season_requests(): void
    {
        [$season, $owner, $members, $allocations] = $this->fixture();
        $request = $this->propose($members['A'], $allocations['A'], $allocations['B']);
        $allocations['A']->update(['amount_due' => '101.00']);

        $this->actingAs($members['A'], 'sanctum')
            ->getJson('/api/user/allocation-swaps')
            ->assertOk()
            ->assertJsonCount(0, 'requests');
        $this->assertSame(AllocationSwapRequest::STATUS_INVALIDATED, $request->fresh()->status);

        $other = User::create(['name' => 'Other owner', 'email' => 'other-owner@example.test', 'password' => 'password']);
        $this->actingAs($other, 'sanctum')
            ->getJson("/api/seasons/{$season->id}/allocation-swaps")
            ->assertForbidden();
        $this->actingAs($owner, 'sanctum')
            ->getJson("/api/seasons/{$season->id}/allocation-swaps")
            ->assertOk()
            ->assertJsonCount(0, 'requests');
    }
}
