<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Location;
use App\Models\Member;
use App\Models\Season;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class AllocationExpiryTest extends TestCase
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

    private function setupSeason(): array
    {
        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $user = User::create(['name' => 'Member', 'email' => 'member@example.test', 'password' => 'password']);
        $member = Member::create(['id' => $user->id, 'first_name' => 'First', 'last_name' => 'Last']);
        $season = Season::create(['name' => 'Season', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'allocation_expiry_days' => 2]);
        $season->owners()->attach($owner);
        $enrollment = $season->memberSeasons()->create(['member_id' => $member->id]);
        $location = Location::create(['name' => 'Garden']);
        $unit = $location->units()->create(['code' => 'A']);
        $unitSeason = $season->unitSeasons()->create(['unit_id' => $unit->id]);

        return [$owner, $season, $enrollment, $unitSeason];
    }

    private function allocation($enrollment, $unitSeason, string $status, string $createdAt, string $symbol): Allocation
    {
        $allocation = Allocation::create([
            'member_season_id' => $enrollment->id, 'unit_season_id' => $unitSeason->id,
            'status' => $status, 'amount_due' => '100.00', 'variable_symbol' => $symbol,
        ]);
        $allocation->forceFill(['created_at' => $createdAt])->save();

        return $allocation;
    }

    public function test_preview_and_expiry_preserve_recent_paid_and_partially_settled_allocations(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14)->setTime(12, 0));
        [$owner, $season, $enrollment, $unitSeason] = $this->setupSeason();
        $eligible = $this->allocation($enrollment, $unitSeason, 'pending', '2026-12-12 12:00:00', '1');
        $recent = $this->allocation($enrollment, $unitSeason, 'pending', '2026-12-12 12:00:01', '2');
        $partial = $this->allocation($enrollment, $unitSeason, 'pending', '2026-12-01 12:00:00', '3');
        $confirmed = $this->allocation($enrollment, $unitSeason, 'confirmed', '2026-12-01 12:00:00', '4');
        $paid = $this->allocation($enrollment, $unitSeason, 'paid', '2026-12-01 12:00:00', '5');
        $free = $this->allocation($enrollment, $unitSeason, 'pending', '2026-12-01 12:00:00', '6');
        $free->update(['amount_due' => 0]);
        $payment = DB::table('payments')->insertGetId(['external_id' => 'manual', 'paid_at' => '2026-12-01', 'amount' => 5, 'source' => 'manual']);
        DB::table('settlements')->insert(['payment_id' => $payment, 'allocation_id' => $partial->id, 'amount' => 5]);
        $url = "/api/seasons/{$season->id}/allocation-expiry";

        $this->actingAs($owner, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonCount(1, 'allocations')->assertJsonPath('allocations.0.id', $eligible->id)
            ->assertJsonPath('unchecked_payments', 0);
        $this->postJson($url, ['allocation_ids' => [$eligible->id]])->assertOk()->assertJsonPath('cancelled', 1);
        $this->assertSame('cancelled', $eligible->fresh()->status);
        foreach ([$recent, $partial, $confirmed, $paid, $free] as $allocation) {
            $this->assertSame($allocation->status, $allocation->fresh()->status);
        }
    }

    public function test_import_blocks_until_examined_and_stale_preview_never_cancels(): void
    {
        [$owner, $season, $enrollment, $unitSeason] = $this->setupSeason();
        $allocation = $this->allocation($enrollment, $unitSeason, 'pending', '2020-01-01 00:00:00', '123');
        $url = "/api/seasons/{$season->id}/allocation-expiry";
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertJsonCount(1, 'allocations');

        $pricing = User::create(['name' => 'Pricing', 'email' => 'pricing@example.test', 'password' => 'password']);
        $pricing->forceFill(['is_pricing_manager' => true])->save();
        $csv = "ID pohybu;Datum;Objem;Měna;VS;Typ\n123;01.01.2026;5,00;CZK;999;Příjem\n";
        $file = UploadedFile::fake()->createWithContent('payments.csv', $csv);
        $this->actingAs($pricing, 'sanctum')->postJson('/api/payments/import', ['file' => $file])->assertOk()->assertJsonPath('imported', 1);
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertJsonPath('unchecked_payments', 1);
        $this->postJson($url, ['allocation_ids' => [$allocation->id]])->assertStatus(409)->assertJsonPath('code', 'unchecked_payments');
        $this->actingAs($pricing, 'sanctum')->postJson('/api/payments/settle')->assertOk()->assertJsonPath('unmatched', 1);
        $this->assertNotNull(DB::table('payments')->where('external_id', '123')->value('settlement_checked_at'));
        $duplicate = UploadedFile::fake()->createWithContent('payments.csv', $csv);
        $this->postJson('/api/payments/import', ['file' => $duplicate])->assertOk()->assertJsonPath('duplicates', 1);
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertJsonPath('unchecked_payments', 0);
        $allocation->update(['status' => 'confirmed']);
        $this->postJson($url, ['allocation_ids' => [$allocation->id]])->assertStatus(409)->assertJsonPath('code', 'preview_changed');
        $this->assertSame('confirmed', $allocation->fresh()->status);
    }

    public function test_expiry_requires_owner_and_enabled_deadline(): void
    {
        [$owner, $season, $enrollment, $unitSeason] = $this->setupSeason();
        $allocation = $this->allocation($enrollment, $unitSeason, 'pending', '2020-01-01 00:00:00', '1');
        $url = "/api/seasons/{$season->id}/allocation-expiry";
        $this->getJson($url)->assertUnauthorized();
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $this->actingAs($other, 'sanctum')->getJson($url)->assertForbidden();
        $this->postJson($url, ['allocation_ids' => [$allocation->id]])->assertForbidden();
        $season->update(['allocation_expiry_days' => null]);
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertJsonPath('enabled', false)->assertJsonCount(0, 'allocations');
        $this->postJson($url, ['allocation_ids' => [$allocation->id]])->assertStatus(409)->assertJsonPath('code', 'expiry_disabled');
        $this->assertSame('pending', $allocation->fresh()->status);
    }

    public function test_only_previewed_ids_are_cancelled_and_new_settlements_invalidate_preview(): void
    {
        [$owner, $season, $enrollment, $unitSeason] = $this->setupSeason();
        $first = $this->allocation($enrollment, $unitSeason, 'pending', '2020-01-01 00:00:00', '1');
        $second = $this->allocation($enrollment, $unitSeason, 'pending', '2020-01-01 00:00:00', '2');
        $url = "/api/seasons/{$season->id}/allocation-expiry";
        $this->actingAs($owner, 'sanctum')->getJson($url)->assertJsonCount(2, 'allocations');
        $payment = DB::table('payments')->insertGetId(['external_id' => 'manual', 'paid_at' => '2026-01-01', 'amount' => 1, 'source' => 'manual']);
        DB::table('settlements')->insert(['payment_id' => $payment, 'allocation_id' => $first->id, 'amount' => 1]);
        $this->postJson($url, ['allocation_ids' => [$first->id, $second->id]])->assertStatus(409)->assertJsonPath('code', 'preview_changed');
        $this->assertSame('pending', $second->fresh()->status);
        $third = $this->allocation($enrollment, $unitSeason, 'pending', '2020-01-01 00:00:00', '3');
        $this->postJson($url, ['allocation_ids' => [$second->id]])->assertOk()->assertJsonPath('cancelled', 1);
        $this->assertSame('pending', $third->fresh()->status);
    }

    public function test_season_deadline_can_be_set_and_disabled_and_rejects_invalid_values(): void
    {
        [$owner, $season] = $this->setupSeason();
        $url = "/api/seasons/{$season->id}";
        $data = ['name' => 'Season', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31'];
        $this->actingAs($owner, 'sanctum')->putJson($url, $data + ['allocation_expiry_days' => 0])->assertUnprocessable()
            ->assertJsonValidationErrors('allocation_expiry_days');
        $this->putJson($url, $data + ['allocation_expiry_days' => 3])->assertOk()->assertJsonPath('season.allocation_expiry_days', 3);
        $this->putJson($url, $data + ['allocation_expiry_days' => null])->assertOk()->assertJsonPath('season.allocation_expiry_days', null);
    }
}
