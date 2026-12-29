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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TextIndentLayoutTest extends TestCase
{
    #[DataProvider('provideRows')]
    public function testIndentChangesLineRoomBeforeWrapping(string $css, string $text, array $expected)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body,p{margin:0;font:16px/16px monospace}p{box-sizing:border-box;width:80px;'.$css.'}</style><p>'.$text.'</p>', new RenderingContext(160, 800, new MonospaceTextMeasurer(), null, null, null, [], ''));
        $rows = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('text' === $operation['type'] && '' !== trim($operation['text'])) {
                $row = (int) round($operation['y'] / 16);
                $col = (int) round($operation['x'] / 8);
                $rows[$row] ??= '';
                $rows[$row] = str_pad($rows[$row], max(0, $col)).$operation['text'];
            }
        }
        $this->assertSame($expected, array_values(\array_map(rtrim(...), $rows)));
    }

    public static function provideRows(): iterable
    {
        $text = 'one two three four five six';
        yield 'length' => ['text-indent:4ch', $text, ['    one', 'two three', 'four five', 'six']];
        yield 'padding' => ['padding-left:2ch;text-indent:-2ch', $text, ['one two', '  three', '  four', '  five six']];
        yield 'hanging' => ['text-indent:2ch hanging', $text, ['one two', '  three', '  four', '  five six']];
        yield 'percentage' => ['text-indent:40%', $text, ['    one', 'two three', 'four five', 'six']];
        yield 'each-line' => ['text-indent:2ch each-line', 'one two<br>three', ['  one two', '  three']];
        yield 'first-only' => ['text-indent:2ch', 'one two<br>three', ['  one two', 'three']];
        yield 'nested' => ['text-indent:2ch', '<span>one <b>two three</b></span> four five six', ['  one two', 'three four', 'five six']];
        yield 'inline override ignored' => ['text-indent:2ch', '<span style="text-indent:7ch">one two</span> three four', ['  one two', 'three four']];
        yield 'pre-line' => ['white-space:pre-line;text-indent:2ch each-line', "one two\nthree four", ['  one two', '  three', 'four']];
        yield 'both' => ['text-indent:2ch hanging each-line', 'one two<br>three four five six', ['one two', 'three four', '  five six']];
        yield 'first overflow' => ['text-indent:8ch', $text, ['        one', 'two three', 'four five', 'six']];
        yield 'partial float' => ['text-indent:2ch', '<span style="float:left;width:3ch;height:32px"></span>'.$text, ['     one', '   two', 'three four', 'five six']];
        yield 'negative float' => ['text-indent:-2ch', '<span style="float:left;width:3ch;height:32px"></span>'.$text, [' one two', '   three', 'four five', 'six']];
        yield 'float deferral' => ['text-indent:2ch', '<span style="float:left;width:10ch;height:32px"></span>one two three', ['  one two', 'three']];
    }

    #[DataProvider('provideIntrinsic')]
    public function testIntrinsicContributionsFollowTheFirstWordAndForcedParagraphs(string $indent, string $size, float $expected, string $display = 'inline-block', string $text = 'one two three', string $whiteSpace = 'normal')
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}#p{display:'.$display.';width:'.$size.';text-indent:'.$indent.';white-space:'.$whiteSpace.'}</style><div id="p">'.$text.'</div>', new RenderingContext(800, 800, new MonospaceTextMeasurer(), null, null, null, [], ''));
        $this->assertSame($expected, $result->getBounds($result->getDocument()->getElementById('p'))[0]->width);
    }

    public function testGenericNegativeIndentKeepsChromeOverflowInsteadOfMovingOtherLines()
    {
        $result = new HtmlRenderer()->render('<style>p{margin:0;width:80px;font:16px/16px monospace;text-indent:-3ch}</style><p>one two three four five six</p>', new RenderingContext(160, 160, new MonospaceTextMeasurer(), null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(-24.0, $text[0]['x']);
        $this->assertSame('one two three', implode('', array_column(array_filter($text, static fn (array $operation): bool => 0.0 === $operation['y']), 'text')));
        $this->assertSame(0.0, array_values(array_filter($text, static fn (array $operation): bool => 16.0 === $operation['y']))[0]['x']);
    }

    public function testPercentageUsesOwnContentWidthAndPreservesFractionalAndRtlLeadingEdges()
    {
        foreach ([['padding:0 16px;text-indent:50%', 40.0], ['text-indent:1.25ch', 10.0]] as [$css, $x]) {
            $result = new HtmlRenderer()->render('<style>html,body,p{margin:0;font:16px/16px monospace}p{box-sizing:border-box;width:80px;'.$css.'}</style><p>one two three</p>', new RenderingContext(160, 160, new MonospaceTextMeasurer(), null, null, null, [], ''));
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame($x, $text[0]['x']);
            $this->assertSame(80.0, $result->getBounds($result->getDocument()->querySelector('p'))[0]->width);
        }
        $result = new HtmlRenderer()->render('<style>html,body,p{margin:0;font:16px/16px monospace}p{width:80px;direction:rtl;text-indent:2ch}</style><p>אבג דהו זחט יכל מנס</p>', new RenderingContext(160, 160, new MonospaceTextMeasurer(), null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(64.0, max(\array_map(static fn (array $operation): float => $operation['x'] + $operation['width'], array_filter($text, static fn (array $operation): bool => 0.0 === $operation['y']))));
        $this->assertSame(80.0, max(\array_map(static fn (array $operation): float => $operation['x'] + $operation['width'], array_filter($text, static fn (array $operation): bool => 16.0 === $operation['y']))));
    }

    public function testDirectTextSharesForcedLineStateWithoutRestartingFirstLineStyles()
    {
        $metrics = new MonospaceTextMeasurer();
        $box = new \Symfony\Component\HtmlRenderer\Layout\Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px', 'text-indent' => '2ch each-line', 'white-space' => 'pre-line'], [], "one two\nthree four");
        $fragment = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine($metrics)->layout($box, 80, 160);
        $lines = array_values(array_filter($fragment->children, static fn ($child): bool => null !== $child->text));
        $this->assertSame(['one two', 'three', 'four'], array_column($lines, 'text'));
        $this->assertSame([16.0, 16.0, 0.0], \array_map(static fn ($child): float => $child->bounds->x, $lines));
        $result = new HtmlRenderer()->render('<style>html,body,p{margin:0;font:16px/16px monospace}p{width:80px;text-indent:2ch each-line}p::first-line{color:red}</style><p>one two<br>three</p>', new RenderingContext(160, 160, $metrics, null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['#ff0000'], array_values(array_unique(array_column(array_filter($text, static fn (array $operation): bool => 0.0 === $operation['y']), 'color'))));
        $this->assertSame(['#000000'], array_values(array_unique(array_column(array_filter($text, static fn (array $operation): bool => 16.0 === $operation['y']), 'color'))));
    }

    public function testPreparedIndentPartsShareTheExistingBudgetAcrossScrollbarPassesAndLayouts()
    {
        $metrics = new class implements \Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface {
            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?\Symfony\Component\HtmlRenderer\Font\FontStyle $font = null): float
            {
                return $length;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 8.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                return $lengths;
            }
        };
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p></p>');
        $text = $document->createTextNode(str_repeat("a\n", 20000));
        $style = ['font-size' => '16px', 'line-height' => '16px', 'white-space' => 'pre-line', 'text-indent' => '2ch each-line', 'height' => '32px', 'overflow-x' => 'auto', 'overflow-y' => 'auto'];
        $box = new \Symfony\Component\HtmlRenderer\Layout\Box($document->querySelector('p'), 'block', $style, [new \Symfony\Component\HtmlRenderer\Layout\Box($text, 'inline', $style)]);
        $engine = new \Symfony\Component\HtmlRenderer\Layout\LayoutEngine(new MonospaceTextMeasurer(), $metrics);
        $first = $engine->layout($box, 80, 32);
        $this->assertSame(32.0, $first->bounds->height);
        $this->assertGreaterThan(300000.0, $first->scroll->maxY);
        $text->data = "b\nc";
        $second = $engine->layout($box, 80, 32);
        $this->assertSame(['b', 'c'], array_column(array_values(array_filter(new \Symfony\Component\HtmlRenderer\Paint\Painter()->paint($second)->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'])), 'text'));
        $text->data = str_repeat("a\n", 50001);
        $this->expectException(\LengthException::class);
        $engine->layout($box, 80, 32);
    }

    public function testNestedBlocksAndAtomicInlineContainersPrepareTheirOwnForcedLines()
    {
        foreach (['block', 'flow-root', 'inline-block'] as $display) {
            foreach (["one two\nthree four", 'one two<br>three four'] as $text) {
                $result = new HtmlRenderer()->render('<!doctype html><style>html,body,div{margin:0;font:16px/16px monospace}#outer{width:160px;text-indent:2ch each-line;white-space:pre-line}#inner{display:'.$display.';width:80px}</style><div id="outer"><div id="inner">'.$text.'</div></div>', new RenderingContext(200, 200, new MonospaceTextMeasurer(), null, null, null, [], ''));
                $inner = $result->getDocument()->querySelector('#inner');
                $left = $result->getBounds($inner)[0]->x;
                $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '' !== trim($operation['text'])));
                $this->assertSame('one two', rtrim($operations[0]['text']));
                $this->assertSame($left + 16.0, $operations[0]['x']);
                $three = array_values(array_filter($operations, static fn (array $operation): bool => 'three' === rtrim($operation['text'])))[0];
                $this->assertSame($left + 16.0, $three['x']);
                $this->assertSame(16.0, $three['y'] - $operations[0]['y']);
                $this->assertSame($text, $inner->innerHTML);
            }
        }
    }

    public function testDeepInheritedBlocksKeepPreparationMetadataInsideTheirInlineBoundary()
    {
        foreach ([20, 40, 80] as $depth) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body,div{margin:0;font:16px/16px monospace}div{width:80px;text-indent:2ch each-line;white-space:pre-line}</style>'.str_repeat('<div>', $depth).'one two'."\n".'three four'.str_repeat('</div>', $depth), new RenderingContext(160, 160, new MonospaceTextMeasurer(), null, null, null, [], ''));
            $inlineOwner = $result->getDocument()->querySelectorAll('div')->item($depth - 1);
            $seen = [];
            $flagged = 0;
            $check = static function ($fragment) use (&$check, &$seen, &$flagged, $inlineOwner): void {
                if ($fragment->node instanceof \Dom\Element && 'div' === $fragment->node->localName) {
                    $seen[] = $fragment->node;
                    if ($inlineOwner === $fragment->node) {
                        self::assertArrayHasKey('-renderer-preserved-breaks', $fragment->style);
                        ++$flagged;
                    } else {
                        self::assertArrayNotHasKey('-renderer-preserved-breaks', $fragment->style);
                    }
                }
                foreach ($fragment->children as $child) {
                    $check($child);
                }
            };
            $check($result->getLayout());
            $this->assertCount($depth, $seen);
            $this->assertSame(1, $flagged);
            $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame(16.0, $operations[0]['x']);
            $this->assertSame(['one two', 'three', 'four'], array_values(array_filter(\array_map(trim(...), array_column($operations, 'text')))));
        }
    }

    public static function provideIntrinsic(): iterable
    {
        foreach (['2ch' => [40.0, 120.0], '6ch' => [72.0, 152.0], '-2ch' => [40.0, 88.0], '2ch hanging' => [40.0, 104.0], '-2ch hanging' => [40.0, 104.0], '40%' => [40.0, 104.0], 'calc(40% + 2ch)' => [40.0, 120.0]] as $indent => [$min, $max]) {
            yield $indent.' min' => [$indent, 'min-content', $min];
            yield $indent.' max' => [$indent, 'max-content', $max];
            yield $indent.' flex' => [$indent, 'auto', $max, 'inline-flex'];
        }
        yield 'each-line min' => ['2ch each-line', 'min-content', 56.0, 'inline-block', "one two\nthree four", 'pre-line'];
        yield 'each-line max' => ['2ch each-line', 'max-content', 96.0, 'inline-block', "one two\nthree four", 'pre-line'];
    }
}
