<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RefusesPublicDirectories;
use App\Services\Recommendations\Collaborative\DatasetExporter;
use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use App\Services\Recommendations\Evaluation\EvaluationDataset;
use App\Services\Recommendations\Evaluation\EvaluationException;
use App\Services\Recommendations\Evaluation\EvaluationReport;
use App\Services\Recommendations\Evaluation\RecommendationEvaluator;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('dineai:recommendations:evaluate
    {dataset? : Directory from dineai:knn:export-dataset (the one given to recommender.train). Omit to export a fresh one temporarily}
    {--knn-model= : <training out>/evaluation/bundle, to also evaluate the hybrid}
    {--out= : Where to write report.json and report.md (default storage/app/recommendation-evaluations/<UTC time>)}')]
#[Description('Compare popularity, content-based, learned-interest and hybrid Discover rankings on the KNN time-based split (offline)')]
class EvaluateRecommendations extends Command
{
    use RefusesPublicDirectories;

    public const INSUFFICIENT_DATA = 3;

    public function handle(RecommendationEvaluator $evaluator, DatasetExporter $exporter): int
    {
        $out = rtrim((string) ($this->option('out') ?: storage_path('app/recommendation-evaluations/'.now()->utc()->format('Ymd-His'))), '/\\');
        if ($this->isPublic($out)) {
            $this->error('Refused: reports must not be written inside a public folder.');

            return self::INVALID;
        }

        $temporary = null;
        $datasetDir = $this->argument('dataset');
        try {
            if ($datasetDir === null) {
                if ($this->option('knn-model')) {
                    $this->error('Refused: --knn-model needs the dataset directory the model was trained on.');

                    return self::INVALID;
                }
                $temporary = storage_path('app/knn-datasets/.evaluate-'.bin2hex(random_bytes(6)));
                $exporter->export($temporary);
                $datasetDir = $temporary;
            }

            $dataset = EvaluationDataset::load((string) $datasetDir);
            if ($dataset->isSynthetic() && ! app()->environment('testing')) {
                $this->error('Refused: this dataset is synthetic (test data). It is only used by the automated tests.');

                return self::INVALID;
            }

            $model = $this->option('knn-model')
                ? KnnModelStore::fromConfig()->loadEvaluationBundle((string) $this->option('knn-model'))
                : null;

            $report = $evaluator->evaluate($dataset, $model);
        } catch (EvaluationException|KnnUnavailableException $error) {
            $this->error('Refused: '.$error->getMessage());

            return self::INVALID;
        } finally {
            if ($temporary !== null) {
                File::deleteDirectory($temporary);
            }
        }

        EvaluationReport::write($out, $report);
        $this->printSummary($report);
        $this->line("Report: {$out}/report.md");

        return $report['status'] === 'evaluated' ? self::SUCCESS : self::INSUFFICIENT_DATA;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function printSummary(array $report): void
    {
        $prefix = $report['synthetic'] ? '[SYNTHETIC TEST DATA] ' : '';
        $this->info($prefix.strtoupper($report['status']).': '.$report['message']);

        $this->table(['Readiness check', 'Value', 'Required', 'OK'], collect($report['readiness']['checks'])
            ->map(fn (array $check, string $name) => [$name, $check['value'], $check['required'], $check['ok'] ? 'yes' : 'NO'])
            ->values()->all());

        if ($report['status'] !== 'evaluated') {
            return;
        }

        $rows = [];
        foreach ($report['results'] as $group => $kinds) {
            foreach ($kinds as $kind => $summary) {
                if ($summary['status'] !== 'evaluated') {
                    $rows[] = [$group, $kind, '-', "insufficient data ({$summary['users']} of {$summary['required']} customers)", ''];

                    continue;
                }
                foreach ($summary['methods'] as $method => $metrics) {
                    $rows[] = [$group, $kind, $method, $metrics['ndcg@10'] ?? 'not evaluated', $metrics['users'] ?? ''];
                }
            }
        }
        $this->table(['Group', 'List', 'Method', 'NDCG@10', 'Users'], $rows);
        $this->warn('Known limitation: interactions are replayed as of the test cut, but saved preferences and the catalog are today\'s (see report.md). These are offline estimates; activating a model also needs the recorded manual review.');
    }
}
