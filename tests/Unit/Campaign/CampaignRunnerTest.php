<?php

declare(strict_types=1);

namespace AIForge\DevTools\Tests\Unit\Campaign;

use AIForge\Campaign\CampaignRunner;
use AIForge\DevTools\Tests\Unit\TestCase;

/**
 * Only the pure scheduling arithmetic is unit-tested here. The WordPress glue
 * (REST creation, polling, meta collection) is verified by a real campaign run.
 */
class CampaignRunnerTest extends TestCase
{
    public function testFillsEveryFreeSlotWhenNothingIsRunning(): void
    {
        $this->assertSame(4, CampaignRunner::launchableCount(0, 4, 7));
    }

    public function testLaunchesNothingWhenTheWindowIsFull(): void
    {
        $this->assertSame(0, CampaignRunner::launchableCount(4, 4, 3));
    }

    public function testLaunchesOnlyTheFreeSlots(): void
    {
        $this->assertSame(1, CampaignRunner::launchableCount(3, 4, 7));
    }

    public function testNeverLaunchesMoreThanTheCombosLeft(): void
    {
        $this->assertSame(1, CampaignRunner::launchableCount(2, 4, 1));
    }

    public function testClampsToZeroWhenAlreadyOverTheWindow(): void
    {
        // A human may have launched tasks alongside the campaign.
        $this->assertSame(0, CampaignRunner::launchableCount(6, 4, 7));
    }

    public function testLaunchesNothingWhenNoCombosRemain(): void
    {
        $this->assertSame(0, CampaignRunner::launchableCount(0, 4, 0));
    }

    public function testDefaultWindowLeavesOneSlotUnderThePluginCap(): void
    {
        // The main plugin rejects creation at 5 active roots per user (HTTP 429).
        $this->assertSame(4, CampaignRunner::MAX_IN_FLIGHT);
    }

    // --- File count ---

    public function testNoRequestedCountUsesEverythingAvailable(): void
    {
        $this->assertSame(2, CampaignRunner::fileCount(null, 2));
    }

    public function testRequestedCountIsHonouredWhenAvailable(): void
    {
        $this->assertSame(2, CampaignRunner::fileCount(2, 5));
    }

    public function testRequestedCountIsClampedToWhatTheBatchHolds(): void
    {
        // The caller is warned about this; it must never pass silently.
        $this->assertSame(1, CampaignRunner::fileCount(2, 1));
    }

    public function testNonPositiveRequestFallsBackToAvailable(): void
    {
        $this->assertSame(3, CampaignRunner::fileCount(0, 3));
        $this->assertSame(3, CampaignRunner::fileCount(-1, 3));
    }

    // --- Files meta ---

    public function testFilesMetaCarriesTheCorpusIdAsSourceFilename(): void
    {
        $meta = CampaignRunner::filesMeta([['id' => 'hard-01', 'markdown' => "# Atelier Brun\n\nTexte"]], 2138, 'Page d’atterrissage');

        $this->assertSame([[
            'index' => 0,
            'template_id' => 2138,
            'template_name' => 'Page d’atterrissage',
            'content_title' => 'Atelier Brun',
            'draft_title' => null,
            'original_format' => 'markdown',
            'source_filename' => 'hard-01',
        ]], $meta);
    }

    public function testFilesMetaFromABatchHasNoSourceFilename(): void
    {
        $meta = CampaignRunner::filesMeta([['id' => null, 'markdown' => 'no title']], 1, 't');

        $this->assertSame('Untitled', $meta[0]['content_title']);
        $this->assertArrayNotHasKey('source_filename', $meta[0]);
    }

    public function testDecodeCountsKeepsOnlyNamedWholeCounts(): void
    {
        $this->assertSame(
            ['columns_swapped' => 2, 'stray_void_removed' => 0],
            CampaignRunner::decodeCounts('{"columns_swapped":2,"stray_void_removed":0,"bad":-1,"text":"3","0":4,"f":1.5}')
        );
        $this->assertSame([], CampaignRunner::decodeCounts(null));
        $this->assertSame([], CampaignRunner::decodeCounts('not json'));
        $this->assertSame([], CampaignRunner::decodeCounts('[1,2]'));
    }
}
