<?php

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use App\Notifications\AccessCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use ReflectionProperty;
use Tests\TestCase;

class AccountApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
    }

    public function test_registration_creates_owner_and_login_accepts_email_and_username(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Amina Kamau',
            'email' => 'AMINA@example.test',
            'username' => 'Amina_1',
            'password' => 'Strong coffee password',
            'password_confirmation' => 'Strong coffee password',
            'restaurant_name' => 'Copper Cup',
            'currency' => 'kes',
            'timezone' => 'Africa/Nairobi',
            'role' => 'staff',
        ])->assertCreated()->assertJsonPath('account.restaurants.0.role', 'owner')
            ->assertJsonPath('account.restaurants.0.currency', 'KES')
            ->assertJsonPath('account.restaurants.0.permissions.invite_roles', ['admin', 'manager', 'staff']);

        foreach (['AMINA@example.test', 'AMINA_1'] as $identifier) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => $identifier, 'password' => 'Strong coffee password',
            ])->assertOk()->assertJsonStructure(['token', 'expires_at', 'account']);
        }

        $this->assertDatabaseHas('restaurant_members', ['role' => 'owner']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login']);
    }

    public function test_anonymous_and_cross_restaurant_access_are_denied(): void
    {
        $user = User::factory()->create();
        $own = Restaurant::factory()->create();
        $other = Restaurant::factory()->create();
        $user->restaurants()->attach($own->id, ['role' => 'staff']);
        $this->getJson("/api/v1/restaurants/{$own->id}")->assertUnauthorized();

        $this->withToken($user->createToken('test', ['mobile'], now()->addHour())->plainTextToken);
        $this->getJson("/api/v1/restaurants/{$own->id}")->assertOk()->assertJsonPath('role', 'staff');
        $this->getJson("/api/v1/restaurants/{$other->id}")->assertNotFound();
        $this->getJson('/api/v1/auth/me')->assertJsonCount(1, 'account.restaurants');
        $this->postJson("/api/v1/restaurants/{$own->id}/invitations", [
            'email' => 'invitee@example.test', 'role' => 'admin',
        ])->assertForbidden();
    }

    public function test_admin_cannot_invite_admin_and_invitation_is_one_time_and_bound_to_email(): void
    {
        Notification::fake();
        $admin = User::factory()->create();
        $invitee = User::factory()->create();
        $outsider = User::factory()->create();
        $restaurant = Restaurant::factory()->create();
        $admin->restaurants()->attach($restaurant->id, ['role' => 'admin']);

        $path = "/api/v1/restaurants/{$restaurant->id}/invitations";
        $this->postJson($path, ['email' => $invitee->email, 'role' => 'admin'], $this->bearer($admin))->assertForbidden();
        $this->postJson($path, ['email' => $invitee->email, 'role' => 'manager'], $this->bearer($admin))->assertAccepted();
        $notification = Notification::sent(new AnonymousNotifiable, AccessCode::class)->sole();
        $code = new ReflectionProperty($notification, 'code');

        $path = '/api/v1/restaurant-invitations/accept';
        $data = ['invitation' => $code->getValue($notification)];
        $this->postJson($path, $data, $this->bearer($outsider))->assertUnprocessable();
        $this->postJson($path, $data, $this->bearer($invitee))
            ->assertOk()->assertJsonPath('account.restaurants.0.role', 'manager');
        $this->postJson($path, $data, $this->bearer($invitee))->assertUnprocessable();
    }

    public function test_reset_has_generic_response_and_revokes_sessions(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $bearer = $this->bearer($user);
        $visible = $this->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertAccepted();
        $this->postJson('/api/v1/auth/forgot-password', ['email' => 'unknown@example.test'])
            ->assertAccepted()->assertExactJson($visible->json());
        $notification = Notification::sent($user, AccessCode::class)->sole();
        $code = new ReflectionProperty($notification, 'code');
        $newPassword = 'New strong coffee password';
        $fields = [
            'email' => $user->email,
            'token' => $code->getValue($notification),
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ];
        $this->postJson('/api/v1/auth/reset-password', $fields)->assertNoContent();
        $this->postJson('/api/v1/auth/reset-password', $fields)->assertUnprocessable();
        $this->getJson('/api/v1/auth/me', $bearer)->assertUnauthorized();
        $this->postJson('/api/v1/auth/login', ['identifier' => $user->email, 'password' => $newPassword])->assertOk();
    }

    public function test_renewal_rotates_token_and_logout_revokes_it(): void
    {
        $user = User::factory()->create();
        $old = $this->bearer($user, ['mobile', 'renew']);
        $data = $this->postJson('/api/v1/auth/renew', [], $old)->assertOk()->json();
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/me', $old)->assertUnauthorized();
        Auth::forgetGuards();
        $new = ['Authorization' => 'Bearer '.$data['token']];
        $this->postJson('/api/v1/auth/logout', [], $new)->assertNoContent();
        Auth::forgetGuards();
        $this->getJson('/api/v1/auth/me', $new)->assertUnauthorized();
    }

    public function test_deactivated_account_is_rejected_and_login_is_rate_limited(): void
    {
        $user = User::factory()->create();
        $bearer = $this->bearer($user);
        $user->forceFill(['active' => false])->save();
        $this->getJson('/api/v1/auth/me', $bearer)->assertUnauthorized();
        $fields = ['identifier' => $user->email, 'password' => 'password'];
        for ($i = 0; $i < 8; $i++) {
            $this->postJson('/api/v1/auth/login', $fields)->assertUnprocessable();
        }
        $this->postJson('/api/v1/auth/login', $fields)->assertTooManyRequests();
    }

    public function test_owner_can_invite_an_admin_who_can_register_with_the_invitation(): void
    {
        Notification::fake();
        $owner = User::factory()->create();
        $restaurant = Restaurant::factory()->create();
        $owner->restaurants()->attach($restaurant->id, ['role' => 'owner']);
        $email = 'new-admin@example.test';
        $this->postJson("/api/v1/restaurants/{$restaurant->id}/invitations", [
            'email' => $email, 'role' => 'admin',
        ], $this->bearer($owner))->assertAccepted();

        $notification = Notification::sent(new AnonymousNotifiable, AccessCode::class)->sole();
        $code = new ReflectionProperty($notification, 'code');
        $this->postJson('/api/v1/auth/register', [
            'name' => 'New Admin',
            'email' => $email,
            'username' => 'admin_1',
            'password' => 'Unique coffee passphrase',
            'password_confirmation' => 'Unique coffee passphrase',
            'invitation' => $code->getValue($notification),
        ])->assertCreated()->assertJsonPath('account.restaurants.0.role', 'admin');
    }

    public function test_operator_deactivation_revokes_tokens_before_reactivation(): void
    {
        $user = User::factory()->create();
        $old = $this->bearer($user);
        $this->artisan('account:status', ['email' => $user->email, 'status' => 'inactive'])
            ->assertSuccessful();
        $this->getJson('/api/v1/auth/me', $old)->assertUnauthorized();
        $this->artisan('account:status', ['email' => $user->email, 'status' => 'active'])
            ->assertSuccessful();
        $this->assertTrue($user->fresh()->active);
        $this->getJson('/api/v1/auth/me', $old)->assertUnauthorized();
        $this->assertDatabaseHas('audit_logs', ['user_id' => $user->id, 'action' => 'account.inactive']);
    }

    private function bearer(User $user, array $abilities = ['mobile']): array
    {
        Auth::forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('test', $abilities, now()->addHour())->plainTextToken];
    }
}
