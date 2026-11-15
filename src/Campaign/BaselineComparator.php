<?php

declare(strict_types=1);

namespace AIForge\Campaign;

/**
 * Per-combo deltas between a stored baseline report and a fresh one.
 *
 * A drop in publishable rate always outranks a rise in mean score: a higher
 * mean with fewer publishable runs means the failures got worse, not better.
 *
 * Refuses reports from different corpora: comparing combo keys across two
 * corpora would diff unrelated pages.
 */
final class BaselineComparator
{
    public const STATUS_REGRESSION = 'regression';
    public const STATUS_IMPROVEMENT = 'improvement';
    public const STATUS_STABLE = 'stable';
    public const STATUS_NEW = 'new';
    public const STATUS_MISSING = 'missing';

    /** Mean-score movement below this is noise. */
    private const GLOBAL_THRESHOLD = 2.0;

    /**
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return array<int, array{combo: string, status: string, publishable_delta: float, global_delta: float, signature_delta: float, coverage_delta: float}>
     */
    public static function compare(array $baseline, array $current): array
    {
        self::assertSameCorpus($baseline, $current);

        $baseCombos = \is_array($baseline['combos'] ?? null) ? $baseline['combos'] : [];
        $currCombos = \is_array($current['combos'] ?? null) ? $current['combos'] : [];

        $keys = array_keys($baseCombos + $currCombos);
        $rows = [];

        foreach ($keys as $key) {
            $inBase = \array_key_exists($key, $baseCombos);
            $inCurr = \array_key_exists($key, $currCombos);

            if (!$inBase) {
                $rows[] = self::row((string) $key, self::STATUS_NEW, 0.0, 0.0, 0.0, 0.0);
                continue;
            }

            if (!$inCurr) {
                $rows[] = self::row((string) $key, self::STATUS_MISSING, 0.0, 0.0, 0.0, 0.0);
                continue;
            }

            $publishableDelta = self::delta($currCombos[$key], $baseCombos[$key], 'publishable_rate');
            $globalDelta = self::delta($currCombos[$key], $baseCombos[$key], 'mean_global');
            $signatureDelta = self::delta($currCombos[$key], $baseCombos[$key], 'mean_signature');
            // Reports written before coverage was aggregated carry no mean to subtract.
            $coverageDelta = isset($currCombos[$key]['mean_coverage'], $baseCombos[$key]['mean_coverage'])
                ? self::delta($currCombos[$key], $baseCombos[$key], 'mean_coverage')
                : 0.0;

            $rows[] = self::row(
                (string) $key,
                self::classify($publishableDelta, $globalDelta),
                $publishableDelta,
                $globalDelta,
                $signatureDelta,
                $coverageDelta
            );
        }

        return $rows;
    }

    /**
     * @param array<int, array{combo: string, status: string, publishable_delta: float, global_delta: float, signature_delta: float, coverage_delta: float}> $rows
     */
    public static function toMarkdown(array $rows): string
    {
        $lines = [];
        $lines[] = '| combo | status | Δ publishable | Δ global | Δ signature | Δ coverage |';
        $lines[] = '|---|---|---|---|---|---|';

        foreach ($rows as $row) {
            $lines[] = \sprintf(
                '| %s | %s | %+.1f%% | %+.1f | %+.1f | %+.1f |',
                $row['combo'],
                $row['status'],
                $row['publishable_delta'],
                $row['global_delta'],
                $row['signature_delta'],
                $row['coverage_delta']
            );
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Per-model deltas over publishable runs (report key `models`), the shape
     * the S26 decision rule reads. Reports written before that key existed
     * give no rows. Verdicts stay with the reader: the band is the spec's.
     *
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     * @return array<int, array{model: string, publishable_delta: int, global_delta: float, signature_delta: float, coverage_delta: float, retention_delta: ?float, retention_tail_delta: ?float}>
     */
    public static function compareModels(array $baseline, array $current): array
    {
        self::assertSameCorpus($baseline, $current);

        $baseModels = \is_array($baseline['models'] ?? null) ? $baseline['models'] : [];
        $currModels = \is_array($current['models'] ?? null) ? $current['models'] : [];
        $rows = [];

        foreach (array_keys(array_intersect_key($currModels, $baseModels)) as $model) {
            $base = \is_array($baseModels[$model]) ? $baseModels[$model] : [];
            $curr = \is_array($currModels[$model]) ? $currModels[$model] : [];

            $rows[] = [
                'model' => (string) $model,
                'publishable_delta' => (int) ($curr['publishable'] ?? 0) - (int) ($base['publishable'] ?? 0),
                'global_delta' => self::delta($curr, $base, 'mean_global'),
                'signature_delta' => self::delta($curr, $base, 'mean_signature'),
                'coverage_delta' => self::delta($curr, $base, 'mean_coverage'),
                'retention_delta' => self::optionalDelta($curr, $base, 'mean_retention'),
                'retention_tail_delta' => self::optionalDelta($curr, $base, 'mean_retention_tail'),
            ];
        }

        return $rows;
    }

    /**
     * @param array<int, array{model: string, publishable_delta: int, global_delta: float, signature_delta: float, coverage_delta: float, retention_delta: ?float, retention_tail_delta: ?float}> $rows
     */
    public static function modelsToMarkdown(array $rows): string
    {
        $lines = [];
        $lines[] = '| model | Δ publishable | Δ global | Δ signature | Δ coverage | Δ retention | Δ retention, tail |';
        $lines[] = '|---|---|---|---|---|---|---|';
        $signed = static fn (?float $delta): string => $delta === null ? '-' : \sprintf('%+.1f', $delta);

        foreach ($rows as $row) {
            $lines[] = \sprintf(
                '| %s | %+d | %+.1f | %+.1f | %+.1f | %s | %s |',
                $row['model'],
                $row['publishable_delta'],
                $row['global_delta'],
                $row['signature_delta'],
                $row['coverage_delta'],
                $signed($row['retention_delta']),
                $signed($row['retention_tail_delta'])
            );
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed> $baseline
     * @param array<string, mixed> $current
     */
    private static function assertSameCorpus(array $baseline, array $current): void
    {
        if (($baseline['corpus'] ?? null) !== ($current['corpus'] ?? null)) {
            throw new \InvalidArgumentException(\sprintf(
                'Cannot compare a report on %s with one on %s.',
                self::describe($baseline),
                self::describe($current)
            ));
        }
    }

    private static function classify(float $publishableDelta, float $globalDelta): string
    {
        if ($publishableDelta < 0.0 || $globalDelta <= -self::GLOBAL_THRESHOLD) {
            return self::STATUS_REGRESSION;
        }

        if ($globalDelta >= self::GLOBAL_THRESHOLD) {
            return self::STATUS_IMPROVEMENT;
        }

        return self::STATUS_STABLE;
    }

    /**
     * @param array<string, mixed> $report
     */
    private static function describe(array $report): string
    {
        return isset($report['corpus'])
            ? 'corpus ' . $report['corpus']
            : 'source batch ' . ($report['source_batch'] ?? '?');
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $baseline
     */
    private static function optionalDelta(array $current, array $baseline, string $field): ?float
    {
        if (!isset($current[$field], $baseline[$field])) {
            return null;
        }

        return self::delta($current, $baseline, $field);
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $baseline
     */
    private static function delta(array $current, array $baseline, string $field): float
    {
        return round((float) ($current[$field] ?? 0.0) - (float) ($baseline[$field] ?? 0.0), 1);
    }

    /**
     * @return array{combo: string, status: string, publishable_delta: float, global_delta: float, signature_delta: float, coverage_delta: float}
     */
    private static function row(
        string $combo,
        string $status,
        float $publishableDelta,
        float $globalDelta,
        float $signatureDelta,
        float $coverageDelta
    ): array {
        return [
            'combo' => $combo,
            'status' => $status,
            'publishable_delta' => $publishableDelta,
            'global_delta' => $globalDelta,
            'signature_delta' => $signatureDelta,
            'coverage_delta' => $coverageDelta,
        ];
    }
}
