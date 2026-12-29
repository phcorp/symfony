<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TabSizeTest extends TestCase
{
    #[DataProvider('provideStops')]
    public function testPreservedTabsUseStopsFromTheCurrentLineOrigin(string $before, string $size, float $expected)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:pre;tab-size:'.$size.'}</style><p>'.$before.'&#9;<span id="b">B</span></p>', new RenderingContext(400, 200));
        $this->assertEqualsWithDelta($expected, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x, 4 * \PHP_FLOAT_EPSILON * max(1, $expected));
        $this->assertSame($before."\tB", $result->getDocument()->querySelector('p')->textContent);
    }

    public static function provideStops(): iterable
    {
        yield 'four spaces after A' => ['A', '4', 32.0];
        yield 'same stop after AA' => ['AA', '4', 32.0];
        yield 'next stop at exact interval' => ['AAAA', '4', 64.0];
        yield 'fractional number stays fractional' => ['A', '2.5', 20.0];
        yield 'length stop' => ['A', '24px', 24.0];
        yield 'zero stop consumes no width' => ['A', '0', 8.0];
        yield 'default is eight spaces' => ['A', '', 64.0];
        yield 'near stop skips one' => ['AAAA', '4.2', 67.2];
        yield 'tiny stop skips only one' => ['A', '.1', 9.6];
        yield 'wide source grapheme' => ['界', '4', 32.0];
        yield 'combining source grapheme' => ["e\u{0301}", '4', 32.0];
        yield 'graphical stop is not terminal capped' => ['A', '1000', 8000.0];
        yield 'subnormal positive length stays finite' => ['A', '1e-323px', 8.0];
    }

    public function testInheritedStopsContinueAcrossInlineElements()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:pre;tab-size:4}</style><p><span>A</span><span>&#9;</span><span id="b">B</span></p>', new RenderingContext(400, 200));
        $this->assertSame('4', $result->getComputedStyle($result->getDocument()->getElementById('b'))['tab-size']);
        $this->assertSame(32.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x);
    }

    public function testCollapsedWhiteSpaceDoesNotApplyTabStops()
    {
        foreach (['normal', 'nowrap', 'pre-line'] as $whiteSpace) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:'.$whiteSpace.';tab-size:6}</style><p>A&#9;<span id="b">B</span></p>', new RenderingContext(400, 200));
            $this->assertSame(16.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x, $whiteSpace);
        }
    }

    public function testInvalidDirectValuesPreserveTheEarlierDeclaration()
    {
        foreach (['-2', 'wide', '25%'] as $invalid) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;white-space:pre;tab-size:4;tab-size:'.$invalid.'}</style><p id="p">A&#9;B</p>', new RenderingContext(400, 200));
            $this->assertSame('4', $result->getComputedStyle($result->getDocument()->getElementById('p'))['tab-size'], $invalid);
        }
    }

    public function testSoftWrappingAndPreservedOverflowUseTheCurrentLineOrigin()
    {
        foreach (['pre-wrap' => [0.0, 16.0], 'pre' => [32.0, 0.0]] as $mode => $expected) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:'.$mode.';tab-size:4;width:3ch}</style><p>A&#9;<span id="b">B</span></p>', new RenderingContext(400, 200));
            $b = $result->getBounds($result->getDocument()->getElementById('b'))[0];
            $this->assertSame($expected, [$b->x, $b->y], $mode);
        }
    }

    public function testForcedLineBreakResetsTabOriginAcrossInlineBoxes()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:pre;tab-size:4}</style><p><span>A</span><span>
&#9;<span id="b">B</span></span></p>', new RenderingContext(400, 200));
        $b = $result->getBounds($result->getDocument()->getElementById('b'))[0];
        $this->assertSame([32.0, 16.0], [$b->x, $b->y]);
    }

    public function testTabSelectionRetainsOneSourceGraphemeAndPaintsOneCaret()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}textarea{font:16px/16px monospace;white-space:pre;tab-size:4;padding:0;border:0;width:20ch;height:2lh}</style><textarea id="t">A&#9;B</textarea>', new RenderingContext(400, 200));
        $input = $session->getDocument()->getElementById('t');
        $session->focus($input);
        $session->setTextSelection($input, 1, 2);
        $result = $session->render();
        $this->assertSame("A\tB", $session->getValue($input));
        $this->assertSame([1, 2], $session->getTextSelection($input));
        $this->assertSame(1, $result->getTextPosition($input, 10, 8));
        $this->assertSame(2, $result->getTextPosition($input, 30, 8));
        $operations = $result->getDisplayList()->getOperations();
        $selected = array_values(array_filter($operations, static fn (array $op): bool => 'rectangle' === $op['type'] && 8.0 === $op['x'] && 24.0 === $op['width']));
        $this->assertCount(1, $selected);
        $this->assertSame(32.0, array_values(array_filter($operations, static fn (array $op): bool => 'caret' === $op['type']))[0]['x']);
        $this->assertCount(1, array_filter($operations, static fn (array $op): bool => 'caret' === $op['type']));
    }

    public function testTabGapHasNoDecorationInk()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:pre;tab-size:4;text-decoration:underline red;text-shadow:0px 0px red}</style><p>A&#9;B</p>', new RenderingContext(400, 200));
        $texts = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['A', ' ', 'B'], array_column($texts, 'text'));
        $this->assertSame('none', $texts[1]['text-decoration-line']);
        $pending = [$result->getLayout()];
        $gapShadows = [];
        while ($pending) {
            $fragment = array_pop($pending);
            array_push($pending, ...$fragment->children);
            if (' ' === $fragment->text) {
                $gapShadows[] = $fragment->style['text-shadow'];
            }
        }
        $this->assertSame(['none'], $gapShadows);
        $this->assertSame([8.0, 24.0], [$texts[1]['x'], $texts[1]['width']]);
        $this->assertSame('underline', $texts[0]['text-decoration-line']);
        $this->assertSame('underline', $texts[2]['text-decoration-line']);
    }

    public function testTabSizeSupportUsesTheSameGrammarAsTheCascade()
    {
        $parser = new \Symfony\Component\HtmlRenderer\Css\CssParser();
        foreach (['4', '2.5', '24px', '0', 'calc(-2)'] as $value) {
            $this->assertTrue($parser->supports('(tab-size:'.$value.')'), $value);
        }
        foreach (['-2', 'wide', '25%'] as $value) {
            $this->assertFalse($parser->supports('(tab-size:'.$value.')'), $value);
        }
    }

    public function testCollapseLonghandsDoNotTurnCollapsedTabsIntoStops()
    {
        foreach (['preserve-spaces' => [16.0, 0.0], 'preserve-breaks' => [16.0, 16.0]] as $collapse => $expected) {
            foreach (['wrap', 'nowrap'] as $wrap) {
                $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space-collapse:'.$collapse.';text-wrap-mode:'.$wrap.';tab-size:4}</style><p>A&#9;<span id="b">B</span>&#10;<span id="c">C</span></p>', new RenderingContext(400, 200));
                $b = $result->getBounds($result->getDocument()->getElementById('b'))[0];
                $c = $result->getBounds($result->getDocument()->getElementById('c'))[0];
                $this->assertSame($expected[0], $b->x, $collapse.' '.$wrap);
                $this->assertSame($expected[1], $c->y, $collapse.' '.$wrap);
                $this->assertSame("A\tB\nC", $result->getDocument()->querySelector('p')->textContent);
            }
        }
    }

    public function testRepeatedCollapsibleTabsKeepHardBreaksInNowrapMode()
    {
        foreach (['wrap', 'nowrap'] as $wrap) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space-collapse:preserve-breaks;text-wrap-mode:'.$wrap.';tab-size:4}</style><p>A&#9; &#9;<span id="b">B</span>&#10; &#9;<span id="c">C</span></p>', new RenderingContext(400, 200));
            $b = $result->getBounds($result->getDocument()->getElementById('b'))[0];
            $c = $result->getBounds($result->getDocument()->getElementById('c'))[0];
            $this->assertSame([16.0, 0.0, 0.0, 16.0], [$b->x, $b->y, $c->x, $c->y], $wrap);
            $this->assertSame("A\t \tB\n \tC", $result->getDocument()->querySelector('p')->textContent);
        }
    }

    public function testTabOriginsIncludeFloatInsetsAndInlineChrome()
    {
        foreach (['<i style="float:left;width:2ch;height:2lh"></i>A&#9;<span id="b">B</span>', '<span style="padding-left:1ch">A&#9;<span id="b">B</span></span>'] as $body) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:pre;tab-size:4}</style><p>'.$body.'</p>', new RenderingContext(400, 200));
            $this->assertSame(32.0, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x);
        }
    }

    public function testRtlStopsUseTheLogicalLineStart()
    {
        foreach (['A&#9;<span id="b">B</span>' => 40.0, 'אב&#9;<span id="b">גד</span>' => 32.0, 'אבA&#9;<span id="b">Bגד</span>' => 24.0, '<span dir="ltr">AB</span>&#9;<span id="b" dir="ltr">CD</span>' => 32.0] as $body => $expected) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:pre;tab-size:4;direction:rtl;width:10ch}</style><p>'.$body.'</p>', new RenderingContext(400, 200));
            $this->assertSame($expected, $result->getBounds($result->getDocument()->getElementById('b'))[0]->x, $body);
        }
    }

    public function testRtlTabSelectionKeepsLogicalOffsets()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}textarea{font:16px/16px monospace;white-space:pre;tab-size:4;direction:rtl;padding:0;border:0;width:10ch;height:2lh}</style><textarea id="t">A&#9;B</textarea>', new RenderingContext(400, 200));
        $input = $session->getDocument()->getElementById('t');
        $session->focus($input);
        $session->setTextSelection($input, 1, 2);
        $result = $session->render();
        $this->assertSame([1, 2], $session->getTextSelection($input));
        $this->assertSame(2, $result->getTextPosition($input, 50, 8));
        $this->assertSame(1, $result->getTextPosition($input, 70, 8));
        $ops = $result->getDisplayList()->getOperations();
        $this->assertCount(1, array_filter($ops, static fn (array $op): bool => 'rectangle' === $op['type'] && 48.0 === $op['x'] && 24.0 === $op['width']));
        // The adjacent Latin run's start is one of Chrome's two bidi boundary affinities.
        $this->assertSame(40.0, array_values(array_filter($ops, static fn (array $op): bool => 'caret' === $op['type']))[0]['x']);
        $this->assertCount(1, array_filter($ops, static fn (array $op): bool => 'caret' === $op['type']));
    }

    public function testRtlHardAndSoftBreaksResetTheStopOrigin()
    {
        foreach ([['pre', '10ch', 'A&#9;B&#10;C&#9;<span id="b">D</span>', 40.0], ['pre-wrap', '3ch', 'A&#9;<span id="b">B</span>', 16.0]] as [$mode, $width, $body, $x]) {
            $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0}p{margin:0;font:16px/16px monospace;white-space:'.$mode.';width:'.$width.';tab-size:4;direction:rtl}</style><p>'.$body.'</p>', new RenderingContext(400, 200));
            $bounds = $result->getBounds($result->getDocument()->getElementById('b'))[0];
            $this->assertSame([$x, 16.0], [$bounds->x, $bounds->y]);
        }
    }

    public function testGeneratedPresenceFlagsCannotBeAuthoredOrLeakToComputedStyle()
    {
        $renderer = new HtmlRenderer();
        $plain = $renderer->render('<!doctype html><style>html,body{margin:0}p{margin:0;direction:rtl;width:10ch;white-space:pre}</style><p>A<span>B</span></p>', new RenderingContext(400, 200));
        $spoof = $renderer->render('<!doctype html><style>html,body{margin:0}p{margin:0;direction:rtl;width:10ch;white-space:pre;-renderer-preserved-breaks:1;-renderer-tab-gap:1}</style><p>A<span>B</span></p>', new RenderingContext(400, 200));
        $this->assertSame($plain->getDisplayList()->getOperations(), $spoof->getDisplayList()->getOperations());
        $actual = $renderer->render('<!doctype html><p style="white-space:pre">A&#9;B</p>', new RenderingContext(400, 200));
        $style = $actual->getComputedStyle($actual->getDocument()->querySelector('p'));
        $this->assertArrayNotHasKey('-renderer-preserved-breaks', $style);
        $this->assertArrayNotHasKey('-renderer-tab-gap', $style);
    }

    public function testTabBudgetIsReservedBeforeMeasuringSourceSegments()
    {
        $metrics = new class implements \Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface {
            public int $sourceCalls = 0;

            public function measure(string $text, \Symfony\Component\HtmlRenderer\Font\FontStyle $font): \Symfony\Component\HtmlRenderer\Font\TextMetrics
            {
                if ('A' === $text || str_contains($text, "\t")) {
                    ++$this->sourceCalls;
                }

                return new \Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer()->measure($text, $font);
            }
        };
        try {
            new HtmlRenderer()->render('<!doctype html><p style="white-space:pre">A'.str_repeat("\t", 100001).'</p>', new RenderingContext(400, 200, $metrics));
            $this->fail('The existing inline-fragment budget must reject this source.');
        } catch (\LengthException $exception) {
            $this->assertStringContainsString('fragment limit', $exception->getMessage());
        }
        $this->assertSame(0, $metrics->sourceCalls);
    }

    public function testCollapsedTabRunsKeepTheirCompleteEditableSourceRange()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>html,body{margin:0}textarea{font:16px/16px monospace;white-space-collapse:preserve-breaks;text-wrap-mode:nowrap;padding:0;border:0;width:10ch;height:2lh}</style><textarea id="t">A&#9; &#9;B</textarea>', new RenderingContext(400, 200));
        $input = $session->getDocument()->getElementById('t');
        $session->focus($input);
        $session->setTextSelection($input, 1, 4);
        $result = $session->render();
        $this->assertSame("A\t \tB", $session->getValue($input));
        $this->assertSame([1, 4], $session->getTextSelection($input));
        $this->assertSame(1, $result->getTextPosition($input, 9, 8));
        $this->assertSame(4, $result->getTextPosition($input, 15, 8));
        $ops = $result->getDisplayList()->getOperations();
        $this->assertCount(1, array_filter($ops, static fn (array $op): bool => 'rectangle' === $op['type'] && 8.0 === $op['x'] && 8.0 === $op['width']));
        $this->assertSame(16.0, array_values(array_filter($ops, static fn (array $op): bool => 'caret' === $op['type']))[0]['x']);
    }
}
