<?php

declare(strict_types=1);

namespace AIForge\Campaign;

/**
 * Aggregates a campaign's runs into per-combo and grand-total statistics.
 *
 * "Publishable" means the Quality Gate returned pass or warnings; a warning
 * verdict is shippable, a fail is not.
 */
final class CampaignReport
{
    /**
     * @param RunResult[] $runs
     * @param array<string, mixed> $provenance Corpus hashes, template hashes, plugin commit.
     */
    public function __construct(
        public readonly string $label,
        public readonly ?int $sourceBatchId,
        public readonly int $filesPerCombo,
        public readonly array $runs,
        public readonly ?string $corpus = null,
        public readonly array $provenance = [],
        public readonly ?TrapReport $traps = null,
    ) {
    }

    /**
     * @return string[] Combo keys in the order they first appear.
     */
    public function comboKeys(): array
    {
        $keys = [];

        foreach ($this->runs as $run) {
            $keys[$run->comboKey] = true;
        }

        return array_keys($keys);
    }

    /**
     * @return array{runs: int, failed: int, publishable_rate: float, mean_global: float, mean_signature: float, mean_coverage: float, total_cost: float}
     */
    public function comboStats(string $comboKey): array
    {
        return self::aggregate($this->runsFor($comboKey));
    }

    /**
     * @return array{runs: int, failed: int, publishable_rate: float, mean_global: float, mean_signature: float, mean_coverage: float, total_cost: float}
     */
    public function totals(): array
    {
        return self::aggregate($this->runs);
    }

    /**
     * @return int[] Task IDs whose verdict is not publishable.
     */
    public function flaggedTaskIds(): array
    {
        $ids = [];

        foreach ($this->runs as $run) {
            if ($run->isScored() && !$run->isPublishable()) {
                $ids[] = $run->taskId;
            }
        }

        return $ids;
    }

    /**
     * @return int[] Task IDs whose generation never ran.
     */
    public function failedTaskIds(): array
    {
        $ids = [];

        foreach ($this->runs as $run) {
            if (!$run->isScored()) {
                $ids[] = $run->taskId;
            }
        }

        return $ids;
    }

    /**
     * @return string[] Model ids in the order they first appear.
     */
    public function modelKeys(): array
    {
        $keys = [];

        foreach ($this->runs as $run) {
            $keys[$run->modelId] = true;
        }

        return array_keys($keys);
    }

    /**
     * One model's runs read the way the S26 decision rule reads them: means
     * over publishable runs only, because a run the gate failed is already
     * counted by the publishable count. Inside the means it would be counted
     * twice, and one such run moves an 18-run mean by several points.
     *
     * @return array{runs: int, publishable: int, mean_global: float, mean_signature: float, mean_coverage: float, mean_retention: ?float, mean_retention_tail: ?float}
     */
    public function modelGateStats(string $modelId): array
    {
        $scored = array_values(array_filter(
            $this->runs,
            static fn (RunResult $run): bool => $run->modelId === $modelId && $run->isScored()
        ));
        $publishable = array_values(array_filter($scored, static fn (RunResult $run): bool => $run->isPublishable()));
        $count = \count($publishable);

        $mean = static fn (callable $value): float => $count === 0
            ? 0.0
            : round(array_sum(array_map($value, $publishable)) / $count, 1);
        $retention = self::retentionMeans($publishable);

        return [
            'runs' => \count($scored),
            'publishable' => $count,
            'mean_global' => $mean(static fn (RunResult $run): int => $run->globalScore),
            'mean_signature' => $mean(static fn (RunResult $run): int => $run->subscore('signature')),
            'mean_coverage' => $mean(static fn (RunResult $run): int => $run->subscore('coverage')),
            'mean_retention' => $retention['kept'] ?? null,
            'mean_retention_tail' => $retention['tail_kept'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $combos = [];

        foreach ($this->comboKeys() as $key) {
            $stats = $this->comboStats($key);

            $detail = array_values(array_map(
                static fn (RunResult $run): array => $run->toArray(),
                $this->runsFor($key)
            ));

            // In the serialised form 'runs' is the detail list and the count
            // moves to 'run_count'; comboStats() keeps 'runs' as the count.
            $combos[$key] = [
                'run_count' => $stats['runs'],
                'failed_count' => $stats['failed'],
                'publishable_rate' => $stats['publishable_rate'],
                'mean_global' => $stats['mean_global'],
                'mean_signature' => $stats['mean_signature'],
                'mean_coverage' => $stats['mean_coverage'],
                'total_cost' => $stats['total_cost'],
                'postprocess_changes' => $this->postprocessMeans($key),
                'retention' => self::retentionMeans($this->runsFor($key)),
                'runs' => $detail,
            ];
        }

        return [
            'label' => $this->label,
            'source_batch' => $this->sourceBatchId,
            'corpus' => $this->corpus,
            'provenance' => $this->provenance,
            'files_per_combo' => $this->filesPerCombo,
            'combos' => $combos,
            'totals' => $this->totals(),
            'models' => array_combine(
                $this->modelKeys(),
                array_map(fn (string $model): array => $this->modelGateStats($model), $this->modelKeys())
            ),
            'traps' => $this->traps?->toArray(),
        ];
    }

    public function toMarkdown(): string
    {
        $lines = [];
        $lines[] = '## QG campaign — ' . $this->label;
        $lines[] = '';
        $lines[] = \sprintf(
            '%s, %d file(s) per combo, %d run(s)%s.',
            $this->corpus !== null ? "Corpus {$this->corpus}" : "Source batch {$this->sourceBatchId}",
            $this->filesPerCombo,
            \count($this->runs),
            $this->totals()['failed'] > 0
                ? \sprintf(', %d of which never generated', $this->totals()['failed'])
                : ''
        );
        $lines[] = '';
        $lines[] = '| task | combo | model | verdict | global | comp | sign | covr | vol | leak | dup | cost |';
        $lines[] = '|---|---|---|---|---|---|---|---|---|---|---|---|';

        foreach ($this->runs as $run) {
            if (!$run->isScored()) {
                $lines[] = \sprintf(
                    '| %d | %s | %s | **failed (no generation)** | - | - | - | - | - | - | - | - |',
                    $run->taskId,
                    $run->comboKey,
                    $run->modelId
                );
                continue;
            }

            $lines[] = \sprintf(
                '| %d | %s | %s | %s | %d | %d | %d | %d | %d | %d | %d | $%.3f |',
                $run->taskId,
                $run->comboKey,
                $run->modelId,
                $run->verdict,
                $run->globalScore,
                $run->subscore('completion'),
                $run->subscore('signature'),
                $run->subscore('coverage'),
                $run->subscore('volume'),
                $run->subscore('leaks'),
                $run->subscore('dups'),
                $run->cost
            );
        }

        $lines[] = '';
        $lines[] = '| combo | runs | failed | publishable | mean global | mean signature | mean coverage | cost |';
        $lines[] = '|---|---|---|---|---|---|---|---|';

        foreach ($this->comboKeys() as $key) {
            $stats = $this->comboStats($key);
            $lines[] = \sprintf(
                '| %s | %d | %d | %.1f%% | %.1f | %.1f | %.1f | $%.3f |',
                $key,
                $stats['runs'],
                $stats['failed'],
                $stats['publishable_rate'],
                $stats['mean_global'],
                $stats['mean_signature'],
                $stats['mean_coverage'],
                $stats['total_cost']
            );
        }

        $totals = $this->totals();
        $lines[] = \sprintf(
            '| **TOTAL** | %d | %d | %.1f%% | %.1f | %.1f | %.1f | $%.3f |',
            $totals['runs'],
            $totals['failed'],
            $totals['publishable_rate'],
            $totals['mean_global'],
            $totals['mean_signature'],
            $totals['mean_coverage'],
            $totals['total_cost']
        );

        $lines[] = '';
        $lines[] = '### Per model, publishable runs only (S26 decision rule)';
        $lines[] = '';
        $lines[] = '| model | scored | publishable | mean global | mean signature | mean coverage | retention | retention, tail |';
        $lines[] = '|---|---|---|---|---|---|---|---|';

        foreach ($this->modelKeys() as $model) {
            $stats = $this->modelGateStats($model);
            $lines[] = \sprintf(
                '| %s | %d | %d | %.1f | %.1f | %.1f | %s | %s |',
                $model,
                $stats['runs'],
                $stats['publishable'],
                $stats['mean_global'],
                $stats['mean_signature'],
                $stats['mean_coverage'],
                self::percentOrDash($stats['mean_retention']),
                self::percentOrDash($stats['mean_retention_tail'])
            );
        }

        $retentionRows = [];
        foreach ($this->comboKeys() as $key) {
            $retention = self::retentionMeans($this->runsFor($key));
            if ($retention !== null) {
                $retentionRows[] = \sprintf('| %s | %d | %.1f | %.1f |', $key, $retention['runs'], $retention['kept'], $retention['tail_kept']);
            }
        }

        if ($retentionRows !== []) {
            $lines[] = '';
            $lines[] = '### Sentence retention per combo (% of source sentences kept verbatim, publishable runs)';
            $lines[] = '';
            $lines[] = '| combo | runs | all | last fifth |';
            $lines[] = '|---|---|---|---|';
            array_push($lines, ...$retentionRows);
        }

        $repairs = $this->postprocessMarkdown();
        if ($repairs !== '') {
            $lines[] = '';
            $lines[] = $repairs;
        }

        if ($this->traps !== null) {
            $lines[] = '';
            $lines[] = rtrim($this->traps->toMarkdown());
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Mean repairs per run for each post-generation change type, over the
     * scored runs that carry the data (the plugin stores it only while
     * debugging). A type a run does not list counts as zero for that run.
     *
     * @return array{runs: int, means: array<string, float>}
     */
    public function postprocessMeans(string $comboKey): array
    {
        $runs = array_values(array_filter(
            $this->runsFor($comboKey),
            static fn (RunResult $r): bool => $r->isScored() && $r->postprocessChanges !== []
        ));

        if ($runs === []) {
            return ['runs' => 0, 'means' => []];
        }

        $sums = [];
        foreach ($runs as $run) {
            foreach ($run->postprocessChanges as $type => $count) {
                $sums[$type] = ($sums[$type] ?? 0) + $count;
            }
        }
        ksort($sums);

        return [
            'runs' => \count($runs),
            'means' => array_map(static fn (int $sum): float => round($sum / \count($runs), 2), $sums),
        ];
    }

    /**
     * One row per change type, one column per combo. Empty when no run
     * carries post-processing data.
     */
    private function postprocessMarkdown(): string
    {
        $perCombo = [];
        $types = [];
        foreach ($this->comboKeys() as $key) {
            $stats = $this->postprocessMeans($key);
            if ($stats['runs'] === 0) {
                continue;
            }
            $perCombo[$key] = $stats;
            $types += array_fill_keys(array_keys($stats['means']), true);
        }

        if ($perCombo === []) {
            return '';
        }

        ksort($types);
        $keys = array_keys($perCombo);
        $lines = [];
        $lines[] = '### Post-processing repairs (mean per run)';
        $lines[] = '';
        $lines[] = '| change | ' . implode(' | ', $keys) . ' |';
        $lines[] = '|---|' . str_repeat('---|', \count($keys));
        $lines[] = '| *runs with data* | ' . implode(' | ', array_map(
            static fn (string $k): string => (string) $perCombo[$k]['runs'],
            $keys
        )) . ' |';

        foreach (array_keys($types) as $type) {
            $lines[] = '| ' . $type . ' | ' . implode(' | ', array_map(
                static fn (string $k): string => \sprintf('%.2f', $perCombo[$k]['means'][$type] ?? 0.0),
                $keys
            )) . ' |';
        }

        return implode("\n", $lines);
    }

    /**
     * @return RunResult[]
     */
    private function runsFor(string $comboKey): array
    {
        return array_values(array_filter(
            $this->runs,
            static fn (RunResult $run): bool => $run->comboKey === $comboKey
        ));
    }

    /**
     * Mean sentence retention over the publishable runs that carry it, the
     * runs the decision rule reads. Null when none does (an older report).
     *
     * @param RunResult[] $runs
     * @return array{runs: int, kept: float, tail_kept: float}|null
     */
    private static function retentionMeans(array $runs): ?array
    {
        $measured = array_values(array_filter(
            $runs,
            static fn (RunResult $run): bool => $run->isPublishable() && $run->retention !== null
        ));
        $count = \count($measured);

        if ($count === 0) {
            return null;
        }

        return [
            'runs' => $count,
            'kept' => round(array_sum(array_map(static fn (RunResult $run): float => $run->retention['kept'] ?? 0.0, $measured)) / $count, 1),
            'tail_kept' => round(array_sum(array_map(static fn (RunResult $run): float => $run->retention['tail_kept'] ?? 0.0, $measured)) / $count, 1),
        ];
    }

    private static function percentOrDash(?float $value): string
    {
        return $value === null ? '-' : \sprintf('%.1f', $value);
    }

    /**
     * @param RunResult[] $runs
     * @return array{runs: int, failed: int, publishable_rate: float, mean_global: float, mean_signature: float, mean_coverage: float, total_cost: float}
     */
    private static function aggregate(array $runs): array
    {
        $failed = \count(array_filter($runs, static fn (RunResult $r): bool => !$r->isScored()));
        $runs = array_values(array_filter($runs, static fn (RunResult $r): bool => $r->isScored()));
        $count = \count($runs);

        if ($count === 0) {
            return [
                'runs' => 0,
                'failed' => $failed,
                'publishable_rate' => 0.0,
                'mean_global' => 0.0,
                'mean_signature' => 0.0,
                'mean_coverage' => 0.0,
                'total_cost' => 0.0,
            ];
        }

        $publishable = 0;
        $globalSum = 0;
        $signatureSum = 0;
        $coverageSum = 0;
        $costSum = 0.0;

        foreach ($runs as $run) {
            if ($run->isPublishable()) {
                $publishable++;
            }

            $globalSum += $run->globalScore;
            $signatureSum += $run->subscore('signature');
            $coverageSum += $run->subscore('coverage');
            $costSum += $run->cost;
        }

        return [
            'runs' => $count,
            'failed' => $failed,
            'publishable_rate' => round(100 * $publishable / $count, 1),
            'mean_global' => round($globalSum / $count, 1),
            'mean_signature' => round($signatureSum / $count, 1),
            'mean_coverage' => round($coverageSum / $count, 1),
            'total_cost' => round($costSum, 4),
        ];
    }
}
