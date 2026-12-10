<?php

use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('account:status {email} {status : active or inactive}', function (): int {
    $status = $this->argument('status');
    if (! in_array($status, ['active', 'inactive'], true)) {
        $this->error('Use active or inactive.');

        return 1;
    }

    $updated = DB::transaction(function () use ($status): bool {
        $user = User::query()->where('email', mb_strtolower($this->argument('email')))
            ->lockForUpdate()->first();
        if ($user === null) {
            return false;
        }

        $user->forceFill(['active' => $status === 'active'])->save();
        if ($status === 'inactive') {
            $user->tokens()->delete();
            Password::deleteToken($user);
        }
        DB::table('audit_logs')->insert([
            'user_id' => $user->id, 'action' => 'account.'.$status,
        ]);

        return true;
    });
    if (! $updated) {
        $this->error('Account not found.');

        return 1;
    }

    $this->info('Account status updated.');

    return 0;
})->purpose('Activate or deactivate a mobile account');
