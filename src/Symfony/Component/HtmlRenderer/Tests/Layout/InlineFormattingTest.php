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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\InlineFormatting;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Text\Hyphenation;

final class InlineFormattingTest extends TestCase
{
    public function testAnonymousFlexItemTrimsItsOwnCollapsibleBoundarySpaces()
    {
        $text = new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'Fruit ')]);
        $control = new Box(null, 'block', ['width' => '80px']);
        $box = new Box(null, 'flex', ['column-gap' => '8px'], [$text, $control]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 200, 100);
        $this->assertSame(40.0, $fragment->children[0]->bounds->width);
        $this->assertSame(48.0, $fragment->children[1]->bounds->x);
        $this->assertSame('Fruit ', $text->children[0]->text);
    }

    public function testCollapsedLineEndSpacesDoNotAffectAlignmentOrSemanticText()
    {
        $first = new Box(null, 'inline', [], [], 'A ');
        $last = new Box(null, 'inline', [], [], '  ');
        $box = new Box(null, 'block', ['text-align' => 'right'], [$first, $last]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 96, 100);
        $operations = (new Painter())->paint($fragment)->getOperations();
        $this->assertSame(['A'], array_column($operations, 'text'));
        $this->assertSame([88.0], array_column($operations, 'x'));
        $this->assertSame([8.0], array_column($operations, 'width'));
        $this->assertSame('A ', $first->text);
        $this->assertSame('  ', $last->text);
    }

    public function testPreservedLineEndSpacesRemainVisible()
    {
        foreach (['pre', 'pre-wrap', 'break-spaces'] as $whiteSpace) {
            // The box builder gives the inline box the white-space it inherits
            $box = new Box(null, 'block', ['white-space' => $whiteSpace], [new Box(null, 'inline', ['white-space' => $whiteSpace], [], 'A  ')]);
            $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 96, 100);
            $operations = (new Painter())->paint($fragment)->getOperations();
            $this->assertSame(['A  '], array_column($operations, 'text'));
            $this->assertSame([24.0], array_column($operations, 'width'));
        }
    }

    public function testRunBoundarySpacesKeepTheirAdvance()
    {
        $box = new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'Hello '), new Box(null, 'inline', [], [], 'World')]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 200, 100);
        $this->assertSame(48.0, $fragment->children[1]->bounds->x);
        $this->assertSame(['Hello ', 'World'], array_column((new Painter())->paint($fragment)->getOperations(), 'text'));
    }

    public function testWhitespaceRunBetweenElementsOccupiesOneAdvance()
    {
        $box = new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'A'), new Box(null, 'inline', [], [], " \n "), new Box(null, 'inline', [], [], 'B')]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 200, 100);
        $this->assertSame(16.0, $fragment->children[2]->bounds->x);
        $this->assertSame(' ', $fragment->children[1]->children[0]->text);
    }

    public function testForcedBreaksFlushLinesAndPreserveBlankLines()
    {
        $box = new Box(null, 'block', [], [new Box(null, 'inline', [], [], 'A'), new Box(null, 'line-break'), new Box(null, 'line-break'), new Box(null, 'inline', [], [], 'B')]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 200, 100);
        $this->assertSame(38.40625, $fragment->children[1]->bounds->y);
        $this->assertSame(57.609375, $fragment->bounds->height);
        $this->assertCount(2, $fragment->children);
    }

    public function testLongInlineUsesRemainingFirstLineAndFullSubsequentLine()
    {
        $html = '<style>main{width:100px;font-size:10px;line-height:10px}.atomic{display:inline-block;width:60px;height:10px}</style><main><i class="atomic"></i><span>one two three four</span><b>!</b></main>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(100, 100, null, null, null, null, [], ''));
        $span = $result->getDocument()->querySelector('span');
        $bounds = $result->getBounds($span);
        $this->assertGreaterThan(1, \count($bounds));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(60.0, $text[0]['x']);
        $this->assertSame('one two', $text[0]['text']);
        $this->assertSame(0.0, $text[1]['x']);
        $this->assertSame(12.0, $text[1]['y']);
        $this->assertSame('one two three four!', $result->getDocument()->querySelector('span')->textContent.$result->getDocument()->querySelector('b')->textContent);
        $lines = [];
        foreach ($text as $operation) {
            $lines[(string) $operation['y']] = ($lines[(string) $operation['y']] ?? '').$operation['text'];
        }
        $this->assertSame(['one two', 'three four!'], array_values($lines));
    }

    public function testNestedInlineStylesAndCjkKeepIdentityAcrossFragments()
    {
        $html = '<style>main{width:50px;font-size:10px;line-height:10px}.atomic{display:inline-block;width:30px;height:10px}em{color:red}</style><main><i class="atomic"></i><span>日<em>本語中文</em>文</span></main>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(50, 100, null, null, null, null, [], ''));
        $this->assertGreaterThan(1, \count($result->getBounds($result->getDocument()->querySelector('span'))));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(30.0, $text[0]['x']);
        $this->assertSame('日本語中文文', implode('', array_column($text, 'text')));
        $this->assertContains('#ff0000', array_column($text, 'color'));
    }

    public function testTrailingCollapsibleSpaceDoesNotMoveFittingWordToNextLine()
    {
        $html = '<style>main{width:80px;font-size:10px;line-height:10px}i{display:inline-block;width:65px;height:10px}</style><main><i></i><span>one two</span></main>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(80, 100, null, null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame('one', $text[0]['text']);
        $this->assertSame(65.0, $text[0]['x']);
        $this->assertSame('two', $text[1]['text']);
        $this->assertSame(0.0, $text[1]['x']);
        $this->assertSame(12.0, $text[1]['y']);
    }

    public function testPreLinePreservesSegmentBreaksWhileCollapsingHorizontalWhitespace()
    {
        $box = new Box(null, 'block', ['font-size' => '10px', 'line-height' => '10px', 'white-space' => 'pre-line'], [], "A   B\n   C\tD E");
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 100, 100);
        $text = array_values(array_filter((new Painter())->paint($fragment)->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['A B', 'C D E'], array_column($text, 'text'));
        $this->assertSame([0.0, 10.0], array_column($text, 'y'));
        $this->assertSame(20.0, $fragment->bounds->height);
    }

    public function testStyleBoundariesDoNotCreateWordBreakOpportunities()
    {
        $result = (new HtmlRenderer())->render('<style>p{width:32px;font-size:16px;line-height:16px}</style><p><span style="color:red">A</span>lpha</p>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame($text[0]['y'], $text[1]['y']);
        $this->assertSame(8.0, $text[1]['x']);
        $result = (new HtmlRenderer())->render('<style>p{width:48px;font-size:16px;line-height:16px;margin:0}</style><p>Hi <span>A</span>lpha</p>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(0.0, $text[1]['x']);
        $this->assertSame(16.0, $text[1]['y']);
        $this->assertSame($text[1]['y'], $text[2]['y']);
    }

    public function testAnywhereCanBreakAcrossTheSameStyledWord()
    {
        $result = (new HtmlRenderer())->render('<style>p{width:16px;font-size:16px;line-height:16px;margin:0;overflow-wrap:anywhere}</style><p><span>A</span>lpha</p>', new RenderingContext(100, 100));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame('Alpha', implode('', array_column($text, 'text')));
        $this->assertGreaterThan(0.0, max(array_column($text, 'y')));
    }

    /**
     * The first word of the text a box starts with is read from its first characters, whatever the length of that text,
     * without cutting the text into parts: a long text costs no more, and counts against no budget of inline fragments.
     */
    public function testFirstWordReadsOnlyTheStartOfTheText()
    {
        $this->assertSame('word', InlineFormatting::firstWord(new Box(null, 'inline', [], [], str_repeat('word ', 200000)), self::hyphenate(...))?->text);
        $document = \Dom\HTMLDocument::createEmpty();
        $this->assertSame('word', InlineFormatting::firstWord(new Box(null, 'inline', [], [new Box($document->createTextNode(str_repeat('word ', 200000)), 'inline')]), self::hyphenate(...))?->text);
        // A longer word is at least as wide as its first characters
        $this->assertSame(str_repeat('w', 64), InlineFormatting::firstWord(new Box(null, 'inline', [], [], str_repeat('w', 100000)), self::hyphenate(...))?->text);
    }

    /**
     * The first word ends at a soft hyphen where the line may break, as the line hyphenates it, without the hyphen the line
     * shows there: it may keep the word whole instead, which is no narrower than its start.
     */
    public function testFirstWordEndsAtASoftHyphenWhereTheLineMayBreak()
    {
        $this->assertSame('inter', InlineFormatting::firstWord(new Box(null, 'inline', [], [new Box(null, 'inline', [], [], "inter\u{00AD}nationalization cc")]), self::hyphenate(...))?->text);
        $this->assertSame('internationalization', InlineFormatting::firstWord(new Box(null, 'inline', ['hyphens' => 'none'], [], "inter\u{00AD}nationalization cc"), self::hyphenate(...))?->text);
        // hyphenate-limit-chars keeps the soft hyphens of words shorter than its limits
        $this->assertSame('under', InlineFormatting::firstWord(new Box(null, 'inline', ['hyphenate-limit-chars' => '6 6 3'], [], "under\u{00AD}stand\u{00AD}ably cc"), self::hyphenate(...))?->text);
        $this->assertSame('under', InlineFormatting::firstWord(new Box(null, 'inline', ['hyphenate-limit-chars' => '6 3 3'], [new Box(null, 'inline', ['hyphenate-limit-chars' => '6 3 3'], [], "under\u{00AD}st"), new Box(null, 'inline', [], [], 'and')]), self::hyphenate(...))?->text);
        // A dictionary hyphenates the word where the line does
        $this->assertSame('inter', InlineFormatting::firstWord(new Box(null, 'inline', ['hyphens' => 'auto'], [], 'internationalization cc'), static fn (string $text): string => str_replace('internationalization', "inter\u{00AD}nationalization", $text))?->text);
    }

    /**
     * A decorated box joined to the text before it stays on the line of that text when its word fits whole there, though
     * the start of that word before a soft hyphen and the hyphen would not, with letters narrower than the hyphen.
     */
    public function testDecoratedBoxJoinedToTextKeepsAWordNarrowerThanItsStartAndTheHyphenOnTheLine()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $width = 0;
                foreach (preg_split('//u', $text, -1, \PREG_SPLIT_NO_EMPTY) as $character) {
                    $width += match ($character) {
                        'l' => 4,
                        '-', "\u{2010}" => 10,
                        ' ' => 8,
                        "\u{00AD}" => 0,
                        default => 16,
                    };
                }

                return new TextMetrics($width, 12, 4);
            }
        };
        foreach ([144, 146, 149] as $width) {
            $session = (new HtmlRenderer())->createSession('<style>body{margin:0;font:16px/16px sans-serif}p{margin:0}b{padding-right:4px;background:red}</style><p style="width:'.$width.'px">xx aaaa<b id="b">fil&shy;l more</b></p>', new RenderingContext(800, 600, $measurer));
            $bounds = $session->render()->getBounds($session->getDocument()->getElementById('b'));
            $this->assertSame([104.0, 0.0, 40.0], [$bounds[0]->x, $bounds[0]->y, $bounds[0]->width], (string) $width);
        }
    }

    public function testFirstWordOfTextsWhoseSpacesDoNotCollapse()
    {
        foreach (['pre', 'pre-wrap', 'pre-line', 'break-spaces', 'nowrap'] as $whiteSpace) {
            $this->assertSame('word', InlineFormatting::firstWord(new Box(null, 'inline', ['white-space' => $whiteSpace], [], "word  more\ntext"), self::hyphenate(...))?->text, $whiteSpace);
        }
    }

    public function testNoFirstWordWhereItsEdgesTakeLessRoomOrItsHyphensMayMove()
    {
        $this->assertNull(InlineFormatting::firstWord(new Box(null, 'inline', ['letter-spacing' => '-1px'], [], 'word'), self::hyphenate(...)));
        $this->assertNull(InlineFormatting::firstWord(new Box(null, 'inline', [], [new Box(null, 'inline', ['margin-left' => '-4px'], [new Box(null, 'inline', [], [], 'word')])]), self::hyphenate(...)));
        $this->assertNull(InlineFormatting::firstWord(new Box(null, 'inline', [], [], ' word'), self::hyphenate(...)));
        $this->assertNull(InlineFormatting::firstWord(new Box(null, 'inline', [], [new Box(null, 'inline-block', [], [], 'word')]), self::hyphenate(...)));
        // A word the first characters cut short may be hyphenated elsewhere than the whole word
        $this->assertNull(InlineFormatting::firstWord(new Box(null, 'inline', ['hyphens' => 'auto'], [], str_repeat('w', 100)), self::hyphenate(...)));
        // or one that goes on into the next box
        $dictionary = static fn (string $text): string => str_replace('internationalization', "inter\u{00AD}nationalization", $text);
        $this->assertNull(InlineFormatting::firstWord(new Box(null, 'inline', ['hyphens' => 'auto'], [new Box(null, 'inline', ['hyphens' => 'auto'], [], 'inte'), new Box(null, 'inline', ['hyphens' => 'auto'], [], 'rnationalization')]), $dictionary));
        // or into the content after the box
        $this->assertNull(InlineFormatting::firstWord(new Box(null, 'inline', ['hyphens' => 'auto'], [new Box(null, 'inline', ['hyphens' => 'auto'], [], 'link')]), self::hyphenate(...)));
    }

    private static function hyphenate(string $text, Box $box): string
    {
        return Hyphenation::prepare($text, null, 'none' !== ($box->style['hyphens'] ?? 'manual'), Hyphenation::limits($box->style['hyphenate-limit-chars'] ?? 'auto'));
    }
}
