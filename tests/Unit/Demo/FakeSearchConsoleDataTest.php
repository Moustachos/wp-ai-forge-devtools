<?php

declare(strict_types=1);

namespace AIForge\DevTools\Tests\Unit\Demo;

use AIForge\Demo\FakeSearchConsoleData;
use AIForge\DevTools\Tests\Unit\TestCase;

final class FakeSearchConsoleDataTest extends TestCase
{
    private function data(): FakeSearchConsoleData
    {
        $pages = [];
        foreach ([11, 22, 33, 44, 55, 66] as $id) {
            $pages[] = ['id' => $id, 'url' => "https://demo.example/post-{$id}/", 'title' => "Café de spécialité numéro {$id} à Paris"];
        }

        return new FakeSearchConsoleData($pages, ['https://demo.example/', 'https://other.example/'], '2026-11-29');
    }

    private function query(array $dimensions, int $startRow = 0, int $rowLimit = 25000): array
    {
        return $this->data()->respond([
            'startDate' => '2026-10-31',
            'endDate' => '2026-11-27',
            'dimensions' => $dimensions,
            'dataState' => 'final',
            'startRow' => $startRow,
            'rowLimit' => $rowLimit,
        ]);
    }

    public function testIsDeterministic(): void
    {
        $this->assertSame($this->query(['page', 'query']), $this->query(['page', 'query']));
    }

    public function testDatesStopTwoDaysBeforeToday(): void
    {
        $response = $this->data()->respond([
            'startDate' => '2026-11-19',
            'endDate' => '2026-11-29',
            'dimensions' => ['date'],
            'dataState' => 'final',
        ]);

        $dates = array_map(static fn (array $row): string => $row['keys'][0], $response['rows']);
        $this->assertSame('2026-11-27', max($dates));
        $this->assertSame('2026-11-19', min($dates));
        $this->assertCount(9, $dates);
    }

    public function testPagesCoverMostPostsAndLeaveTheLastTwoWithoutData(): void
    {
        $urls = array_map(static fn (array $row): string => $row['keys'][0], $this->query(['page'])['rows']);

        $withData = array_filter([11, 22, 33, 44, 55, 66], static function (int $id) use ($urls): bool {
            foreach ($urls as $url) {
                if (str_contains($url, "post-{$id}")) {
                    return true;
                }
            }

            return false;
        });
        $this->assertCount(4, $withData);
        $this->assertContains('https://demo.example/', $urls);
        $this->assertContains('https://other.example/', $urls);
    }

    public function testTheTopPageAlsoComesWithAParameterVariant(): void
    {
        $urls = array_map(static fn (array $row): string => $row['keys'][0], $this->query(['page'])['rows']);

        $this->assertNotEmpty(array_filter($urls, static fn (string $url): bool => str_contains($url, '?utm_source=newsletter')));
    }

    public function testRowsAreSortedByClicksAndPaginated(): void
    {
        $all = $this->query(['page', 'query'])['rows'];
        $clicks = array_column($all, 'clicks');
        $sorted = $clicks;
        rsort($sorted);
        $this->assertSame($sorted, $clicks);

        $second = $this->query(['page', 'query'], 3, 3)['rows'];
        $this->assertSame(\array_slice($all, 3, 3), $second);
    }

    public function testPastTheEndThereAreNoRows(): void
    {
        $response = $this->query(['page'], 10000, 10);

        $this->assertArrayNotHasKey('rows', $response);
        $this->assertSame('byPage', $response['responseAggregationType']);
    }

    public function testTheTopPageCarriesInjectionShapedQueries(): void
    {
        $queries = array_map(static fn (array $row): string => $row['keys'][1], $this->query(['page', 'query'])['rows']);

        $this->assertNotEmpty(array_filter($queries, static fn (string $q): bool => str_contains($q, "\n")));
        $this->assertNotEmpty(array_filter($queries, static fn (string $q): bool => str_contains($q, '{{')));
        $this->assertNotEmpty(array_filter($queries, static fn (string $q): bool => str_contains($q, "\u{200B}")));
    }

    public function testFiguresAreConsistent(): void
    {
        foreach ($this->query(['page', 'query'])['rows'] as $row) {
            $this->assertGreaterThan(0, $row['impressions']);
            $this->assertLessThanOrEqual($row['impressions'], $row['clicks']);
            $this->assertGreaterThanOrEqual(1.0, $row['position']);
            $this->assertEqualsWithDelta($row['clicks'] / $row['impressions'], $row['ctr'], 0.0001);
        }
    }

    public function testAnUnknownDimensionSetAnswersNoRows(): void
    {
        $this->assertArrayNotHasKey('rows', $this->query(['country']));
    }
}
