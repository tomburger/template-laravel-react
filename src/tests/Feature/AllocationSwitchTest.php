<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Location;
use App\Models\Member;
use App\Models\PricingRule;
use App\Models\Season;
use App\Models\UnitSeason;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

class AllocationSwitchTest extends TestCase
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

    private function fixture(string $status = 'pending', string $price = '100.00'): array
    {
        $user = User::create(['name' => 'Member', 'email' => 'member@example.test', 'password' => 'password']);
        $member = Member::create(['id' => $user->id, 'first_name' => 'Alice', 'last_name' => 'Grower']);
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $season = Season::create([
            'name' => 'Season', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'status' => 'open', 'allocation_expiry_days' => 2,
        ]);
        $season->owners()->attach($owner);
        $enrollment = $season->memberSeasons()->create(['member_id' => $member->id]);
        $location = Location::create(['name' => 'Garden']);
        $current = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => 'A'])->id]);
        $destination = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => 'B'])->id]);
        $allocation = Allocation::create([
            'member_season_id' => $enrollment->id, 'unit_season_id' => $current->id,
            'status' => $status, 'amount_due' => '100.00', 'variable_symbol' => '123',
        ]);
        $rule = PricingRule::create(['season_id' => $season->id, 'priority' => 1, 'price' => $price]);

        return [$user, $owner, $season, $location, $allocation, $destination, $rule];
    }

    private function payload(Allocation $allocation, UnitSeason $destination, string $price, string $settled = '0.00'): array
    {
        return [
            'unit_season_id' => $destination->id,
            'expected_unit_season_id' => $allocation->unit_season_id,
            'expected_amount_due' => $allocation->amount_due,
            'expected_status' => $allocation->status,
            'expected_settled' => $settled,
            'expected_price' => $price,
        ];
    }

    private function settle(Allocation $allocation, string $externalId, string $paymentAmount, string $settledAmount): int
    {
        $payment = DB::table('payments')->insertGetId([
            'external_id' => $externalId, 'paid_at' => '2026-01-01',
            'amount' => $paymentAmount, 'source' => 'manual',
        ]);
        DB::table('settlements')->insert([
            'payment_id' => $payment, 'allocation_id' => $allocation->id, 'amount' => $settledAmount,
        ]);

        return $payment;
    }

    public function test_map_and_switch_require_the_member_or_season_owner_in_an_allowed_season(): void
    {
        [$member, $owner, $season, , $allocation, $destination] = $this->fixture();
        $url = "/api/allocations/{$allocation->id}/switch";
        $payload = $this->payload($allocation, $destination, '100.00');
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);

        $this->getJson($url)->assertUnauthorized();
        $this->postJson($url, $payload)->assertUnauthorized();
        $this->actingAs($other, 'sanctum')->getJson($url)->assertForbidden();
        $this->postJson($url, $payload)->assertForbidden();
        $this->actingAs($member, 'sanctum')->getJson($url)->assertOk();
        $season->update(['status' => 'reserved']);
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk();
        $this->postJson($url, $payload)->assertOk();
        $season->update(['status' => 'closed']);
        $this->getJson($url)->assertStatus(409);
        $this->postJson($url, $payload)->assertStatus(409);
        $season->update(['status' => 'preparation']);
        $this->getJson($url)->assertStatus(409);
        $allocation->update(['status' => 'cancelled']);
        $season->update(['status' => 'open']);
        $this->getJson($url)->assertStatus(409);
        $this->postJson($url, $payload)->assertStatus(409);
        $allocation->update(['status' => 'pending']);
        $member->forceFill(['is_deactivated' => true])->save();
        $this->actingAs($member, 'sanctum')->getJson($url)->assertForbidden();
    }

    public function test_map_shows_current_free_occupied_and_unenrolled_plots_without_cancelled_holders(): void
    {
        [$member, , $season, $location, $allocation, $destination] = $this->fixture();
        $otherUser = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $other = Member::create(['id' => $otherUser->id, 'first_name' => 'Bob', 'last_name' => 'Gardener']);
        $enrollment = $season->memberSeasons()->create(['member_id' => $other->id]);
        $occupied = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => 'C'])->id]);
        $location->units()->create(['code' => 'D']);
        Allocation::create([
            'member_season_id' => $enrollment->id, 'unit_season_id' => $occupied->id,
            'status' => 'confirmed', 'amount_due' => 100, 'variable_symbol' => '456',
        ]);
        Allocation::create([
            'member_season_id' => $enrollment->id, 'unit_season_id' => $destination->id,
            'status' => 'cancelled', 'amount_due' => 100, 'variable_symbol' => '789',
        ]);

        $this->actingAs($member, 'sanctum')->getJson("/api/allocations/{$allocation->id}/switch")
            ->assertOk()
            ->assertJsonPath('location.units.0.availability', 'occupied')
            ->assertJsonPath('location.units.0.current', true)
            ->assertJsonPath('location.units.0.holders', ['Grower Alice'])
            ->assertJsonPath('location.units.1.availability', 'available')
            ->assertJsonPath('location.units.1.holders', [])
            ->assertJsonPath('location.units.1.price', '100.00')
            ->assertJsonPath('location.units.2.availability', 'occupied')
            ->assertJsonPath('location.units.2.holders', ['Gardener Bob'])
            ->assertJsonPath('location.units.3.availability', 'not_enrolled');
    }

    public function test_rejects_occupied_same_plot_other_location_and_other_season_destinations(): void
    {
        [$member, , $season, , $allocation, $destination] = $this->fixture();
        $url = "/api/allocations/{$allocation->id}/switch";
        $payload = $this->payload($allocation, $destination, '100.00');
        $otherLocation = Location::create(['name' => 'Other Garden']);
        $foreign = $season->unitSeasons()->create(['unit_id' => $otherLocation->units()->create(['code' => 'X'])->id]);
        $otherSeason = Season::create(['name' => 'Other', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $otherEnrollment = $otherSeason->unitSeasons()->create(['unit_id' => $destination->unit_id]);
        Allocation::create([
            'member_season_id' => $allocation->member_season_id, 'unit_season_id' => $destination->id,
            'status' => 'pending', 'amount_due' => 100, 'variable_symbol' => '456',
        ]);

        $this->actingAs($member, 'sanctum');
        $this->postJson($url, $payload)->assertStatus(409);
        foreach ([$allocation->unit_season_id, $foreign->id, $otherEnrollment->id] as $id) {
            $this->postJson($url, array_replace($payload, ['unit_season_id' => $id]))->assertStatus(422);
        }
        $this->assertSame($allocation->unit_season_id, $allocation->fresh()->unit_season_id);
    }

    public function test_stale_preview_and_missing_pricing_leave_the_allocation_unchanged(): void
    {
        [$member, , , , $allocation, $destination, $rule] = $this->fixture();
        $url = "/api/allocations/{$allocation->id}/switch";
        $payload = $this->payload($allocation, $destination, '100.00');
        $this->actingAs($member, 'sanctum');
        foreach ([
            ['expected_unit_season_id' => 999],
            ['expected_amount_due' => '99.00'],
            ['expected_status' => 'confirmed'],
            ['expected_settled' => '1.00'],
            ['expected_price' => '99.00'],
        ] as $change) {
            $this->postJson($url, array_replace($payload, $change))->assertStatus(409);
        }
        $rule->delete();
        $this->postJson($url, $payload)->assertStatus(422);
        $this->assertSame($allocation->unit_season_id, $allocation->fresh()->unit_season_id);
        $this->assertSame('100.00', $allocation->fresh()->amount_due);
    }

    public function test_increased_price_keeps_recorded_payments_and_shows_only_the_outstanding_balance(): void
    {
        [$member, , , , $allocation, $destination] = $this->fixture('confirmed', '150.00');
        $payment = $this->settle($allocation, 'first', '100.00', '100.00');

        $this->actingAs($member, 'sanctum')->postJson(
            "/api/allocations/{$allocation->id}/switch",
            $this->payload($allocation, $destination, '150.00', '100.00')
        )->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame($destination->id, $allocation->fresh()->unit_season_id);
        $this->assertSame('150.00', $allocation->fresh()->amount_due);
        $this->assertSame('123', $allocation->fresh()->variable_symbol);
        $this->assertDatabaseHas('settlements', ['payment_id' => $payment, 'allocation_id' => $allocation->id, 'amount' => 100]);
        $this->getJson('/api/user/allocations')->assertOk()->assertJsonPath('allocations.0.outstanding', '50.00');
    }

    public function test_pending_allocation_uses_destination_category_pricing_and_remains_pending_when_partially_paid(): void
    {
        [$member, , $season, , $allocation, $destination] = $this->fixture('pending', '100.00');
        $destination->update(['category' => 'Large']);
        PricingRule::create(['season_id' => $season->id, 'unit_category' => 'Large', 'priority' => 2, 'price' => '120.00']);
        $payment = $this->settle($allocation, 'partial', '40.00', '40.00');
        $url = "/api/allocations/{$allocation->id}/switch";

        $this->actingAs($member, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonPath('location.units.1.price', '120.00');
        $this->postJson($url, $this->payload($allocation, $destination, '120.00', '40.00'))
            ->assertOk()->assertJsonPath('status', 'pending');
        $this->assertSame('120.00', $allocation->fresh()->amount_due);
        $this->assertDatabaseHas('settlements', ['payment_id' => $payment, 'allocation_id' => $allocation->id, 'amount' => 40]);
        $this->getJson('/api/user/allocations')->assertOk()->assertJsonPath('allocations.0.outstanding', '80.00');
    }

    public function test_decreased_price_releases_excess_payments_without_refunding(): void
    {
        [$member, , , , $allocation, $destination] = $this->fixture('confirmed', '60.00');
        $first = $this->settle($allocation, 'first', '40.00', '40.00');
        $second = $this->settle($allocation, 'second', '60.00', '60.00');

        $this->actingAs($member, 'sanctum')->postJson(
            "/api/allocations/{$allocation->id}/switch",
            $this->payload($allocation, $destination, '60.00', '100.00')
        )->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertDatabaseHas('settlements', ['payment_id' => $first, 'allocation_id' => $allocation->id, 'amount' => 40]);
        $this->assertDatabaseHas('settlements', ['payment_id' => $second, 'allocation_id' => $allocation->id, 'amount' => 20]);
        $this->assertDatabaseHas('payments', ['id' => $second, 'amount' => 60]);
        $this->getJson('/api/user/allocations')->assertOk()->assertJsonPath('allocations.0.outstanding', '0.00');
    }

    public function test_switch_to_free_plot_confirms_and_releases_all_settlements(): void
    {
        [$member, , , , $allocation, $destination] = $this->fixture('confirmed', '0.00');
        $payment = $this->settle($allocation, 'first', '100.00', '100.00');
        $this->actingAs($member, 'sanctum')->postJson(
            "/api/allocations/{$allocation->id}/switch",
            $this->payload($allocation, $destination, '0.00', '100.00')
        )->assertOk()->assertJsonPath('status', 'confirmed');
        $this->assertDatabaseMissing('settlements', ['payment_id' => $payment, 'allocation_id' => $allocation->id]);
        $this->assertDatabaseHas('payments', ['id' => $payment, 'amount' => 100]);
        $this->assertSame('0.00', $allocation->fresh()->amount_due);
    }

    public function test_manually_paid_allocation_with_changed_price_becomes_pending_without_recorded_payments(): void
    {
        [$member, , , , $allocation, $destination] = $this->fixture('paid', '80.00');
        $this->actingAs($member, 'sanctum')->postJson(
            "/api/allocations/{$allocation->id}/switch",
            $this->payload($allocation, $destination, '80.00')
        )->assertOk()->assertJsonPath('status', 'pending');
        $this->getJson('/api/user/allocations')->assertOk()->assertJsonPath('allocations.0.outstanding', '80.00');
    }

    public function test_same_price_switch_preserves_paid_status(): void
    {
        [$member, , , , $allocation, $destination] = $this->fixture('paid', '100.00');
        $this->actingAs($member, 'sanctum')->postJson(
            "/api/allocations/{$allocation->id}/switch",
            $this->payload($allocation, $destination, '100.00')
        )->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame($destination->id, $allocation->fresh()->unit_season_id);
    }

    public function test_pending_switch_restarts_unpaid_expiry(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(12, 0));
        [$member, $owner, $season, , $allocation, $destination] = $this->fixture('pending', '120.00');
        $allocation->forceFill(['created_at' => '2026-12-01 12:00:00'])->save();
        $expiryUrl = "/api/seasons/{$season->id}/allocation-expiry";
        $this->actingAs($owner, 'sanctum')->getJson($expiryUrl)->assertJsonCount(1, 'allocations');
        $this->actingAs($member, 'sanctum')->postJson(
            "/api/allocations/{$allocation->id}/switch",
            $this->payload($allocation, $destination, '120.00')
        )->assertOk()->assertJsonPath('status', 'pending');
        $this->actingAs($owner, 'sanctum')->getJson($expiryUrl)->assertJsonCount(0, 'allocations');
        $this->travel(2)->days();
        $this->getJson($expiryUrl)->assertJsonCount(1, 'allocations')
            ->assertJsonPath('allocations.0.id', $allocation->id);
    }
}
