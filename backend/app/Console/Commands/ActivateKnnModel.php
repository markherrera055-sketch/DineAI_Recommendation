<?php

namespace App\Console\Commands;

use App\Services\Recommendations\Collaborative\KnnModelStore;
use App\Services\Recommendations\Collaborative\KnnUnavailableException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Activation is where the manual quality review is recorded. A release that has never been
 * reviewed needs --reviewed-by and --evaluation-report, plus an interactive confirmation
 * that every review item was checked (refused with --no-interaction, so a script can never
 * approve a model). A release reviewed before (for example the target of a rollback) can be
 * re-activated without them.
 */
#[Signature('dineai:knn:activate
    {release : An installed release (see dineai:knn:status)}
    {--reviewed-by= : Who completed the manual quality review (required for a release not reviewed before)}
    {--evaluation-report= : The report.json from dineai:recommendations:evaluate with this run\'s evaluation bundle}
    {--notes= : Optional review notes, kept with the review record}')]
#[Description('Record the manual quality review of an installed KNN release, re-verify it and make it the active one')]
class ActivateKnnModel extends Command
{
    private const CHECKLIST = [
        'The training report.md says "exported" and is not marked synthetic.',
        'The evaluation report.md says "evaluated", with at least one evaluated group of customers with enough history.',
        'The hybrid-versus-content-based NDCG@10 differences shown above are what you expect (a hybrid that ranks worse than content-based in any evaluated group is refused automatically).',
        'The evaluation limitation (today\'s saved preferences and catalog) was considered, and nothing in either report looks surprising.',
    ];

    public function handle(KnnModelStore $store): int
    {
        $release = (string) $this->argument('release');
        $reviewer = $this->option('reviewed-by');
        $report = $this->option('evaluation-report');

        try {
            if ($reviewer !== null || $report !== null) {
                if (! $this->recordReview($store, $release, (string) $reviewer, (string) $report)) {
                    return self::FAILURE;
                }
            } elseif (($existing = $store->review($release)) !== null) {
                $this->line("Previously reviewed by {$existing['reviewed_by']} on {$existing['reviewed_at']}.");
            } else {
                $this->error("Release {$release} has no recorded manual quality review, so it cannot be activated.");
                $this->line('Passing the training gate is not approval. Complete the review (DEPLOYMENT.md, "Decide"), then run');
                $this->line("  php artisan dineai:knn:activate {$release} --reviewed-by=\"<your name>\" --evaluation-report=<path to report.json>");

                return self::FAILURE;
            }

            $result = $store->activate($release);
        } catch (KnnUnavailableException $error) {
            $this->error("Refused ({$error->reason}): {$error->getMessage()}");
            $this->line('The active release (if any) is unchanged.');

            return self::FAILURE;
        }

        $this->info("Activated {$result['release']}".($result['previous'] ? " (previously {$result['previous']})." : '.'));

        return self::SUCCESS;
    }

    /**
     * @throws KnnUnavailableException
     */
    private function recordReview(KnnModelStore $store, string $release, string $reviewer, string $report): bool
    {
        if (trim($reviewer) === '' || trim($report) === '') {
            $this->error('Both --reviewed-by and --evaluation-report are required to record a review.');

            return false;
        }
        if (! $this->input->isInteractive()) {
            $this->error('A manual review must be confirmed by a person at the terminal; it cannot be recorded with --no-interaction. Nothing was recorded or activated.');

            return false;
        }

        $evidence = $store->previewReview($release, $report);
        $this->line("Evaluation of {$release} (evaluated groups with enough history: ".implode(', ', $evidence['evaluated_groups']).'):');
        foreach ($evidence['hybrid_vs_content'] as $group => $delta) {
            $this->line("  {$group}: hybrid vs content-based NDCG@10 ".($delta >= 0 ? '+' : '').$delta);
        }

        $this->line("Manual quality review of {$release}. Confirm that you checked every item:");
        foreach (self::CHECKLIST as $number => $item) {
            $this->line('  '.($number + 1).". {$item}");
        }
        if (! $this->confirm('Have you completed every item of this review, and do you approve this release for production?', false)) {
            $this->error('Not approved. Nothing was recorded or activated.');

            return false;
        }

        $review = $store->approve($release, $reviewer, $report, $this->option('notes'));
        $this->info("Review recorded: {$review['reviewed_by']}, {$review['reviewed_at']} (evaluated groups: ".implode(', ', $review['evaluation_report']['evaluated_groups']).').');

        return true;
    }
}
