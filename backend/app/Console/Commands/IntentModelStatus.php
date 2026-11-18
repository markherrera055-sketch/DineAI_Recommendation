<?php

namespace App\Console\Commands;

use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\ModelUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:model:status {--verify : Re-check every SHA-256 and run the self-test now}')]
#[Description('Show the active intent-model release, installed releases and whether the chatbot can use the model')]
class IntentModelStatus extends Command
{
    public function handle(ModelStore $store): int
    {
        $enabled = (bool) config('services.dineai_ai.enabled');
        $driver = (string) config('services.dineai_ai.driver');
        $this->line('Chatbot model: '.($enabled ? "enabled (driver: {$driver})" : 'DISABLED — the rule-based interpreter is used'));
        $environment = ModelStore::environment();
        $this->line("Runtime: PHP {$environment['php']}, PCRE {$environment['pcre']}, ICU {$environment['icu']}, OPcache ".($environment['opcache'] ? 'on' : 'off'));

        $healthy = true;
        try {
            $model = $store->active();
            $manifest = $model->manifest;
            $metrics = $manifest['source']['held_out_test_metrics'] ?? [];
            $this->info("Active release: {$model->release}");
            $this->line('  model sha256: '.($manifest['source']['sha256'] ?? '?').' ('.($manifest['source']['file'] ?? '?').')');
            $this->line('  pipeline: '.($manifest['source']['pipeline'] ?? '?').'; scikit-learn '.($manifest['source']['sklearn_version'] ?? '?'));
            $this->line('  intents: '.count($manifest['classes']).'; confidence threshold '.$manifest['confidence_threshold']
                .'; held-out accuracy '.($metrics['accuracy'] ?? '?').', macro-F1 '.($metrics['macro_f1'] ?? '?'));
            $this->line('  integrity: manifest and file sizes checked; SHA-256 verified (cached until a file changes)');
        } catch (ModelUnavailableException $error) {
            $healthy = false;
            $this->error("Model unavailable ({$error->reason}): {$error->getMessage()}");
        }

        if ($this->option('verify') && $healthy) {
            try {
                $check = $store->verifyRelease($model->release);
                $this->info("Full verification passed: every SHA-256 matches; self-test {$check['selftest']['cases']} messages, 0 differences ({$check['selftest']['seconds']} s).");
            } catch (ModelUnavailableException $error) {
                $healthy = false;
                $this->error("Verification FAILED ({$error->reason}): {$error->getMessage()}");
            }
        }

        $rows = array_map(fn (array $release) => [
            $release['active'] ? '* '.$release['release'] : '  '.$release['release'],
            $release['installed_at'] ?? '?',
            number_format($release['bytes'] / 1048576, 1).' MB',
        ], $store->releases());
        if ($rows !== []) {
            $this->table(['Release', 'Installed', 'Size'], $rows);
        }

        return $healthy || ! $enabled ? self::SUCCESS : self::FAILURE;
    }
}
