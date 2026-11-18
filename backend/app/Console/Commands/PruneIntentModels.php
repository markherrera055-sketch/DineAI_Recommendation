<?php

namespace App\Console\Commands;

use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\ModelUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:model:prune {--keep=3 : How many of the newest releases to keep}')]
#[Description('Delete old intent-model releases (the active and previous releases are always kept)')]
class PruneIntentModels extends Command
{
    public function handle(ModelStore $store): int
    {
        try {
            $removed = $store->prune(max(1, (int) $this->option('keep')));
        } catch (ModelUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");

            return self::FAILURE;
        }

        $this->info($removed === [] ? 'Nothing to prune.' : 'Removed: '.implode(', ', $removed));

        return self::SUCCESS;
    }
}
