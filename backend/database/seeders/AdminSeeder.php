<?php

namespace Database\Seeders;

use App\Enums\AccountStatus;
use App\Enums\UserRole;
use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Creates the initial System Administrator from ADMIN_* values in .env.
 *
 * Safe to run repeatedly: once an administrator exists nothing is created or
 * changed, and an email that already belongs to a customer or owner is never promoted.
 */
class AdminSeeder extends Seeder
{
    public function run(): void
    {
        ['name' => $name, 'email' => $email, 'password' => $password] = config('dineai.initial_admin');
        $email = strtolower(trim((string) $email));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->command?->warn('AdminSeeder skipped: set a valid ADMIN_EMAIL in backend/.env first.');

            return;
        }

        // DineAI has exactly one administrator. Once it exists, it is edited from the
        // admin Account Settings page, never replaced or duplicated by this seeder.
        $admin = User::query()->withRole(UserRole::Admin)->first();

        if ($admin) {
            $this->command?->info("The administrator account ({$admin->email}) already exists; nothing changed.");

            return;
        }

        $existing = User::where('email', $email)->first();

        if ($existing) {
            $this->command?->error("{$email} belongs to a {$existing->role->label()} account and was not promoted. Use a different ADMIN_EMAIL.");

            return;
        }

        $generated = blank($password);
        $password = $generated ? Str::password(20) : (string) $password;

        // The same policy as every other new password (Password::defaults() in AppServiceProvider).
        $validator = Validator::make(['email' => $email, 'password' => $password], ['password' => [Password::defaults()]]);

        if ($validator->fails()) {
            $this->command?->error('AdminSeeder skipped: ADMIN_PASSWORD is too weak. '.$validator->errors()->first('password'));

            return;
        }

        $admin = User::forceCreate([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => UserRole::Admin,
            'status' => AccountStatus::Approved,
        ]);
        $admin->forceFill(['email_verified_at' => now()])->save();

        ActivityLog::record(null, 'admin.created', "System administrator {$admin->name} was created by the setup seeder.", $admin);

        $this->command?->info("Administrator {$email} created.");

        if ($generated) {
            $this->command?->warn("Generated password (shown only once, store it in a password manager): {$password}");
        }
    }
}
