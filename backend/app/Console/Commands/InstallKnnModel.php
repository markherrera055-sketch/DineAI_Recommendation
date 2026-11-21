<?php

namespace App\Console\Commands;

use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('dineai:knn:install {bundle : Path to an exported bundle (dineai-ml/recommender/exports/<run>/bundle)}')]
#[Description('Verify (SHA-256, synthetic and quality-gate checks, self-test) and install a KNN recommendation bundle. It is not activated: that needs a manual quality review (dineai:knn:activate)')]
class InstallKnnModel extends Command
{
    public function handle(KnnModelStore $store): int
    {
        $bundle = (string) $this->argument('bundle');
        if (! is_dir($bundle)) {
            $this->error("Bundle directory not found: {$bundle}");

            return self::FAILURE;
        }

        $this->info('Verifying checksums and running the self-test against Python\'s outputs...');
        try {
            $result = $store->install($bundle);
        } catch (KnnUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");
            $this->line('Nothing was installed or activated; the current release (if any) is unchanged.');

            return self::FAILURE;
        }

        $this->info(($result['reused'] ? 'Already installed and re-verified: ' : 'Installed: ').$result['release']);
        if (isset($result['selftest']['cases'])) {
            $this->line("Self-test: {$result['selftest']['cases']} cases, 0 differences from Python.");
        }
        $this->line('Not activated. Passing the training gate is not approval: complete the manual quality review (DEPLOYMENT.md, "Decide"), then run');
        $this->line("  php artisan dineai:knn:activate {$result['release']} --reviewed-by=\"<your name>\" --evaluation-report=<path to report.json>");

        return self::SUCCESS;
    }
}
