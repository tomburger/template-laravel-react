<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\MailService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Mail\Mailable;

class ProfileTest extends TestCase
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

    public function test_user_can_update_their_name_and_create_and_edit_their_member_details(): void
    {
        $user = User::create(['name' => 'Original', 'email' => 'profile@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/user/profile')->assertOk()->assertJsonPath('member', null);
        $this->putJson('/api/user/profile', ['name' => 'New name'])
            ->assertOk()->assertJsonPath('name', 'New name')->assertJsonPath('member', null);
        $this->assertNull($user->member()->first());

        $this->putJson('/api/user/profile', [
            'name' => 'New name',
            'member' => ['first_name' => 'First', 'last_name' => 'Last', 'phone_number' => '123'],
        ])->assertOk()->assertJsonPath('member.first_name', 'First');
        $user->member()->update(['category' => 'managed']);

        $this->putJson('/api/user/profile', [
            'name' => 'Updated name',
            'member' => ['first_name' => 'Updated', 'last_name' => 'Last', 'phone_number' => null],
        ])->assertOk()->assertJsonPath('member.first_name', 'Updated')->assertJsonPath('member.category', 'managed');

        $this->assertSame('Updated name', $user->fresh()->name);
        $this->assertSame('Other', $other->fresh()->name);
        $this->assertNull($other->member()->first());
    }

    public function test_user_cannot_set_member_category_or_choose_another_member(): void
    {
        $user = User::create(['name' => 'Original', 'email' => 'profile@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'other@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum');

        foreach (['category' => 'discount', 'id' => $other->id] as $field => $value) {
            $this->putJson('/api/user/profile', [
                'name' => 'Changed',
                'member' => ['first_name' => 'First', 'last_name' => 'Last', $field => $value],
            ])->assertUnprocessable();
        }

        $this->assertSame('Original', $user->fresh()->name);
        $this->assertNull($user->member()->first());
        $this->assertNull($other->member()->first());
    }

    public function test_profile_requires_authentication_and_complete_member_details(): void
    {
        $this->getJson('/api/user/profile')->assertUnauthorized();
        $this->putJson('/api/user/profile', ['name' => 'New'])->assertUnauthorized();

        $user = User::create(['name' => 'Original', 'email' => 'profile@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum')
            ->putJson('/api/user/profile', ['name' => 'Changed', 'member' => []])
            ->assertUnprocessable();
        $this->assertSame('Original', $user->fresh()->name);

        $user->forceFill(['is_deactivated' => true])->save();
        $this->getJson('/api/user/profile')->assertForbidden();
        $this->putJson('/api/user/profile', ['name' => 'Changed'])->assertForbidden();
        $this->assertSame('Original', $user->fresh()->name);
    }

    public function test_registration_can_record_explicit_privacy_consent_or_leave_it_unset(): void
    {
        $this->app->instance(MailService::class, new class extends MailService {
            public function send(string $recipientEmail, string $recipientName, Mailable $mailable): bool
            {
                return true;
            }
        });
        $registration = [
            'name' => 'New user', 'password' => 'password', 'password_confirmation' => 'password',
        ];

        $this->postJson('/api/register', $registration + [
            'email' => 'consented@example.test', 'privacy_consent' => true, 'privacy_consent_language' => 'cs',
        ])->assertCreated()->assertJsonPath('user.privacy_consent_language', 'cs')
            ->assertJsonPath('user.privacy_consent_version', User::PRIVACY_CONSENT_VERSION);
        $consented = User::where('email', 'consented@example.test')->firstOrFail();
        $this->assertNotNull($consented->privacy_consent_at);

        $this->postJson('/api/register', $registration + [
            'email' => 'not-consented@example.test', 'privacy_consent' => false,
        ])->assertCreated()->assertJsonPath('user.privacy_consent_at', null);
        $this->assertNull(User::where('email', 'not-consented@example.test')->firstOrFail()->privacy_consent_at);

        $this->postJson('/api/register', $registration + [
            'email' => 'legacy@example.test',
        ])->assertCreated()->assertJsonPath('user.privacy_consent_at', null);

        $this->postJson('/api/register', $registration + [
            'email' => 'invalid@example.test', 'privacy_consent' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('privacy_consent_language');
        $this->assertDatabaseMissing('users', ['email' => 'invalid@example.test']);
    }

    public function test_privacy_consent_requires_authentication_and_is_idempotent(): void
    {
        $this->postJson('/api/user/privacy-consent', ['privacy_consent' => true, 'language' => 'en'])->assertUnauthorized();

        $user = User::create(['name' => 'User', 'email' => 'consent@example.test', 'password' => 'password']);
        $other = User::create(['name' => 'Other', 'email' => 'other-consent@example.test', 'password' => 'password']);
        $this->actingAs($user, 'sanctum');
        $this->postJson('/api/user/privacy-consent', ['privacy_consent' => false, 'language' => 'en'])
            ->assertUnprocessable();
        $this->postJson('/api/user/privacy-consent', ['privacy_consent' => true, 'language' => 'invalid'])
            ->assertUnprocessable();
        $this->assertNull($user->fresh()->privacy_consent_at);

        $this->postJson('/api/user/privacy-consent', ['privacy_consent' => true, 'language' => 'en'])->assertOk();
        $accepted = $user->fresh();
        $this->assertNotNull($accepted->privacy_consent_at);
        $this->assertSame('en', $accepted->privacy_consent_language);
        $this->assertSame(User::PRIVACY_CONSENT_VERSION, $accepted->privacy_consent_version);
        $this->actingAs($accepted, 'sanctum');
        $this->getJson('/api/user')->assertOk()->assertJsonPath('user.privacy_consent_language', 'en')
            ->assertJsonPath('user.privacy_consent_at', $accepted->privacy_consent_at->toJSON());

        $this->travel(1)->minutes();
        $this->postJson('/api/user/privacy-consent', ['privacy_consent' => true, 'language' => 'cs'])
            ->assertOk()->assertJsonPath('privacy_consent_at', $accepted->privacy_consent_at->toJSON());
        $this->assertSame('en', $user->fresh()->privacy_consent_language);
        $this->assertNull($other->fresh()->privacy_consent_at);

        $user->forceFill(['is_deactivated' => true])->save();
        $this->actingAs($user->fresh(), 'sanctum')->postJson('/api/user/privacy-consent', [
            'privacy_consent' => true, 'language' => 'en',
        ])->assertForbidden();
    }
}
