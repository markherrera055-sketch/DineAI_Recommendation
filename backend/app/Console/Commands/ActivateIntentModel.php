<?php

namespace App\Console\Commands;

use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\ModelUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:model:activate {release : An installed release (see dineai:model:status)}')]
#[Description('Re-verify an installed intent-model release and make it the active one (atomic switch)')]
class ActivateIntentModel extends Command
{
    public function handle(ModelStore $store): int
    {
        try {
            $result = $store->activate((string) $this->argument('release'));
        } catch (ModelUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");
            $this->line('The active release is unchanged.');

            return self::FAILURE;
        }

        $this->info("Active release: {$result['release']} (previous: ".($result['previous'] ?? 'none').')');
        $this->line("Self-test: {$result['selftest']['cases']} messages, 0 differences from Python.");

        return self::SUCCESS;
    }
}
