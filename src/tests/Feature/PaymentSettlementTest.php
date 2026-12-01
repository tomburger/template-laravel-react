<?php

namespace Tests\Feature;

use App\Models\Allocation;
use App\Models\Location;
use App\Models\Member;
use App\Models\MemberSeason;
use App\Models\Season;
use App\Models\UnitSeason;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class PaymentSettlementTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require __DIR__.'/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $this->mockConsoleOutput = false;

        return $app;
    }

    private function allocation(string $symbol, string $status = 'pending', string $due = '100.00'): Allocation
    {
        $memberSeason = MemberSeason::first();
        $unitSeason = UnitSeason::first();
        if (! $memberSeason || ! $unitSeason) {
            $user = User::create(['name' => 'Member', 'email' => 'member@example.test', 'password' => 'password']);
            $member = Member::create(['id' => $user->id, 'first_name' => 'First', 'last_name' => 'Last']);
            $season = Season::create(['name' => 'Season', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
            $memberSeason = $season->memberSeasons()->create(['member_id' => $member->id]);
            $location = Location::create(['name' => 'Location']);
            $unit = $location->units()->create(['code' => 'A']);
            $unitSeason = $season->unitSeasons()->create(['unit_id' => $unit->id]);
        }

        return Allocation::create([
            'member_season_id' => $memberSeason->id, 'unit_season_id' => $unitSeason->id,
            'status' => $status, 'amount_due' => $due, 'variable_symbol' => $symbol,
        ]);
    }

    private function payment(string $id, string $amount, ?string $symbol, ?string $currency = 'CZK'): int
    {
        return DB::table('payments')->insertGetId([
            'external_id' => $id, 'paid_at' => '2026-01-01', 'amount' => $amount,
            'currency' => $currency, 'variable_symbol' => $symbol, 'source' => 'bank',
        ]);
    }

    private function pricingManager(): User
    {
        $user = User::create(['name' => 'Pricing', 'email' => 'pricing@example.test', 'password' => 'password']);
        $user->forceFill(['is_pricing_manager' => true])->save();

        return $user;
    }

    public function test_example_csv_requires_local_environment_and_pricing_access(): void
    {
        $this->app['env'] = 'local';
        $this->getJson('/api/payments/example-csv')->assertUnauthorized();
        $user = User::create(['name' => 'Regular', 'email' => 'regular@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum')->getJson('/api/payments/example-csv')->assertForbidden();
        $user->forceFill(['is_pricing_manager' => true])->save();
        $this->getJson('/api/payments/example-csv')->assertUnprocessable();
        $this->app['env'] = 'production';
        $this->getJson('/api/payments/example-csv')->assertNotFound();
    }

    public function test_example_csv_covers_scenarios_and_imports_without_changing_allocations(): void
    {
        $this->app['env'] = 'local';
        $this->allocation('001', 'pending');
        $this->allocation('002', 'paid');
        $this->allocation('003', 'cancelled');
        $response = $this->actingAs($this->pricingManager(), 'sanctum')->get('/api/payments/example-csv')->assertOk();
        $csv = $response->getContent();
        $this->assertDatabaseCount('payments', 0);
        $this->assertDatabaseCount('settlements', 0);

        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $csv);
        rewind($stream);
        $header = fgetcsv($stream, null, ';', '"', '');
        $scenarios = [];
        $symbols = [];
        while (($values = fgetcsv($stream, null, ';', '"', '')) !== false) {
            $row = array_combine($header, $values);
            $amount = BigDecimal::of(str_replace(',', '.', $row['Objem']));
            $scenarios[] = $amount->isLessThan('100') ? 'partial' : ($amount->isGreaterThan('100') ? 'overpaid' : 'full');
            $symbols[] = $row['VS'];
            $this->assertStringContainsString('SAMPLE ONLY', $row['Zpráva pro příjemce']);
        }
        fclose($stream);
        sort($scenarios);
        sort($symbols);
        $this->assertSame(['full', 'overpaid', 'partial'], $scenarios);
        $this->assertSame(['001', '002', '003'], $symbols);

        $this->postJson('/api/payments/import', ['file' => UploadedFile::fake()->createWithContent('example.csv', $csv)])
            ->assertOk()->assertJsonPath('imported', 3)->assertJsonCount(0, 'errors');
        $this->assertDatabaseCount('settlements', 0);
    }

    public function test_example_csv_handles_small_amounts_and_excludes_invalid_allocations(): void
    {
        $this->app['env'] = 'local';
        foreach (['1', '2', '3'] as $symbol) {
            $this->allocation($symbol, 'pending', '0.02');
        }
        $this->allocation('invalid', 'pending', '100.00');
        $this->allocation('4', 'pending', '0.01');
        $csv = $this->actingAs($this->pricingManager(), 'sanctum')->get('/api/payments/example-csv')->assertOk()->getContent();

        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $csv);
        rewind($stream);
        $header = fgetcsv($stream, null, ';', '"', '');
        $scenarios = [];
        while (($values = fgetcsv($stream, null, ';', '"', '')) !== false) {
            $row = array_combine($header, $values);
            $amount = BigDecimal::of(str_replace(',', '.', $row['Objem']));
            $this->assertTrue($amount->isGreaterThan('0'));
            $scenarios[] = $amount->isLessThan('0.02') ? 'partial' : ($amount->isGreaterThan('0.02') ? 'overpaid' : 'full');
        }
        fclose($stream);
        sort($scenarios);
        $this->assertSame(['full', 'overpaid', 'partial'], $scenarios);
    }

    public function test_partial_payments_confirm_only_when_fully_covered_and_excess_remains_available(): void
    {
        $allocation = $this->allocation('000123');
        $first = $this->payment('first', '40.25', '123');
        $manager = $this->pricingManager();

        $this->actingAs($manager, 'sanctum')->postJson('/api/payments/settle')
            ->assertOk()->assertJsonPath('settled', 1)->assertJsonPath('confirmed', 0);
        $this->assertSame('pending', $allocation->fresh()->status);
        $this->assertDatabaseHas('settlements', ['payment_id' => $first, 'allocation_id' => $allocation->id, 'amount' => 40.25]);
        $this->postJson('/api/payments/settle')->assertOk()->assertJsonPath('settled', 0);

        $second = $this->payment('second', '90.00', '000123');
        $this->postJson('/api/payments/settle')
            ->assertOk()->assertJsonPath('settled', 1)->assertJsonPath('confirmed', 1)->assertJsonPath('remaining', 1);
        $this->assertSame('confirmed', $allocation->fresh()->status);
        $this->assertDatabaseHas('settlements', ['payment_id' => $second, 'allocation_id' => $allocation->id, 'amount' => 59.75]);
        $this->postJson('/api/payments/settle')->assertOk()->assertJsonPath('settled', 0);

        $allocation->update(['amount_due' => '120.00']);
        $this->postJson('/api/payments/settle')->assertOk()->assertJsonPath('settled', 1)->assertJsonPath('remaining', 1);
        $this->assertDatabaseCount('settlements', 2);
        $this->assertDatabaseHas('settlements', ['payment_id' => $second, 'allocation_id' => $allocation->id, 'amount' => 79.75]);
    }

    public function test_skips_ambiguous_cancelled_unmatched_and_ineligible_transactions(): void
    {
        $ambiguousA = $this->allocation('0012');
        $ambiguousB = $this->allocation('12');
        $cancelled = $this->allocation('20', 'cancelled');
        $eligible = $this->allocation('30');
        $paid = $this->allocation('40', 'paid');
        $this->payment('ambiguous', '100', '00012');
        $this->payment('cancelled', '100', '20');
        $this->payment('unmatched', '100', '99');
        $this->payment('outgoing', '-100', '30');
        $this->payment('foreign', '100', '30', 'EUR');
        $this->payment('no-currency', '100', '30', null);
        $this->payment('paid', '100', '40');
        $this->payment('fractional', '0.009', '30');

        $this->actingAs($this->pricingManager(), 'sanctum')->postJson('/api/payments/settle')
            ->assertOk()->assertJsonPath('ambiguous', 1)->assertJsonPath('cancelled', 1)
            ->assertJsonPath('unmatched', 1)->assertJsonPath('ineligible', 3)
            ->assertJsonPath('settled', 1)->assertJsonPath('remaining', 1);
        $this->assertDatabaseCount('settlements', 1);
        $this->assertSame('pending', $ambiguousA->fresh()->status);
        $this->assertSame('pending', $ambiguousB->fresh()->status);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('pending', $eligible->fresh()->status);
        $this->assertSame('paid', $paid->fresh()->status);
    }

    public function test_uses_only_the_amount_not_already_settled_to_other_allocations(): void
    {
        $other = $this->allocation('11');
        $target = $this->allocation('22');
        $payment = $this->payment('shared', '100.00', '22');
        DB::table('settlements')->insert([
            'payment_id' => $payment, 'allocation_id' => $other->id, 'amount' => '70.00',
        ]);

        $this->actingAs($this->pricingManager(), 'sanctum')->postJson('/api/payments/settle')
            ->assertOk()->assertJsonPath('settled', 1)->assertJsonPath('confirmed', 0);
        $this->assertDatabaseHas('settlements', ['payment_id' => $payment, 'allocation_id' => $target->id, 'amount' => 30]);
        $this->assertSame('pending', $target->fresh()->status);
        $this->postJson('/api/payments/settle')->assertOk()->assertJsonPath('settled', 0);
    }

    public function test_settlement_requires_pricing_access_and_prevents_deleting_settled_allocations(): void
    {
        $allocation = $this->allocation('100');
        $this->payment('partial', '30', '100');
        $this->postJson('/api/payments/settle')->assertUnauthorized();
        $regular = User::create(['name' => 'Regular', 'email' => 'regular@example.test', 'password' => 'password']);
        $this->actingAs($regular, 'sanctum')->postJson('/api/payments/settle')->assertForbidden();
        $regular->forceFill(['is_pricing_manager' => true])->save();
        $this->postJson('/api/payments/settle')->assertOk()->assertJsonPath('settled', 1);
        $regular->forceFill(['is_deactivated' => true])->save();
        $this->postJson('/api/payments/settle')->assertForbidden();

        $owner = User::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password']);
        $season = $allocation->unitSeason->season;
        $season->owners()->attach($owner);
        $this->actingAs($owner, 'sanctum')->deleteJson("/api/allocations/{$allocation->id}")->assertStatus(409);
        $this->deleteJson("/api/seasons/{$season->id}/allocations")
            ->assertOk()->assertJsonPath('deleted', 0)->assertJsonPath('retained', 1);
        $this->assertDatabaseHas('allocations', ['id' => $allocation->id]);
    }
}
