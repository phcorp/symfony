<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class MergedTextPartsTest extends TestCase
{
    /** @param list<array{float, float, string}> $expected */
    #[DataProvider('provideLines')]
    public function testTheWordsOfALineArePlacedAsOneText(string $html, array $expected)
    {
        $this->assertSame($expected, self::texts($html));
    }

    public static function provideLines(): iterable
    {
        yield 'text after an inline element' => ['<p><b>ab</b> cd ef gh ij kl mn op</p>', [
            [0.0, 0.0, 'ab'], [16.0, 0.0, ' '], [24.0, 0.0, 'cd ef gh'],
            [0.0, 20.0, 'ij kl mn op'],
        ]];
        yield 'text in nested elements' => ['<p>ab <b><i>cd ef gh ij kl</i></b></p>', [
            [0.0, 0.0, 'ab '], [24.0, 0.0, 'cd ef gh'], [0.0, 20.0, 'ij kl'],
        ]];
        yield 'text without spaces' => ['<p><b>ab</b>漢字仮名漢字仮名漢字仮名</p>', [
            [0.0, 0.0, 'ab'], [16.0, 0.0, '漢字仮名漢字仮名漢字'], [0.0, 20.0, '仮名'],
        ]];
        yield 'a wrapped word whose trailing space hangs' => ['<div style="width: 64px"><b>a</b> bc de fg hi</div>', [
            [0.0, 0.0, 'a'], [8.0, 0.0, ' '], [16.0, 0.0, 'bc de'], [0.0, 20.0, 'fg hi'],
        ]];
        yield 'a last word that cannot leave the next element' => ['<p><b>ab</b> cd ef gh<i>ij</i> kl</p>', [
            [0.0, 0.0, 'ab'], [16.0, 0.0, ' '], [24.0, 0.0, 'cd ef'],
            [0.0, 20.0, 'gh'], [16.0, 20.0, 'ij'], [32.0, 20.0, ' '], [40.0, 20.0, 'kl'],
        ]];
    }

    public function testAJustifiedLineOfOneTextSpacesItsWords()
    {
        $texts = self::texts('<div style="text-align-last: justify"><b>a</b> abcdefghijkl ab cd ef</div>');

        $this->assertSame([[0.0, 'ab'], [42.0, 'cd'], [84.0, 'ef']], array_values(\array_map(static fn (array $text): array => [$text[0], $text[2]], array_filter($texts, static fn (array $text): bool => 40.0 === $text[1] && '' !== trim($text[2])))));
    }

    public function testAJustifiedLineStartingWithAWrappedWordSpacesItsWords()
    {
        $texts = self::texts('<p style="width: 82px; text-align: justify">aaaa <i>bb</i> x dddd ccc <i>ab-cd</i></p>');

        $this->assertContains([58.0, 20.0, 'ccc'], $texts);
    }

    public function testALineWithRightToLeftTextKeepsItsWordsApart()
    {
        $texts = array_column(self::texts('<p><b>ab</b> cd שלום 12 ef gh ij</p>'), 2);

        $this->assertContains('cd ', $texts);
        $this->assertContains('12 ', $texts);
    }

    public function testTheTextOfAJustifiedLineIsBoxedByItsRunsOnly()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>b { font-weight: inherit }</style><body style="margin: 0"><div style="text-align-last: justify"><b>a</b> abcdefghijkl ab cd ef</div>', \LIBXML_NOERROR);
        $result = (new HtmlRenderer())->createSession($document, new RenderingContext(100, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''))->render();
        $bounds = \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width], $result->getBounds($document->querySelector('div')->lastChild));

        // The runs span the 16px content area of the font, in the middle of the 20px lines
        $this->assertSame([[8.0, 2.0, 0.0], [0.0, 22.0, 96.0], [0.0, 42.0, 16.0], [16.0, 42.0, 26.0], [42.0, 42.0, 16.0], [58.0, 42.0, 26.0], [84.0, 42.0, 16.0]], $bounds);
    }

    /** @return list<array{float, float, string}> */
    private static function texts(string $html): array
    {
        $result = (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString('<!doctype html><style>b { font-weight: inherit } p { margin: 0 }</style><body>'.$html, \LIBXML_NOERROR), new RenderingContext(100, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''))->render();
        $texts = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('text' === $operation['type']) {
                $texts[] = [$operation['x'], $operation['y'], $operation['text']];
            }
        }

        return $texts;
    }
}
