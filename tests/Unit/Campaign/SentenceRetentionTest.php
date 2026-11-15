<?php

declare(strict_types=1);

namespace AIForge\DevTools\Tests\Unit\Campaign;

use AIForge\Campaign\SentenceRetention;
use AIForge\DevTools\Tests\Unit\TestCase;

class SentenceRetentionTest extends TestCase
{
    private const MARKDOWN = <<<'MD'
        # Fixer ses tarifs en 2026

        Le premier calcul part de vos charges fixes réelles. Il ajoute ensuite la marge que vous visez.

        ## Communiquer

        - **Assurance** : énoncez vos tarifs clairement, comme une évidence.

        Réévaluez vos tarifs tous les ans, sans attendre la demande. Vos clients fidèles le comprendront très bien.
        MD;

    private static function paragraph(string $html): string
    {
        return "<!-- wp:paragraph -->\n<p>{$html}</p>\n<!-- /wp:paragraph -->\n";
    }

    public function testCountsOnlySentencesOfSixWordsOrMore(): void
    {
        $result = SentenceRetention::measure(self::MARKDOWN, '');

        $this->assertSame(5, $result['sentences'], 'the title and "Communiquer" are too short');
        $this->assertSame(0.0, $result['kept']);
    }

    public function testMarkupPunctuationAndAccentsAreNotChanges(): void
    {
        $output = self::paragraph('Le premier calcul part de vos <strong>charges fixes</strong> r&eacute;elles ! Il ajoute ensuite la marge que vous visez')
            . self::paragraph('<strong>Assurance :</strong> Énoncez vos tarifs clairement – comme une évidence.')
            . self::paragraph('Réévaluez vos tarifs tous les ans, sans attendre la demande. Vos clients fidèles le comprendront très bien.');

        $this->assertSame(['sentences' => 5, 'kept' => 100.0, 'tail_kept' => 100.0], SentenceRetention::measure(self::MARKDOWN, $output));
    }

    public function testASummarisedEndingShowsInTheTail(): void
    {
        $output = self::paragraph('Le premier calcul part de vos charges fixes réelles. Il ajoute ensuite la marge que vous visez.')
            . self::paragraph('Assurance : énoncez vos tarifs clairement, comme une évidence.')
            . self::paragraph('Réévaluez-les tous les ans.');

        $result = SentenceRetention::measure(self::MARKDOWN, $output);

        $this->assertSame(60.0, $result['kept']);
        $this->assertSame(0.0, $result['tail_kept']);
    }

    public function testASourceWithoutLongSentencesIsNotMeasured(): void
    {
        $this->assertNull(SentenceRetention::measure("# Titre\n\nCourt.", '<p>Court.</p>'));
    }
}
