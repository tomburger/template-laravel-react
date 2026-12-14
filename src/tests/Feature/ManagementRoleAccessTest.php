<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

class ManagementRoleAccessTest extends TestCase
{
    use RefreshDatabase;

    public function createApplication()
    {
        $app = require __DIR__ . '/../../bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $this->mockConsoleOutput = false;

        return $app;
    }

    public function test_content_manager_can_manage_content_but_not_community_or_pricing(): void
    {
        $contentManager = User::create(['name' => 'Content', 'email' => 'content@example.test', 'password' => 'password']);
        $contentManager->forceFill(['is_content_manager' => true])->save();
        $this->actingAs($contentManager, 'sanctum');

        $this->getJson('/api/members')->assertForbidden();

        $this->postJson('/api/locations', [
            'name' => 'Location',
            'variable_symbol_code' => '01',
            'owner_ids' => [$contentManager->id],
        ])->assertCreated();

        $this->postJson('/api/seasons', [
            'name' => 'Season',
            'variable_symbol_code' => '01',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'owner_ids' => [$contentManager->id],
        ])->assertCreated();

        $this->getJson('/api/users')->assertOk();
        $this->getJson('/api/members')->assertOk();
        $this->postJson('/api/members', [])->assertForbidden();
        $this->getJson('/api/pricing-rules')->assertForbidden();
        $this->getJson('/api/payments')->assertForbidden();
    }

    public function test_community_manager_can_manage_members_but_not_content_or_pricing(): void
    {
        $communityManager = User::create(['name' => 'Community', 'email' => 'community@example.test', 'password' => 'password']);
        $communityManager->forceFill(['is_community_manager' => true])->save();
        $candidate = User::create(['name' => 'Candidate', 'email' => 'candidate@example.test', 'password' => 'password']);
        $this->actingAs($communityManager, 'sanctum');

        $this->getJson('/api/members/candidates')->assertOk();
        $this->postJson('/api/members', [
            'user_id' => $candidate->id,
            'first_name' => 'Community',
            'last_name' => 'Member',
        ])->assertCreated();

        $this->postJson('/api/locations', ['name' => 'Location', 'owner_ids' => [$communityManager->id]])
            ->assertForbidden();
        $this->getJson('/api/pricing-rules')->assertForbidden();
        $this->getJson('/api/payments')->assertForbidden();
    }

    public function test_pricing_manager_can_manage_pricing_and_read_seasons_only(): void
    {
        $pricingManager = User::create(['name' => 'Pricing', 'email' => 'pricing@example.test', 'password' => 'password']);
        $pricingManager->forceFill(['is_pricing_manager' => true])->save();
        $this->actingAs($pricingManager, 'sanctum');

        $this->getJson('/api/seasons')->assertOk();
        $this->getJson('/api/payments')->assertOk()->assertJsonCount(0, 'payments');
        $this->postJson('/api/pricing-rules', ['priority' => 0, 'price' => 100])->assertCreated();

        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/members')->assertForbidden();
        $this->postJson('/api/locations', ['name' => 'Location', 'owner_ids' => [$pricingManager->id]])
            ->assertForbidden();
    }

    public function test_payment_list_requires_access_and_returns_transaction_fields_in_date_order(): void
    {
        DB::table('payments')->insert([
            [
                'external_id' => '1147608196',
                'paid_at' => '2012-07-26',
                'amount' => '-15.00',
                'currency' => 'CZK',
                'transaction_type' => 'Transfer',
                'source' => 'bank',
            ],
            [
                'external_id' => '1147608197',
                'paid_at' => '2012-07-27',
                'amount' => '-20.00',
                'currency' => 'CZK',
                'transaction_type' => 'Transfer',
                'source' => 'bank',
            ],
        ]);
        DB::table('payments')->where('external_id', '1147608197')->update([
            'paid_at_offset' => '+02:00',
            'constant_symbol' => '0558',
            'variable_symbol' => '0012345678',
            'counterparty_bank_code' => '2010',
            'instruction_id' => '2102392863',
            'comment' => 'Example',
        ]);

        $paymentId = DB::table('payments')->where('external_id', '1147608197')->value('id');
        $this->getJson('/api/payments')->assertUnauthorized();
        $this->getJson("/api/payments/{$paymentId}")->assertUnauthorized();

        $user = User::create(['name' => 'Regular', 'email' => 'regular@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum')->getJson('/api/payments')->assertForbidden();
        $this->getJson("/api/payments/{$paymentId}")->assertForbidden();

        $user->forceFill(['is_content_manager' => true])->save();
        $this->getJson('/api/payments')->assertForbidden();
        $this->getJson("/api/payments/{$paymentId}")->assertForbidden();

        $user->forceFill(['is_content_manager' => false, 'is_pricing_manager' => true])->save();
        $this->getJson("/api/payments/{$paymentId}")->assertOk()
            ->assertJsonPath('payment.external_id', '1147608197');

        $user->forceFill(['is_pricing_manager' => false, 'is_admin' => true])->save();
        $response = $this->getJson('/api/payments')->assertOk()->assertJsonCount(2, 'payments')
            ->assertJsonPath('payments.0.external_id', '1147608197')
            ->assertJsonPath('payments.0.paid_at_offset', '+02:00')
            ->assertJsonPath('payments.0.constant_symbol', '0558')
            ->assertJsonPath('payments.0.variable_symbol', '0012345678')
            ->assertJsonPath('payments.0.counterparty_bank_code', '2010')
            ->assertJsonPath('payments.0.instruction_id', '2102392863')
            ->assertJsonPath('payments.0.comment', 'Example')
            ->assertJsonPath('payments.1.external_id', '1147608196');
        $this->assertIsString($response->json('payments.0.amount'));
        $this->assertEquals(-20, (float) $response->json('payments.0.amount'));
        $this->getJson("/api/payments/{$paymentId}")->assertOk()
            ->assertExactJson(['payment' => $response->json('payments.0')]);
        $this->getJson('/api/payments/999999')->assertNotFound();

        $user->forceFill(['is_deactivated' => true])->save();
        $this->getJson('/api/payments')->assertForbidden();
        $this->getJson("/api/payments/{$paymentId}")->assertForbidden();
    }
}
