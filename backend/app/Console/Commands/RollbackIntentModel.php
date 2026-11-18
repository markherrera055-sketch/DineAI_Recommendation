<?php

namespace App\Console\Commands;

use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\ModelUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:model:rollback')]
#[Description('Re-verify and re-activate the intent-model release that was active before the current one')]
class RollbackIntentModel extends Command
{
    public function handle(ModelStore $store): int
    {
        try {
            $result = $store->rollback();
        } catch (ModelUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Rolled back to {$result['release']} (from {$result['previous']}).");

        return self::SUCCESS;
    }
}
