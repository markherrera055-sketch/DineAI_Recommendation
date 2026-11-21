<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RefusesPublicDirectories;
use App\Services\Recommendations\Collaborative\DatasetExporter;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:knn:export-dataset {dir : Empty or new directory outside the public folder (e.g. storage/app/knn-datasets/2026-11-21)} {--force : Overwrite a previous export in that directory}')]
#[Description('Export pseudonymised interaction data for offline KNN training (dineai-ml/recommender)')]
class ExportKnnDataset extends Command
{
    use RefusesPublicDirectories;

    public function handle(DatasetExporter $exporter): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/\\');

        if ($this->isPublic($dir)) {
            $this->error('Refused: the export contains pseudonymised personal data and must not be written inside a public folder.');

            return self::FAILURE;
        }
        if (is_dir($dir) && (glob($dir.'/*') ?: []) !== [] && ! $this->option('force')) {
            $this->error("Refused: {$dir} is not empty (use --force to overwrite a previous export).");

            return self::FAILURE;
        }

        try {
            $result = $exporter->export($dir);
        } catch (KnnUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Exported {$result['events']} event(s) from {$result['customers']} customer(s) ({$result['contributions']} profile contributions; {$result['skipped_events']} event(s) taught nothing and were skipped).");
        $this->line("Pseudonym key id: {$result['key_id']}".($result['synthetic'] ? ' (SYNTHETIC: testing environment)' : ''));
        $this->line("Directory: {$dir}");
        $this->line('Train offline: cd dineai-ml && venv\Scripts\python -m recommender.train --dataset <this directory>');
        $this->warn('This export is personal data (pseudonymised). Keep it private and delete it after training.');

        return self::SUCCESS;
    }
}
