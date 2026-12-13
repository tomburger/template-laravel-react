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

class MemberSeasonMapTest extends TestCase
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

    private function member(string $email, string $first, string $last): Member
    {
        $user = User::create(['name' => $first, 'email' => $email, 'password' => 'password']);

        return Member::create(['id' => $user->id, 'first_name' => $first, 'last_name' => $last]);
    }

    private function season(string $name, string $status): Season
    {
        return Season::create(['name' => $name, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => $status]);
    }

    public function test_map_shows_active_names_and_availability_without_payment_or_cancelled_details(): void
    {
        $viewer = $this->member('viewer@example.test', 'View', 'Er');
        $first = $this->member('first@example.test', 'Alice', 'Grower');
        $second = $this->member('second@example.test', 'Bob', 'Grower');
        $former = $this->member('former@example.test', 'Former', 'Grower');
        $season = $this->season('Season', 'open');
        $season->memberSeasons()->create(['member_id' => $viewer->id]);
        $location = Location::create(['name' => 'Garden']);
        $occupied = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => 'A'])->id]);
        $free = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => 'B'])->id]);
        $location->units()->create(['code' => 'C']);
        foreach ([[$first, 'pending', '1'], [$second, 'paid', '2'], [$former, 'cancelled', '3']] as [$member, $status, $symbol]) {
            $enrollment = $season->memberSeasons()->create(['member_id' => $member->id]);
            Allocation::create(['member_season_id' => $enrollment->id, 'unit_season_id' => $occupied->id,
                'status' => $status, 'amount_due' => 100, 'variable_symbol' => $symbol]);
        }

        $this->actingAs($viewer->user, 'sanctum')->getJson("/api/user/seasons/{$season->id}/units")->assertOk()
            ->assertJsonPath('can_allocate', true)
            ->assertJsonPath('locations.0.units.0.availability', 'occupied')
            ->assertJsonPath('locations.0.units.0.occupants', ['Grower Alice', 'Grower Bob'])
            ->assertJsonPath('locations.0.units.1.availability', 'available')
            ->assertJsonPath('locations.0.units.1.unit_season_id', $free->id)
            ->assertJsonPath('locations.0.units.2.availability', 'not_enrolled')
            ->assertDontSee('Former Grower')
            ->assertJsonMissingPath('locations.0.units.0.amount_due')
            ->assertJsonMissingPath('locations.0.units.0.variable_symbol');
    }

    public function test_map_requires_enrollment_and_an_open_or_reserved_season(): void
    {
        $member = $this->member('member@example.test', 'Member', 'One');
        $other = $this->member('other@example.test', 'Other', 'Two');
        $season = $this->season('Season', 'open');
        $season->memberSeasons()->create(['member_id' => $member->id]);
        $url = "/api/user/seasons/{$season->id}/units";
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs($other->user, 'sanctum')->getJson($url)->assertForbidden();
        $this->actingAs($member->user, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('can_allocate', true);
        $season->update(['status' => 'reserved']);
        $this->getJson($url)->assertOk()->assertJsonPath('can_allocate', false);
        $this->postJson("/api/user/seasons/{$season->id}/allocations", ['unit_season_id' => 1])->assertStatus(409);
        $this->actingAs($other->user, 'sanctum')->getJson($url)->assertForbidden();
        $this->actingAs($member->user, 'sanctum');
        foreach (['closed', 'preparation'] as $status) {
            $season->update(['status' => $status]);
            $this->getJson($url)->assertStatus(409);
        }
    }

    public function test_season_list_includes_only_enrolled_reserved_seasons_and_all_open_seasons(): void
    {
        $member = $this->member('member@example.test', 'Member', 'One');
        $open = $this->season('Open', 'open');
        $reserved = $this->season('Reserved', 'reserved');
        $hidden = $this->season('Other reserved', 'reserved');
        $closed = $this->season('Closed', 'closed');
        foreach ([$reserved, $closed] as $season) {
            $season->memberSeasons()->create(['member_id' => $member->id]);
        }
        $response = $this->actingAs($member->user, 'sanctum')->getJson('/api/user/seasons')->assertOk()->assertJsonCount(2, 'seasons');
        $this->assertEqualsCanonicalizing([$open->id, $reserved->id], array_column($response->json('seasons'), 'id'));
        $response->assertJsonMissing(['id' => $hidden->id])->assertJsonMissing(['id' => $closed->id]);
    }

    public function test_existing_active_allocation_makes_map_read_only(): void
    {
        $member = $this->member('member@example.test', 'Member', 'One');
        $season = $this->season('Season', 'open');
        $enrollment = $season->memberSeasons()->create(['member_id' => $member->id]);
        $location = Location::create(['name' => 'Garden']);
        $unit = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => 'A'])->id]);
        $allocation = Allocation::create(['member_season_id' => $enrollment->id, 'unit_season_id' => $unit->id,
            'status' => 'confirmed', 'amount_due' => 100, 'variable_symbol' => '1']);
        $this->actingAs($member->user, 'sanctum')->getJson("/api/user/seasons/{$season->id}/units")
            ->assertOk()->assertJsonPath('can_allocate', false);
        $allocation->update(['status' => 'cancelled']);
        $this->getJson("/api/user/seasons/{$season->id}/units")->assertOk()
            ->assertJsonPath('can_allocate', true)->assertJsonPath('locations.0.units.0.availability', 'available')
            ->assertJsonPath('locations.0.units.0.occupants', []);
    }

    public function test_inconsistent_cross_season_allocation_does_not_expose_a_name(): void
    {
        $viewer = $this->member('viewer@example.test', 'View', 'Er');
        $outsider = $this->member('outsider@example.test', 'Private', 'Person');
        $season = $this->season('Season', 'open');
        $other = $this->season('Other', 'open');
        $season->memberSeasons()->create(['member_id' => $viewer->id]);
        $foreign = $other->memberSeasons()->create(['member_id' => $outsider->id]);
        $location = Location::create(['name' => 'Garden']);
        $unit = $season->unitSeasons()->create(['unit_id' => $location->units()->create(['code' => 'A'])->id]);
        Allocation::create(['member_season_id' => $foreign->id, 'unit_season_id' => $unit->id,
            'status' => 'pending', 'amount_due' => 100, 'variable_symbol' => '1']);
        $this->actingAs($viewer->user, 'sanctum')->getJson("/api/user/seasons/{$season->id}/units")->assertOk()
            ->assertJsonPath('locations.0.units.0.availability', 'occupied')
            ->assertJsonPath('locations.0.units.0.occupants', [])
            ->assertDontSee('Private Person')->assertDontSee('Person Private');
    }
}
