<?php

namespace App\Console\Commands;

use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:knn:rollback {--off : Deactivate the KNN model instead (recommendations become purely content-based)}')]
#[Description('Re-verify and re-activate the KNN release that was active before the current one, or switch KNN off')]
class RollbackKnnModel extends Command
{
    public function handle(KnnModelStore $store): int
    {
        if ($this->option('off')) {
            $release = $store->deactivate();
            $this->info($release ? "Deactivated {$release}. Recommendations are content-based until a release is activated." : 'No release was active.');

            return self::SUCCESS;
        }

        try {
            $result = $store->rollback();
        } catch (KnnUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");
            $this->line('Use --off to switch collaborative recommendations off instead.');

            return self::FAILURE;
        }

        $this->info("Rolled back to {$result['release']} (from {$result['previous']}).");

        return self::SUCCESS;
    }
}
