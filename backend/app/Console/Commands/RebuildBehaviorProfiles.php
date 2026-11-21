<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\Recommendations\Behavior\BehaviorProfileRebuilder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:behavior:rebuild {--user=* : Only these user ids (default: every customer)}')]
#[Description('Recompute customers\' learned preference profiles from their stored interactions with the current settings')]
class RebuildBehaviorProfiles extends Command
{
    public function handle(BehaviorProfileRebuilder $rebuilder): int
    {
        $ids = array_map('intval', (array) $this->option('user'));

        $customers = User::query()
            ->withRole(UserRole::Customer)
            ->when($ids !== [], fn ($query) => $query->whereKey($ids))
            ->orderBy('id');

        $profiles = 0;
        $events = 0;
        $customers->each(function (User $customer) use ($rebuilder, &$profiles, &$events) {
            $events += $rebuilder->rebuild($customer);
            $profiles++;
        });

        $this->components->info("Rebuilt {$profiles} customer profile(s) from {$events} interaction(s).");

        return self::SUCCESS;
    }
}
