<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class SuperAdminSeeder extends Seeder
{
    /**
     * Make the account in ADMIN_EMAIL a super admin (config auth.super_admin).
     * A missing account is created, confirmed, with ADMIN_PASSWORD and
     * ADMIN_NAME. An existing account keeps its password and name.
     * Runs in production too; does nothing while ADMIN_EMAIL is empty.
     */
    public function run(): void
    {
        $email = trim((string) config('auth.super_admin.email'));

        if ($email === '') {
            $this->command?->info('ADMIN_EMAIL is empty, no super admin seeded.');

            return;
        }

        if (Validator::make(['email' => $email], ['email' => ['email']])->fails()) {
            $this->command?->error('ADMIN_EMAIL is not a valid email address.');

            return;
        }

        $user = User::where('email', $email)->first();

        if ($user === null) {
            $password = (string) config('auth.super_admin.password');
            $check = Validator::make(['password' => $password], ['password' => ['required', 'string', Password::defaults()]]);

            if ($check->fails()) {
                $this->command?->error('Set ADMIN_PASSWORD (a valid password) to create the super admin account.');

                return;
            }

            $user = User::create([
                'name' => trim((string) config('auth.super_admin.name')) ?: 'Admin',
                'email' => $email,
                'password' => $password,
            ]);
        }

        $user->forceFill([
            'is_super_admin' => true,
            'confirmed_at' => $user->confirmed_at ?? now(),
        ])->save();

        $this->command?->info("{$email} is a super admin.".($user->wasRecentlyCreated ? ' Now remove ADMIN_PASSWORD from .env.' : ''));
    }
}
