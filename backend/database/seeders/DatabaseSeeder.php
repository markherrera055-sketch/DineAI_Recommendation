<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Environments where the demo customer (test@example.com / "password") may be created.
     *
     * @var list<string>
     */
    public const DEMO_ACCOUNT_ENVIRONMENTS = ['local', 'testing'];

    /**
     * Seed the application's database.
     *
     * Every environment gets the food categories and the initial administrator (AdminSeeder:
     * ADMIN_EMAIL, with a generated or policy-checked password). The demo customer has a
     * public, predictable password, so it is only ever created on development machines and
     * never in production, staging or any environment not listed above.
     */
    public function run(): void
    {
        $this->call([FoodCategorySeeder::class, AdminSeeder::class]);

        if (! app()->environment(self::DEMO_ACCOUNT_ENVIRONMENTS)) {
            $this->command?->info('Demo customer skipped: it is only created when APP_ENV is local or testing.');

            return;
        }

        if (! User::where('email', 'test@example.com')->exists()) {
            User::factory()->create([
                'name' => 'Test User',
                'email' => 'test@example.com',
            ]);
        }
    }
}
