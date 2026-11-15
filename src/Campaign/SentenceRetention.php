<?php

declare(strict_types=1);

namespace AIForge\Campaign;

/**
 * Share of the source's sentences that reach the output word for word.
 *
 * The Quality Gate cannot see a model that summarises: completion reads the
 * last sentence and coverage the headings. This counts every sentence of six
 * words or more, compared on folded words so that markup, punctuation, accents
 * and typographic quotes do not count as changes. The tail (the last fifth of
 * the sentences) is reported apart, because that is where models condense.
 */
final class SentenceRetention
{
    public const MIN_WORDS = 6;

    private const TAIL_SHARE = 0.2;

    /**
     * @return array{sentences: int, kept: float, tail_kept: float}|null Percentages; null when the source has no sentence long enough.
     */
    public static function measure(string $markdown, string $output): ?array
    {
        $sentences = [];

        foreach ((new MarkdownDocument($markdown))->sentences() as $sentence) {
            $words = TextTools::words($sentence);

            if (\count($words) >= self::MIN_WORDS) {
                $sentences[] = ' ' . implode(' ', $words) . ' ';
            }
        }

        if ($sentences === []) {
            return null;
        }

        $haystack = ' ' . implode(' ', TextTools::words((new GenerationDocument($output))->plainText())) . ' ';
        $kept = array_map(static fn (string $sentence): bool => str_contains($haystack, $sentence), $sentences);
        $tail = \array_slice($kept, -max(1, (int) ceil(\count($kept) * self::TAIL_SHARE)));

        return [
            'sentences' => \count($kept),
            'kept' => self::percent($kept),
            'tail_kept' => self::percent($tail),
        ];
    }

    /**
     * @param bool[] $hits
     */
    private static function percent(array $hits): float
    {
        return round(100 * \count(array_filter($hits)) / \count($hits), 1);
    }
}
