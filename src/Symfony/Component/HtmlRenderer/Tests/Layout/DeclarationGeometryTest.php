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
use Symfony\Component\HtmlRenderer\Css\Length;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\GridGeometry;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class DeclarationGeometryTest extends TestCase
{
    public function testHalfRemInsetsRetainPhysicalCoreGeometryBeforeDeviceConstraints()
    {
        foreach ([16 => 8.0, 15 => 7.5] as $size => $offset) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html{font-size:'.$size.'px}</style><div id="subject" style="position:absolute;top:.5rem;left:.5rem">X</div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $bounds = $result->getBounds($document->getElementById('subject'))[0];
            $this->assertSame($offset, $bounds->x);
            $this->assertSame($offset, $bounds->y);
        }
    }

    #[DataProvider('providePadding')]
    public function testPaddingUsedGeometry(string $css, array $expected)
    {
        $html = '<!doctype html><style>html,body{margin:0}#p{width:100px;font:16px/16px monospace}#c{width:0;height:0;margin-right:auto}</style><div id="p" style="'.$css.'"><div id="c"></div></div>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 400, null, null, null, null, [], null, [], null, null, null, true));
        $parent = $result->getBounds($document->getElementById('p'))[0];
        $child = $result->getBounds($document->getElementById('c'))[0];
        [$top, $right, $bottom, $left] = $expected;
        $this->assertSame($left, $child->x);
        $this->assertSame($top, $child->y);
        $this->assertSame(100.0 + $left + $right, $parent->width);
        $this->assertSame($top + $bottom, $parent->height);
    }

    public static function providePadding(): iterable
    {
        yield 'testPadding one' => ['padding:1', [1.0, 1.0, 1.0, 1.0]];
        yield 'testPadding two' => ['padding:1 2', [1.0, 2.0, 1.0, 2.0]];
        yield 'testPadding three' => ['padding:1 2 3', [1.0, 2.0, 3.0, 2.0]];
        yield 'testPadding four' => ['padding:1 2 3 4', [1.0, 2.0, 3.0, 4.0]];
        yield 'testPadding CSS px' => ['padding:16px 16px', [16.0, 16.0, 16.0, 16.0]];
        yield 'testPadding negative invalid' => ['padding:-1', [0.0, 0.0, 0.0, 0.0]];
        yield 'testPadding half rem' => ['padding:.5rem 1rem', [8.0, 16.0, 8.0, 16.0]];
        yield 'testPadding fractional rem' => ['padding:.75rem', [12.0, 12.0, 12.0, 12.0]];
        yield 'testPadding mixed rem' => ['padding:2rem 0 1.5rem', [32.0, 0.0, 24.0, 0.0]];
        yield 'testPadding five invalid' => ['padding:1 2 3 4 5', [0.0, 0.0, 0.0, 0.0]];
        yield 'testPaddingSides physical' => ['padding-top:1;padding-right:2;padding-bottom:3;padding-left:4', [1.0, 2.0, 3.0, 4.0]];
        yield 'testPaddingSides inline one' => ['padding-inline:2', [0.0, 2.0, 0.0, 2.0]];
        yield 'testPaddingSides inline two' => ['padding-inline:2 3', [0.0, 3.0, 0.0, 2.0]];
        yield 'testPaddingSides block' => ['padding-block:1', [1.0, 0.0, 1.0, 0.0]];
        yield 'testPaddingSides order' => ['padding:5 0;padding-inline:1', [5.0, 1.0, 5.0, 1.0]];
        yield 'testPaddingSides invalid auto' => ['padding-top:auto', [0.0, 0.0, 0.0, 0.0]];
        yield 'testMathInProperties padding' => ['padding:calc(16px * 2) max(1ch, 3)', [32.0, 8.0, 32.0, 8.0]];
        yield 'testPadding formerly nonlinear rejection' => ['padding:calc(100% - min(10%, 2ch))', [384.0, 384.0, 384.0, 384.0]];
        yield 'testPercentagePaddingAndMargins percentage sides' => ['padding:1 10%', [1.0, 40.0, 1.0, 40.0]];
        yield 'testPercentagePaddingAndMargins mixed math' => ['padding:max(1ch, 10%) clamp(2ch, 20%, 6ch) calc(min(30%, 3ch)) min(max(5%, 2ch), 50%)', [40.0, 48.0, 24.0, 20.0]];
        yield 'testPercentagePaddingAndMargins later length' => ['padding:10%;padding-left:2', [40.0, 40.0, 40.0, 2.0]];
        yield 'testRightToLeft start' => ['direction:rtl;padding-inline-start:2', [0.0, 2.0, 0.0, 0.0]];
        yield 'testRightToLeft ltr' => ['padding-inline-start:2', [0.0, 0.0, 0.0, 2.0]];
    }

    #[DataProvider('provideMargins')]
    public function testMarginsMoveTheBoxWithoutChangingItsContentSize(string $css, float $x, float $y)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0}#host{width:100px;padding:1px}#p{width:20px;height:10px}</style><div id="host"><div id="p" style="'.$css.'"></div></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 400, null, null, null, null, [], '', [], null, null, null, true));
        $bounds = $result->getBounds($document->getElementById('p'))[0];
        $this->assertSame($x, $bounds->x);
        $this->assertSame($y, $bounds->y);
        $this->assertSame(20.0, $bounds->width);
        $this->assertSame(10.0, $bounds->height);
    }

    public static function provideMargins(): iterable
    {
        yield 'testMargin shorthand' => ['margin:1 2ch', 17.0, 2.0];
        yield 'testMargin left' => ['margin-left:3', 4.0, 1.0];
        yield 'testMargin auto' => ['margin:auto', 41.0, 1.0];
        yield 'testMargin negative' => ['margin:-2', -1.0, -1.0];
        yield 'testMargin block px' => ['margin-block:16px', 1.0, 17.0];
        yield 'testAutoMargins shorthand' => ['margin:1 auto', 41.0, 2.0];
        yield 'testAutoMargins left' => ['margin-left:AUTO', 81.0, 1.0];
        yield 'testAutoMargins inline' => ['margin-inline:auto', 41.0, 1.0];
        yield 'testAutoMargins vertical' => ['margin:auto 0', 1.0, 1.0];
        yield 'testAutoMargins later left' => ['margin:0 auto;margin-left:2', 3.0, 1.0];
        yield 'testNegativeMarginsPullTheBox' => ['margin:-2 1 -1 -3', -2.0, -1.0];
        yield 'testNegativeMarginsPullTheBox replacement' => ['margin-top:-2;margin:1', 2.0, 2.0];
        yield 'testRightToLeft margin' => ['direction:rtl;margin-inline:1 3', 4.0, 1.0];
    }

    public function testOriginalMixedPercentagePaddingUsesPhysicalDistances()
    {
        foreach ([[80, [8.0, 16.0, 24.0, 16.0]], [480, [48.0, 48.0, 24.0, 24.0]]] as [$width, $padding]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:'.$width.'px"><div id="p" style="width:0;padding:max(1ch, 10%) clamp(2ch, 20%, 6ch) calc(min(30%, 3ch)) min(max(5%, 2ch), 50%)"><div id="c" style="width:0;height:0"></div></div></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(640, 200, null, null, null, null, [], ''));
            $parent = $result->getBounds($document->getElementById('p'))[0];
            $child = $result->getBounds($document->getElementById('c'))[0];
            $this->assertSame([$padding[3], $padding[0], $padding[1] + $padding[3], $padding[0] + $padding[2]], [$child->x, $child->y, $parent->width, $parent->height]);
        }
    }

    public function testOriginalPercentageMarginsRetainPhysicalContainingWidthResolution()
    {
        foreach ([['calc(10% + 1ch)', 40.0], ['10%', 32.0]] as [$left, $x]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:320px"><div id="p" style="width:80px;height:16px;margin:5% auto;margin-left:'.$left.'">X</div><div id="after">Y</div></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(640, 200, null, null, null, null, [], ''));
            $bounds = $result->getBounds($document->getElementById('p'))[0];
            $this->assertSame([$x, 16.0], [$bounds->x, $bounds->y]);
            $this->assertSame(48.0, $result->getBounds($document->getElementById('after'))[0]->y);
        }
    }

    public function testOriginalPercentagePaddingThresholdAtBothRecordedWidths()
    {
        foreach ([[160, 8.0], [480, 120.0]] as [$width, $padding]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:'.$width.'px"><div id="p" style="width:0;padding-left:max(1ch, 50% - 15ch)"><div id="c" style="width:0;height:0"></div></div></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(640, 100, null, null, null, null, [], ''));
            $this->assertSame($padding, $result->getBounds($document->getElementById('p'))[0]->width);
            $this->assertSame($padding, $result->getBounds($document->getElementById('c'))[0]->x);
        }
    }

    public function testOriginalPercentageHeightsUseTheDefiniteContainingHeight()
    {
        foreach ([['height:50%', 80.0], ['min-height:25%;max-height:8', 40.0], ['height:150%', 240.0], ['height:50%;max-height:none', 80.0]] as [$css, $height]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="height:160px"><div id="p" style="'.$css.'"></div></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 400, null, null, null, null, [], '', [], null, null, null, true));
            $this->assertSame($height, $result->getBounds($document->getElementById('p'))[0]->height);
        }
    }

    #[DataProvider('provideSizes')]
    public function testUsedSizesKeepCssConstraintsAndBoxSizing(string $css, float $width, float $height)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="p" style="'.$css.'"></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 160, null, null, null, null, [], '', [], null, null, null, true));
        $bounds = $result->getBounds($document->getElementById('p'))[0];
        $this->assertSame($width, $bounds->width);
        $this->assertSame($height, $bounds->height);
    }

    public static function provideSizes(): iterable
    {
        yield 'testBoxSizing content default' => ['width:20;min-width:10;height:5;padding:1 2;border:1px solid', 26.0, 9.0];
        yield 'testBoxSizing border box' => ['box-sizing:border-box;width:20;min-width:10;height:5;padding:1 2;border:1px solid', 20.0, 5.0];
        yield 'testBoxSizing content box' => ['box-sizing:content-box;width:20;min-width:10;height:5;padding:1 2;border:1px solid', 26.0, 9.0];
        yield 'testBoxSizing zero content floor' => ['height:2;border:1px solid;padding:1', 320.0, 6.0];
        yield 'testBoxSizing percentage' => ['box-sizing:content-box;width:50%;border:1px solid', 162.0, 2.0];
        yield 'testOrderAndMinWidth minimum ch' => ['width:0;min-width:12ch', 96.0, 0.0];
        yield 'testOrderAndMinWidth auto minimum' => ['width:0;min-width:auto', 0.0, 0.0];
        yield 'testHeights fixed' => ['height:2', 320.0, 2.0];
        yield 'testHeights min max' => ['min-height:1;max-height:32px', 320.0, 1.0];
        yield 'testHeights none' => ['height:3;max-height:none', 320.0, 3.0];
        yield 'testHeights bounds' => ['height:2;min-height:1;max-height:3', 320.0, 2.0];
        yield 'testHeights width within bounds' => ['width:24;max-width:30;min-width:10', 24.0, 0.0];
        yield 'testHeights maximum' => ['width:24;max-width:20', 20.0, 0.0];
        yield 'testWidth max ch' => ['width:80ch;max-width:40ch', 320.0, 0.0];
        yield 'testWidth px' => ['width:80px', 80.0, 0.0];
        yield 'testWidth zero' => ['max-width:0', 0.0, 0.0];
        yield 'testWidth invalid none preserves max' => ['max-width:20;width:none', 20.0, 0.0];
        yield 'testWidth percentage' => ['max-width:50%', 160.0, 0.0];
        yield 'testAMaxWidthOfAllTheContainerBoundsNothing fixed' => ['width:1.5rem;max-width:100%', 24.0, 0.0];
        yield 'testAMaxWidthOfAllTheContainerBoundsNothing all' => ['max-width:100%', 320.0, 0.0];
        yield 'testAMaxWidthOfAllTheContainerBoundsNothing half' => ['max-width:50%', 160.0, 0.0];
        yield 'testPercentageWidths minimum' => ['width:0;min-width:100%', 320.0, 0.0];
        yield 'testPercentageWidths fixed minimum' => ['width:0;min-width:4ch', 32.0, 0.0];
        yield 'testPercentageWidths width' => ['width:30%', 96.0, 0.0];
        // 158.72px, truncated by Chrome to its layout units of 1/64 pixel
        yield 'testPercentageWidths fractional maximum' => ['max-width:49.6%', 158.71875, 0.0];
        yield 'testPercentageWidths over100' => ['width:150%', 480.0, 0.0];
        yield 'testPercentageWidths max none' => ['width:30%;max-width:none', 96.0, 0.0];
        yield 'testPercentageWidths bounded math' => ['max-width:min(60ch, 100% - 4ch)', 288.0, 0.0];
        yield 'testPercentageWidths min math' => ['max-width:calc(min(20ch, 100%))', 160.0, 0.0];
    }

    #[DataProvider('provideAlignment')]
    public function testAlignmentUsesTheActualFormattingContext(string $css, float $x, float $y)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:100px;height:80px;'.$css.'"><div id="p" style="width:20px;height:10px"></div></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
        $bounds = $result->getBounds($document->getElementById('p'))[0];
        $this->assertSame($x, $bounds->x);
        $this->assertSame($y, $bounds->y);
    }

    public static function provideAlignment(): iterable
    {
        yield 'testAlignmentFollowsTheDirection row' => ['display:flex;justify-content:center;align-items:flex-end', 40.0, 70.0];
        yield 'testAlignmentFollowsTheDirection column flex' => ['display:flex;flex-direction:column;justify-content:end;align-items:center', 40.0, 70.0];
        yield 'testAlignmentFollowsTheDirection original ordinary block' => ['justify-content:end;align-items:center', 0.0, 0.0];
        yield 'testAlignmentFollowsTheDirection block start' => ['align-items:start', 0.0, 0.0];
        yield 'testAlignmentFollowsTheDirection block main start' => ['justify-content:flex-start', 0.0, 0.0];
        yield 'testAlignmentFollowsTheDirection block stretch' => ['align-items:stretch', 0.0, 0.0];
    }

    #[DataProvider('provideGaps')]
    public function testGapUsesTheActualFlowAxisAndDoesNotAffectOrdinaryBlockFlow(string $css, float $x, float $y)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:100px;'.$css.'"><div style="width:8px;height:16px"></div><div id="p" style="width:8px;height:16px"></div></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], '', [], null, null, null, true));
        $bounds = $result->getBounds($document->getElementById('p'))[0];
        $this->assertSame($x, $bounds->x);
        $this->assertSame($y, $bounds->y);
    }

    public static function provideGaps(): iterable
    {
        yield 'testGapFollowsTheDirection block numeric' => ['gap:2', 0.0, 16.0];
        yield 'testGapFollowsTheDirection block px' => ['gap:16px', 0.0, 16.0];
        yield 'testGapFollowsTheDirection row px' => ['display:flex;gap:16px', 24.0, 0.0];
        yield 'testGapFollowsTheDirection block fractional rem' => ['gap:.25rem', 0.0, 16.0];
        yield 'testGapFollowsTheDirection row fractional rem' => ['display:flex;gap:.25rem', 12.0, 0.0];
        yield 'testGapFollowsTheDirection row pair' => ['display:flex;gap:1 3', 11.0, 0.0];
        yield 'testGapFollowsTheDirection block pair' => ['gap:1 3', 0.0, 16.0];
        yield 'testGapFollowsTheDirection later column' => ['display:flex;gap:1;column-gap:4', 12.0, 0.0];
        yield 'testGapFollowsTheDirection block longhands' => ['row-gap:5;column-gap:4', 0.0, 16.0];
        yield 'testGapFollowsTheDirection normal' => ['display:flex;gap:normal', 8.0, 0.0];
        yield 'testGapFollowsTheDirection invalid' => ['display:flex;gap:wide', 8.0, 0.0];
    }

    public function testRightToLeftFlexDirectionChangesActualSourceBoxPositions()
    {
        foreach (['row' => [80.0, 70.0], 'row-reverse' => [0.0, 20.0]] as $direction => $expected) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:flex;direction:rtl;width:100px;flex-direction:'.$direction.'"><i id="a" style="width:20px;height:10px"></i><i id="b" style="width:10px;height:10px"></i></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $this->assertSame($expected, [$result->getBounds($document->getElementById('a'))[0]->x, $result->getBounds($document->getElementById('b'))[0]->x]);
        }
    }

    public function testAlignSelfAutoUsesItsParentsAlignment()
    {
        foreach (['', 'align-self:auto'] as $css) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:flex;width:100px;height:80px;align-items:flex-end"><div id="p" style="width:20px;height:10px;'.$css.'"></div></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $this->assertSame(70.0, $result->getBounds($document->getElementById('p'))[0]->y);
        }
    }

    public function testOriginalLogicalTextAlignmentUsesTheMeasuredLineWidth()
    {
        foreach ([['text-align:justify', 0.0], ['text-align:center', 46.0], ['text-align:end', 92.0], ['text-align:middle', 0.0], ['direction:rtl', 92.0], ['direction:rtl;text-align:end', 0.0]] as [$css, $x]) {
            $result = (new HtmlRenderer())->render('<div style="width:100px;'.$css.'">X</div>', new RenderingContext(200, 100, null, null, null, null, [], ''));
            $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame($x, $text[0]['x'], $css);
            $this->assertSame('X', $text[0]['text']);
        }
    }

    public function testOriginalWrapValuesChangeTheActualRowAndColumnLine()
    {
        foreach ([['row', 'wrap', 0.0, 20.0], ['row', 'nowrap', 80.0, 0.0], ['column', 'wrap', 20.0, 0.0], ['column', 'nowrap', 0.0, 10.0]] as [$direction, $wrap, $x, $y]) {
            $document = \Dom\HTMLDocument::createFromString(
                '<!doctype html><div style="display:flex;flex-direction:'
                .$direction
                .';flex-wrap:'
                .$wrap
                .';width:'
                .('row' === $direction ? '120' : '40')
                .'px;height:'
                .('row' === $direction ? '40' : '15')
                .'px"><i style="flex-shrink:0;width:'
                .('row' === $direction ? '80' : '20')
                .'px;height:10px"></i><i id="b" style="flex-shrink:0;width:'
                .('row' === $direction ? '80' : '20')
                .'px;height:10px"></i></div>',
            );
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $bounds = $result->getBounds($document->getElementById('b'))[0];
            $this->assertSame([$x, $y], [$bounds->x, $bounds->y], $direction.' '.$wrap);
        }
    }

    public function testOriginalIntegerOrderChangesUsedPlacementWithoutChangingSourceOrder()
    {
        foreach (['-2' => [10.0, 0.0], '1.5' => [0.0, 10.0]] as $order => $positions) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:flex"><i id="a" style="width:10px;height:10px"></i><i id="b" style="width:10px;height:10px;order:'.$order.'"></i></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $this->assertSame($positions, [$result->getBounds($document->getElementById('a'))[0]->x, $result->getBounds($document->getElementById('b'))[0]->x]);
            $this->assertSame(['a', 'b'], \array_map(static fn (\Dom\Element $element): string => $element->id, iterator_to_array($document->querySelectorAll('i'))));
        }
    }

    public function testOriginalDisplayAndVisibilityHaveDistinctFlowAndPaintEffects()
    {
        foreach ([['display:none', 0.0, false], ['display:block', 10.0, true], ['visibility:hidden', 10.0, false], ['visibility:collapse', 10.0, false], ['visibility:visible', 10.0, true]] as [$css, $y, $painted]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="height:10px;'.$css.'">X</div><div id="after">Y</div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $this->assertSame($y, $result->getBounds($document->getElementById('after'))[0]->y, $css);
            $text = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text');
            $this->assertSame($painted, \in_array('X', $text, true), $css);
            $this->assertContains('Y', $text);
        }
    }

    public function testNarrowRtlBlocksUseTheContainingBlocksDirection()
    {
        foreach (['ltr' => 0.0, 'rtl' => 90.0] as $direction => $x) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="width:100px;direction:'.$direction.'"><div id="p" style="direction:rtl;max-width:10px">X</div></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $bounds = $result->getBounds($document->getElementById('p'))[0];
            $this->assertSame($x, $bounds->x, $direction);
            $this->assertSame(10.0, $bounds->width);
        }
    }

    public function testGridTemplateAreaShorthandPlacesTheOriginalNamedAreas()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;width:320px;grid-template:&quot;head head&quot; 1 [main-start] &quot;nav main&quot; auto / 12ch 1fr"><div id="head" style="grid-area:head"></div><div id="nav" style="grid-area:nav;height:10px"></div><div id="main" style="grid-area:main"></div></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], '', [], null, null, null, true));
        $head = $result->getBounds($document->getElementById('head'))[0];
        $nav = $result->getBounds($document->getElementById('nav'))[0];
        $main = $result->getBounds($document->getElementById('main'))[0];
        $this->assertSame([0.0, 0.0, 320.0, 1.0], [$head->x, $head->y, $head->width, $head->height]);
        $this->assertSame([0.0, 1.0, 96.0, 10.0], [$nav->x, $nav->y, $nav->width, $nav->height]);
        $this->assertSame([96.0, 1.0, 224.0, 10.0], [$main->x, $main->y, $main->width, $main->height]);
    }

    #[DataProvider('provideOriginalGridAutoFlowShorthands')]
    public function testOriginalGridAutoFlowShorthandsPlaceActualItems(string $grid, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;width:320px;height:20px;grid:'.$grid.'"><i id="a"></i><i id="b"></i><i id="c"></i><i id="d"></i></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], '', [], null, null, null, true));
        foreach ($expected as $id => $rectangle) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame($rectangle, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public static function provideOriginalGridAutoFlowShorthands(): iterable
    {
        yield 'row auto flow' => ['auto-flow dense 2 / 10ch 10ch', ['a' => [0.0, 0.0, 80.0, 2.0], 'b' => [80.0, 0.0, 80.0, 2.0], 'c' => [0.0, 2.0, 80.0, 2.0], 'd' => [80.0, 2.0, 80.0, 2.0]]];
        yield 'row standard CSS counterpart' => ['auto-flow dense 2px / 80px 80px', ['a' => [0.0, 0.0, 80.0, 2.0], 'b' => [80.0, 0.0, 80.0, 2.0], 'c' => [0.0, 2.0, 80.0, 2.0], 'd' => [80.0, 2.0, 80.0, 2.0]]];
        yield 'column auto flow' => ['1 auto / auto-flow dense 10ch', ['a' => [0.0, 0.0, 80.0, 1.0], 'b' => [0.0, 1.0, 80.0, 19.0], 'c' => [80.0, 0.0, 80.0, 1.0], 'd' => [80.0, 1.0, 80.0, 19.0]]];
        yield 'column standard CSS counterpart' => ['1px auto / auto-flow dense 80px', ['a' => [0.0, 0.0, 80.0, 1.0], 'b' => [0.0, 1.0, 80.0, 19.0], 'c' => [80.0, 0.0, 80.0, 1.0], 'd' => [80.0, 1.0, 80.0, 19.0]]];
    }

    public function testOriginalQuotedGridRowsAndNamesComeFromTheComputedShorthand()
    {
        $style = self::gridGridStyle('grid-template:"head head" 1 [main-start] "nav main" auto / 12ch 1fr');
        $this->assertSame(['head' => [0, 0, 0, 1], 'nav' => [1, 0, 1, 0], 'main' => [1, 1, 1, 1]], GridGeometry::areas($style['grid-template-areas'] ?? 'none'));
        $length = static fn (string $value): ?float => match ($value) {
            '1' => 1.0,
            '12ch' => 96.0,
            default => null,
        };
        $rows = GridGeometry::tracks($style['grid-template-rows'], 40, 0, $length, null, 0, $lines);
        $this->assertSame(['fixed', 'auto'], array_column($rows, 'kind'));
        $this->assertSame(1.0, $rows[0]['size']);
        $this->assertSame(['main-start' => [2]], $lines);
        $this->assertCount(2, GridGeometry::tracks($style['grid-template-columns'], 320, 0, $length));
    }

    public function testOriginalGridAreasRemainNamedWhenLaterColumnsWin()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;width:320px;height:10px;grid-template:&quot;a b&quot;;grid-template-columns:5ch 5ch 5ch"><i id="b" style="grid-area:b"></i><i id="a" style="grid-area:a"></i></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], ''));
        foreach (['a' => 0.0, 'b' => 40.0] as $id => $x) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame([$x, 0.0, 40.0, 10.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testOriginalGridTemplateNoneKeepsImplicitColumnSizing()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;width:320px;grid-auto-columns:20px;grid-auto-rows:10px;grid-template:none"><i id="a"></i><i id="b"></i></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], ''));
        foreach (['a' => 0.0, 'b' => 10.0] as $id => $y) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame([0.0, $y, 20.0, 10.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testOriginalGridTrackAndFlowFactsUseComputedSourcesAndSharedGeometry()
    {
        $length = static fn (string $value): ?float => match ($value) {
            '3' => 3.0,
            '4ch' => 32.0,
            '2ch' => 16.0,
            '5ch' => 40.0,
            default => null,
        };
        $style = self::gridGridStyle('grid-template:3 auto / repeat(3, 1fr)');
        $rows = GridGeometry::tracks($style['grid-template-rows'], 40, 0, $length);
        $this->assertSame(['fixed', 'auto'], array_column($rows, 'kind'));
        $this->assertSame(3.0, $rows[0]['size']);
        $this->assertCount(3, GridGeometry::tracks($style['grid-template-columns'], 40, 0, $length));
        $style = self::gridGridStyle('grid-template:"a b";grid-template-columns:5ch 5ch 5ch');
        $this->assertCount(3, GridGeometry::tracks($style['grid-template-columns'], 120, 0, $length));
        $style = self::gridGridStyle('grid-auto-flow:column;grid-auto-columns:minmax(4ch, 1fr) 2ch');
        $this->assertSame('column', $style['grid-auto-flow']);
        $columns = GridGeometry::tracks($style['grid-auto-columns'], 80, 0, $length);
        $this->assertSame('fr', $columns[0]['kind']);
        $this->assertSame(32.0, $columns[0]['minimum']);
        $this->assertSame(1.0, $columns[0]['size']);
        $this->assertSame(16.0, $columns[1]['size']);
        $this->assertSame('row dense', self::gridGridStyle('grid-auto-flow:row dense')['grid-auto-flow']);
    }

    public function testGridTrackMathKeepsFractionalUsedValues()
    {
        $room = 10.0;
        $length = static function (string $value) use (&$room): ?float {
            return Length::evaluate($value, static fn (string $token): ?float => preg_match('/^([+-]?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+))(ch|%)?$/D', $token, $match) ? (float) $match[1] * ('%' === ($match[2] ?? '') ? $room / 100 : 1) : null);
        };
        $tracks = GridGeometry::tracks('repeat(auto-fill, minmax(min(12ch, 100%), 1fr))', 10.0, 1.0, $length);
        $this->assertSame([10.0], GridGeometry::resolve($tracks, 10.0, 1.0, [], []));
        $room = 40.0;
        $tracks = GridGeometry::tracks('repeat(auto-fill, minmax(min(12ch, 100%), 1fr))', 40.0, 1.0, $length);
        $widths = GridGeometry::resolve($tracks, 40.0, 1.0, [], []);
        $this->assertCount(3, $widths);
        foreach ($widths as $width) {
            $this->assertSame(38.0 / 3.0, $width);
        }
        $tracks = GridGeometry::tracks('calc(50% - 1ch) min(10ch, 30%) 1fr', 40.0, 0.0, $length);
        $this->assertSame([19.0, 10.0, 11.0], GridGeometry::resolve($tracks, 40.0, 0.0, [], []));
        $tracks = GridGeometry::tracks('minmax(20%, 5ch) 1fr', 40.0, 0.0, $length);
        $this->assertSame([8.0, 32.0], GridGeometry::resolve($tracks, 40.0, 0.0, [], []));
    }

    public function testGridAreasRetainTheOriginalSourceCoordinates()
    {
        $this->assertSame(['head' => [0, 0, 0, 1], 'nav' => [1, 0, 1, 0], 'main' => [1, 1, 1, 1]], GridGeometry::areas('"head head" "nav main"'));
        $this->assertSame(['a' => [0, 0, 0, 0], 'b' => [0, 1, 0, 1], 'c' => [1, 0, 1, 1]], GridGeometry::areas('"a b" "c c"'));
    }

    public function testVerticalGridUsesLogicalTrackAxesWithoutChangingSourceOrder()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;writing-mode:vertical-rl;width:100px;height:50px;grid-template-columns:3 4;grid-template-rows:5ch 1fr;gap:1 2"><i id="a"></i><i id="b"></i><i id="c"></i><i id="d"></i></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], '', [], null, null, null, true));
        foreach (['a' => [60.0, 0.0, 40.0, 3.0], 'b' => [60.0, 5.0, 40.0, 4.0], 'c' => [0.0, 0.0, 59.0, 3.0], 'd' => [0.0, 5.0, 59.0, 4.0]] as $id => $expected) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
        $this->assertSame(['a', 'b', 'c', 'd'], \array_map(static fn (\Dom\Element $element): string => $element->id, iterator_to_array($document->querySelectorAll('i'))));
    }

    public function testTheLengthsOfGridRowsAreAlongTheHeight()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;grid-template-rows:2lh 32px 4ch calc(1lh + 16px) 1fr;grid-template-columns:4ch;height:160px;font:16px/16px monospace"><i id="a"></i><i id="b"></i><i id="c"></i><i id="d"></i><i id="e"></i></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], ''));
        foreach (['a' => 0.0, 'b' => 32.0, 'c' => 64.0, 'd' => 96.0, 'e' => 128.0] as $id => $y) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame(32.0, $bounds->width);
            $this->assertSame(32.0, $bounds->height);
            $this->assertSame($y, $bounds->y);
        }
    }

    public function testOriginalVerticalPlacementCoordinatesBecomePhysicalBounds()
    {
        foreach ([['grid-row:2;grid-column:1 / span 3', [60.0, 0.0, 20.0, 60.0]], ['grid-area:1 / 2 / 3', [60.0, 20.0, 40.0, 20.0]]] as [$placement, $expected]) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;writing-mode:vertical-rl;width:100px;height:60px;grid-template-rows:20px 20px 20px;grid-template-columns:20px 20px 20px"><i id="p" style="'.$placement.'"></i></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
            $bounds = $result->getBounds($document->getElementById('p'))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testOriginalAutoRowsRetainTheirLineHeightUnit()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;grid-template-columns:4ch;grid-auto-rows:1lh;font:16px/16px monospace"><i id="a"></i><i id="b"></i></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
        foreach (['a' => 0.0, 'b' => 16.0] as $id => $y) {
            $bounds = $result->getBounds($document->getElementById($id))[0];
            $this->assertSame([0.0, $y, 32.0, 16.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testOriginalVerticalAutoRepeatUsesTheDefiniteBlockWidth()
    {
        $children = '';
        foreach (range(0, 5) as $index) {
            $children .= '<i id="c'.$index.'" style="height:1px"></i>';
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;writing-mode:vertical-lr;direction:rtl;grid-auto-flow:column dense;width:20px;height:2px;grid-template-rows:repeat(auto-fill, 4px)">'.$children.'</div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100, null, null, null, null, [], ''));
        foreach (range(0, 5) as $index) {
            $bounds = $result->getBounds($document->getElementById('c'.$index))[0];
            $this->assertSame([4.0 * ($index % 5), $index < 5 ? 1.0 : 0.0, 4.0, 1.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    private static function gridGridStyle(string $css): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="subject" style="display:grid;'.htmlspecialchars($css, \ENT_QUOTES | \ENT_SUBSTITUTE).'"></div>');

        return (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], '', [], null, null, null, true))->getComputedStyle($document->getElementById('subject'));
    }
}
