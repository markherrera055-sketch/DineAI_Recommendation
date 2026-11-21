<?php

namespace App\Services\Recommendations\Evaluation;

/**
 * Writes an evaluation report (RecommendationEvaluator::evaluate()) as report.json and
 * report.md. Reports hold counts and averages only.
 */
final class EvaluationReport
{
    private const LABELS = [
        'popularity' => 'Popularity (baseline)',
        'content' => 'Content-based',
        'content_learned' => 'Content + learned interests',
        'hybrid' => 'Hybrid (content + learned + KNN)',
    ];

    /**
     * Shown in every evaluated report, before any numbers: only interactions are replayed as of
     * the test cut; saved preferences and the catalog have no history, so today's are used.
     */
    public const LIMITATION = [
        '## Known limitation: today\'s saved preferences and catalog',
        '',
        'Only the interaction history is replayed as of the test cut. Saved preferences (favourite categories, budget, municipality) and the catalog (restaurants, dishes, prices, categories, listing status) are read as they are **today**, because their past versions are not stored. As a result:',
        '',
        '- A customer who changed their saved preferences after the cut is ranked with information from after the cut. That can make the content-based and personalised methods look better (or worse) than they would have been at the time.',
        '- Restaurants and dishes added after the cut can be recommended; ones removed, delisted, or repriced out of the customer\'s budget since cannot, even if the customer chose them in the test window.',
        '- The popularity baseline ignores preferences and catalog rules, so the comparison with popularity is the most affected. Content-based, learned and hybrid share the same snapshot, so comparisons among them are fairer, but still not exact.',
        '',
        'Treat these numbers as offline estimates, not predictions of live results. Evaluate soon after exporting the dataset, and weigh any large recent change to preferences or the catalog in the manual review. Passing this evaluation does not approve a model: activation needs the recorded manual review.',
    ];

    /**
     * @param  array<string, mixed>  $report
     */
    public static function write(string $dir, array $report): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new EvaluationException("Could not create {$dir}.");
        }
        file_put_contents($dir.'/report.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        file_put_contents($dir.'/report.md', self::markdown($report));
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public static function markdown(array $report): string
    {
        $lines = ['# DineAI recommendation evaluation', ''];
        if ($report['synthetic']) {
            $lines[] = '> **SYNTHETIC TEST DATA.** These numbers describe generated fixtures, not real customers. They are not a measure of recommendation performance.';
            $lines[] = '';
        }
        $dataset = $report['dataset'];
        $lines = [...$lines,
            "- Status: **{$report['status']}**",
            "- {$report['message']}",
            "- Generated: {$report['generated_at']}",
            "- Dataset: {$dataset['customers']} customers, {$dataset['events']} events (exported {$dataset['exported_at']}, manifest SHA-256 ".substr($dataset['manifest_sha256'], 0, 12).'…)',
            '', '## Readiness', '',
            '| Check | Value | Required | OK |', '| --- | --- | --- | --- |',
        ];
        foreach ($report['readiness']['checks'] as $name => $check) {
            $lines[] = "| {$name} | {$check['value']} | {$check['required']} | ".($check['ok'] ? 'yes' : 'NO').' |';
        }

        if ($report['status'] !== 'evaluated') {
            $lines[] = '';
            $lines[] = 'No performance numbers: the data does not meet the readiness requirements.';

            return implode("\n", $lines)."\n";
        }

        $split = $report['split'];
        $customers = $report['customers'];
        $lines = [...$lines, '', '## Split', '',
            "Same time-based split as the KNN training: history before {$split['t2_at']} (test cut), judged on what customers newly showed interest in afterwards. Validation cut: {$split['t1_at']}.",
            '',
            "- Judged customers: {$customers['judged']} (not found any more: {$customers['not_found']}; paused learning since the export, left out: {$customers['paused']})",
            "- Cold-start customers: {$customers['cold_start']['no_history']} with no history before the cut, {$customers['cold_start']['some_history']} with a little",
            '- Hybrid: '.($report['evaluation_model'] === null
                ? 'not evaluated (pass --knn-model=<training out>/evaluation/bundle).'
                : "evaluation model {$report['evaluation_model']['version']}, trained on history before the test cut only."),
            '', ...self::LIMITATION,
        ];

        foreach (['warm' => 'Customers with enough history', 'cold_start' => 'Cold-start customers'] as $group => $title) {
            foreach (['restaurants' => 'restaurants', 'dishes' => 'dishes'] as $kind => $noun) {
                $summary = $report['results'][$group][$kind];
                $lines = [...$lines, '', "## {$title}: {$noun}", ''];
                if ($summary['status'] !== 'evaluated') {
                    $lines[] = "Insufficient data: {$summary['users']} customer(s) with a relevant {$noun} item; at least {$summary['required']} are needed before numbers are reported.";

                    continue;
                }
                $lines[] = '| Method | Users | Precision@5 | Recall@5 | NDCG@5 | Precision@10 | Recall@10 | NDCG@10 | Hit rate@10 |';
                $lines[] = '| --- | --- | --- | --- | --- | --- | --- | --- | --- |';
                foreach ($summary['methods'] as $method => $m) {
                    $lines[] = isset($m['users'])
                        ? '| '.self::LABELS[$method]." | {$m['users']} | ".($m['precision@5'] ?? '-').' | '.($m['recall@5'] ?? '-').' | '.($m['ndcg@5'] ?? '-').' | '.($m['precision@10'] ?? '-').' | '.($m['recall@10'] ?? '-').' | '.($m['ndcg@10'] ?? '-').' | '.($m['hit_rate@10'] ?? '-').' |'
                        : '| '.self::LABELS[$method].' | - | not evaluated | | | | | | |';
                }
                foreach ($report['comparison'][$group][$kind] ?? [] as $name => $delta) {
                    $lines[] = '';
                    $lines[] = '- NDCG@10 '.str_replace('_', ' ', $name).': '.($delta >= 0 ? '+' : '').$delta;
                }
            }
        }

        $lines = [...$lines, '', '## How to read this', '',
            '- Relevant items are dishes and restaurants a customer newly showed interest in after the cut; items they already knew are left out of every list.',
            '- Content-based and personalised rankings use the real Discover engine as of the cut (popularity, ratings, favorites and clicks before it), with today\'s saved preferences, catalog and budget/location rules (see "Known limitation" above). Over-budget or unlisted items can never be recommended, which the popularity baseline ignores.',
            '- The hybrid uses a KNN model trained only on history before the cut, never the active production model.',
            '- Small groups make these numbers noisy. Treat differences of a few hundredths as no difference.',
        ];

        return implode("\n", $lines)."\n";
    }
}
