<?php

namespace App\Console\Commands;

use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use App\Services\Recommendations\Collaborative\Pseudonymizer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:knn:status {--verify : Re-check every SHA-256 and run the self-test now}')]
#[Description('Show the active KNN recommendation model, installed releases and whether collaborative scores are in use')]
class KnnModelStatus extends Command
{
    public function handle(KnnModelStore $store, Pseudonymizer $pseudonyms): int
    {
        $enabled = (bool) config('dineai.knn.enabled');
        $this->line('Collaborative recommendations: '.($enabled ? 'enabled' : 'DISABLED (DINEAI_KNN_ENABLED=false): content-based only'));
        $this->line('Pseudonym key: '.($pseudonyms->isConfigured() ? 'set (key id '.$pseudonyms->keyId().')' : 'NOT SET: dataset export and KNN scores are unavailable'));

        $healthy = true;
        $model = null;
        try {
            $model = $store->active();
            $manifest = $model->manifest;
            $gate = $manifest['evaluation']['gate'] ?? [];
            $this->info("Active release: {$model->release}".($manifest['synthetic'] ? ' (SYNTHETIC TEST BUNDLE)' : ''));
            $this->line('  trained '.($manifest['created_at'] ?? '?').' on '.($manifest['dataset']['customers'] ?? '?').' customers / '.($manifest['dataset']['events'] ?? '?').' events (dataset exported '.($manifest['dataset']['exported_at'] ?? '?').')');
            $this->line("  rows {$model->rowCount()}, features {$model->featureCount()}, k ".($manifest['model']['user_knn']['k'] ?? '?').', blend '.json_encode($manifest['model']['blend'] ?? null));
            $this->line('  held-out NDCG@10: hybrid '.($gate['hybrid'] ?? '?').' vs popularity '.($gate['popularity'] ?? '?'));
            if ($model->pseudonymKeyId() !== ($pseudonyms->isConfigured() ? $pseudonyms->keyId() : null)) {
                $healthy = false;
                $this->error('  Trained with a different pseudonym key (model '.($model->pseudonymKeyId() ?? '?').'): not used until a dataset is re-exported and the model retrained.');
            }
        } catch (KnnUnavailableException $error) {
            if ($error->reason === KnnUnavailableException::NOT_INSTALLED) {
                $this->line('Active release: none. Recommendations are content-based.');
            } else {
                $healthy = false;
                $this->error("Model unavailable ({$error->reason}): {$error->getMessage()}");
            }
        }

        if ($this->option('verify') && $model !== null) {
            try {
                $check = $store->verifyRelease($model->release);
                $this->info("Full verification passed: every SHA-256 matches; self-test {$check['selftest']['cases']} cases, 0 differences ({$check['selftest']['seconds']} s).");
            } catch (KnnUnavailableException $error) {
                $healthy = false;
                $this->error("Verification FAILED ({$error->reason}): {$error->getMessage()}");
            }
        }

        $rows = array_map(fn (array $release) => [
            ($release['active'] ? '* ' : '  ').$release['release'],
            $release['installed_at'] ?? '?',
            $release['synthetic'] ? 'SYNTHETIC' : '',
            $release['reviewed_by'] ?? 'not reviewed (cannot be activated)',
            number_format($release['bytes'] / 1024, 1).' KB',
        ], $store->releases());
        if ($rows !== []) {
            $this->table(['Release', 'Installed', '', 'Reviewed by', 'Size'], $rows);
        }

        return $healthy || ! $enabled ? self::SUCCESS : self::FAILURE;
    }
}
