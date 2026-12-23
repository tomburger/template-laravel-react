<?php

namespace Tests\Feature;

use App\Models\Allocation;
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

class AllocationSwapSnapshotTest extends TestCase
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
        $season = Season::create(['name' => 'Season', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
        $location = Location::create(['name' => 'Garden']);
        $allocations = [];
        foreach (['A', 'B'] as $code) {
            $user = User::create(['name' => $code, 'email' => "$code@example.test", 'password' => 'password']);
            Member::create(['id' => $user->id, 'first_name' => $code, 'last_name' => 'Grower']);
            $memberSeason = $season->memberSeasons()->create(['member_id' => $user->id]);
            $unit = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => $code])->id, 'category' => $code]);
            $allocations[] = Allocation::create([
                'member_season_id' => $memberSeason->id, 'unit_season_id' => $unit->id,
                'status' => 'confirmed', 'amount_due' => '100.00', 'variable_symbol' => $user->id,
            ]);
        }
        PricingRule::create(['season_id' => $season->id, 'unit_category' => 'A', 'price' => '120.00', 'priority' => 1]);
        PricingRule::create(['season_id' => $season->id, 'unit_category' => 'B', 'price' => '150.00', 'priority' => 1]);

        return $allocations;
    }

    public function test_snapshots_capture_each_members_destination_price_and_settlements(): void
    {
        [$first, $second] = $this->fixture();
        $payment = DB::table('payments')->insertGetId([
            'external_id' => 'one', 'paid_at' => '2026-01-01', 'amount' => '100.00', 'source' => 'manual',
        ]);
        DB::table('settlements')->insert(['allocation_id' => $first->id, 'payment_id' => $payment, 'amount' => '100.00']);
        $service = app(AllocationSwapService::class);
        $firstSnapshot = $service->snapshot($first, $second);
        $secondSnapshot = $service->snapshot($second, $first);

        $this->assertSame('150.00', $firstSnapshot['new_price']);
        $this->assertSame('120.00', $secondSnapshot['new_price']);
        $this->assertSame('100.00', $firstSnapshot['settlements'][0]['amount']);
        $this->assertSame([], $secondSnapshot['settlements']);
        DB::table('settlements')->where('allocation_id', $first->id)->update(['amount' => '50.00']);
        $this->assertNotSame($firstSnapshot, $service->snapshot($first->fresh(), $second->fresh()));
    }

    public function test_rejects_ambiguous_cancelled_and_ineligible_allocations(): void
    {
        [$first, $second] = $this->fixture();
        $service = app(AllocationSwapService::class);
        $this->assertNotNull($service->snapshot($first, $second));
        $first->update(['status' => 'cancelled']);
        $this->assertNull($service->snapshot($first->fresh(), $second->fresh()));
        $first->update(['status' => 'confirmed']);
        Allocation::create([
            'member_season_id' => $second->member_season_id, 'unit_season_id' => $first->unit_season_id,
            'status' => 'pending', 'amount_due' => '100.00', 'variable_symbol' => '999',
        ]);
        $this->assertNull($service->snapshot($first->fresh(), $second->fresh()));
    }
}
