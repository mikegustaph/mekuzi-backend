<?php

namespace App\Services;

use App\Http\Resources\AccountResource;
use App\Models\Restaurant;
use App\Models\User;
use App\Notifications\AccessCode;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AccountService
{
    public function __construct(private InvitationService $invitations) {}

    public function register(array $fields): array
    {
        try {
            return DB::transaction(function () use ($fields): array {
                $user = User::query()->create(Arr::only($fields, ['name', 'email', 'username', 'password']));
                if (! empty($fields['invitation'])) {
                    $this->invitations->accept($user, $fields['invitation']);
                } else {
                    $restaurant = Restaurant::query()->create([
                        ...Arr::only($fields, ['currency', 'timezone', 'telephone', 'address', 'logo_url', 'receipt_footer', 'tax_number']),
                        'name' => $fields['restaurant_name'],
                        'email' => $fields['restaurant_email'] ?? null,
                    ]);
                    $user->restaurants()->attach($restaurant->id, ['role' => 'owner']);
                }

                return $this->issue($user, $fields['remember'] ?? false);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'username' => 'The email address or username is already in use.',
            ]);
        }
    }

    public function login(array $fields): array
    {
        return (new Timebox)->call(fn (): array => DB::transaction(function () use ($fields): array {
            $column = str_contains($fields['identifier'], '@') ? 'email' : 'username';
            $user = User::query()->where($column, $fields['identifier'])->lockForUpdate()->first();
            if ($user === null || ! Hash::check($fields['password'], $user->password) || ! $user->active) {
                throw ValidationException::withMessages(['identifier' => 'The sign-in details are incorrect.']);
            }
            if (Hash::needsRehash($user->password)) {
                $user->update(['password' => Hash::make($fields['password'])]);
            }
            DB::table('audit_logs')->insert(['user_id' => $user->id, 'action' => 'auth.login']);

            return $this->issue($user, $fields['remember'] ?? false);
        }), 400_000);
    }

    public function forgot(string $email): void
    {
        try {
            Password::sendResetLink(['email' => $email, 'active' => true], function (User $user, string $token): void {
                $user->notify(new AccessCode($token));
            });
        } catch (\Throwable $error) {
            report($error);
        }
    }

    public function reset(array $fields): void
    {
        $status = DB::transaction(function () use ($fields): string {
            User::query()->where('email', $fields['email'])->lockForUpdate()->first();

            return Password::reset([...$fields, 'active' => true], function (User $user, string $password): void {
                $user->forceFill(['password' => $password, 'remember_token' => null])->save();
                $user->tokens()->delete();
                DB::table('audit_logs')->insert(['user_id' => $user->id, 'action' => 'auth.password_reset']);
                DB::afterCommit(fn () => event(new PasswordReset($user)));
            });
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => 'The reset code is invalid or expired.']);
        }
    }

    public function renew(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $actor = User::query()->lockForUpdate()->findOrFail($user->id);
            $token = $actor->tokens()->lockForUpdate()->find($user->currentAccessToken()->id);
            abort_unless($actor->active && $token instanceof PersonalAccessToken
                && $token->expires_at?->isFuture() && $token->can('renew'), 401);
            $token->delete();

            return $this->issue($actor, true);
        });
    }

    public function profile(User $user): array
    {
        $user->load(['restaurants' => fn ($query) => $query->orderBy('name')->orderBy('restaurants.id')]);

        return ['account' => new AccountResource($user)];
    }

    private function issue(User $user, bool $remember): array
    {
        $expires = $remember ? now()->addDays(30) : now()->addHours(12);
        $token = $user->createToken('mobile', $remember ? ['mobile', 'renew'] : ['mobile'], $expires);

        return [
            ...$this->profile($user),
            'token' => $token->plainTextToken,
            'expires_at' => $expires->toISOString(),
        ];
    }
}
