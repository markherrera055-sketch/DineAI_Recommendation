<?php

namespace App\Console\Commands;

use App\Services\Recommendations\Collaborative\KnnModelStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:knn:prune {--keep=3 : Newest releases to keep (the active and previous ones are always kept)}')]
#[Description('Delete old KNN model releases')]
class PruneKnnModels extends Command
{
    public function handle(KnnModelStore $store): int
    {
        $removed = $store->prune(max(0, (int) $this->option('keep')));
        $this->info($removed === [] ? 'Nothing to prune.' : 'Removed: '.implode(', ', $removed));

        return self::SUCCESS;
    }
}
