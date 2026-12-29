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
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SoftHyphenWrappingTest extends TestCase
{
    #[DataProvider('wrappingCases')]
    public function testAuthoredHyphensPrecedeEmergencyBreaks(string $hyphens, string $wrap, array $expected, int $viewport, int $density)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body,p{margin:0}p{font:16px/20px monospace;width:12ch;hyphens:'.$hyphens.';overflow-wrap:'.$wrap.'}</style><p id="p" lang="en">Automatic hyphenation breaks super&shy;califragilistic words.</p>');
        $paragraph = $document->querySelector('#p');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext($viewport, 900, null, null, null, new FontStyle('monospace', 16, 20), ['resolution' => $density.'dppx']));
        $lines = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('text' === $operation['type']) {
                $lines[(int) $operation['y']] = ($lines[(int) $operation['y']] ?? '').$operation['text'];
            }
        }
        $this->assertSame($expected, array_values($lines));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($paragraph, $document->querySelector('#p'));
        $this->assertSame("Automatic hyphenation breaks super\u{AD}califragilistic words.", $paragraph->textContent);
    }

    public static function wrappingCases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/soft-hyphen-chrome.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ([390, 768, 1440] as $viewport) {
            foreach ([1, 2] as $density) {
                foreach ($reference['cases'] as $case) {
                    yield $case['hyphens'].' '.$case['wrap'].' '.$viewport.' '.$density => [$case['hyphens'], $case['wrap'], $case['result']['lines'], $viewport, $density];
                }
            }
        }
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('spacesAfterSoftHyphenCases')]
    public function testALineBreakingAtTheSpacesAfterASoftHyphenShowsItsHyphen(string $html, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body,p{margin:0}p{font:16px/20px monospace;width:3.5ch}</style><p>'.$html.'</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(390, 300, null, null, null, new FontStyle('monospace', 16, 20)));
        $lines = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('text' === $operation['type']) {
                $lines[(int) $operation['y']] = ($lines[(int) $operation['y']] ?? '').$operation['text'];
            }
        }
        $this->assertSame($expected, \array_map(rtrim(...), array_values($lines)));
    }

    public static function spacesAfterSoftHyphenCases(): iterable
    {
        // Like Chrome, which draws the hyphen when the soft hyphen and the spaces after it are of the same text
        yield 'one text' => ['ab&shy; cd', ['ab-', 'cd']];
        yield 'collapsed spaces' => ['ab&shy;  cd', ['ab-', 'cd']];
        yield 'hyphen overflowing the line' => ['ab&shy; cdefg', ['ab-', 'cdefg']];
        yield 'text after a box' => ['<b>x</b>ab&shy; cd', ['xab-', 'cd']];
        yield 'text before a box' => ['ab&shy; cd<b>x</b>', ['ab-', 'cdx']];
        yield 'spaces of another text' => ['<span>ab&shy;</span> cd', ['ab', 'cd']];
        yield 'spaces ending an element' => ['<span>ab&shy; </span>cd', ['ab', 'cd']];
        yield 'spaces in another element' => ['ab&shy;<b> </b>cd', ['ab', 'cd']];
    }

    public function testPreservingHyphensKeepsTheNormalFragmentBudget()
    {
        $remaining = 1;
        $this->expectException(\LengthException::class);
        InlineFormatting::split(new Box(null, 'inline', [], [], "a\u{AD}b c"), false, $remaining);
    }

    public function testPreservingHyphensKeepsTheEmergencyGraphemeBudget()
    {
        $remaining = 100000;
        $this->expectException(\LengthException::class);
        InlineFormatting::split(new Box(null, 'inline', ['overflow-wrap' => 'anywhere'], [], str_repeat('a', 100000)."\u{AD}"), true, $remaining);
    }
}
