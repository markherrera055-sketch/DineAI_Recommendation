<?php

namespace App\Console\Commands;

use App\Services\IntentModel\ModelStore;
use App\Services\IntentModel\ModelUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:model:install {bundle : Path to an exported bundle (dineai-ml/exports/<version>/bundle)} {--no-activate : Install without making it the active release}')]
#[Description('Verify (SHA-256 + self-test) and install an exported intent-model bundle, then activate it atomically')]
class InstallIntentModel extends Command
{
    public function handle(ModelStore $store): int
    {
        $bundle = (string) $this->argument('bundle');
        if (! is_dir($bundle)) {
            $this->error("Bundle directory not found: {$bundle}");

            return self::FAILURE;
        }

        $this->info('Verifying checksums and running the self-test against Python\'s outputs...');
        try {
            $result = $store->install($bundle, ! $this->option('no-activate'));
        } catch (ModelUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");
            $this->line('Nothing was activated; the current release (if any) is unchanged.');

            return self::FAILURE;
        }

        $this->info(($result['reused'] ? 'Already installed and re-verified: ' : 'Installed: ').$result['release']);
        $selftest = $result['selftest'];
        if (isset($selftest['cases'])) {
            $this->line("Self-test: {$selftest['cases']} messages, 0 differences from Python.");
        }
        $this->line($result['activated'] ? 'Activated. New chatbot messages use this release.' : 'Not activated (use dineai:model:activate '.$result['release'].').');

        return self::SUCCESS;
    }
}
