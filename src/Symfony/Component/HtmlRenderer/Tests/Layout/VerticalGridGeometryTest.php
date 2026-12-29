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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class VerticalGridGeometryTest extends TestCase
{
    #[DataProvider('provideAxes')]
    public function testPhysicalTracksUseLogicalAxes(string $mode, string $direction, string $flow, array $expected)
    {
        $html = '<!doctype html><div id="grid" style="display:grid;writing-mode:'.$mode.';direction:'.$direction.';reading-flow:'.$flow.';width:100px;height:50px;grid-template-columns:3px 4px;grid-template-rows:40px 1fr;gap:1px 2px"><i id="a" tabindex="0"></i><i id="b" tabindex="0"></i><i id="c" tabindex="0"></i><i id="d" tabindex="0"></i></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $document = $session->getDocument();
        $original = iterator_to_array($document->querySelectorAll('i'));
        $result = $session->render();
        foreach ($expected as $id => $coordinates) {
            $bounds = $result->getBounds($document->querySelector('#'.$id))[0];
            $this->assertSame($coordinates, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
        $this->assertSame($original, iterator_to_array($document->querySelectorAll('i')));
    }

    #[DataProvider('provideAxes')]
    public function testReadingOrderKeepsLogicalTuplesWhenPhysicalAxesChange(string $mode, string $direction, string $flow, array $expected)
    {
        $html = '<!doctype html><div style="display:grid;writing-mode:'.$mode.';direction:'.$direction.';reading-flow:'.$flow.';width:100px;height:50px;grid-template-columns:3px 4px;grid-template-rows:40px 1fr;gap:1px 2px"><i id="a" tabindex="0"></i><i id="b" tabindex="0"></i><i id="c" tabindex="0"></i><i id="d" tabindex="0"></i></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $session->render();
        foreach ('grid-columns' === $flow ? ['a', 'c', 'b', 'd'] : ['a', 'b', 'c', 'd'] as $id) {
            $session->focusNext();
            $this->assertSame($id, $session->getFocusedElement()->id);
        }
    }

    public function testOriginalDeviceNumericFixtureRetainsItsSourceOrder()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div style="display:grid;writing-mode:vertical-rl;width:100px;height:50px;grid-template-columns:3 4;grid-template-rows:5ch 1fr;gap:1 2"><i id="a"></i><i id="b"></i><i id="c"></i><i id="d"></i></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(400, 200, null, null, null, null, [], '', [], null, null, null, true));
        foreach (['a' => [60.0, 0.0, 40.0, 3.0], 'b' => [60.0, 5.0, 40.0, 4.0], 'c' => [0.0, 0.0, 59.0, 3.0], 'd' => [0.0, 5.0, 59.0, 4.0]] as $id => $expected) {
            $bounds = $result->getBounds($document->querySelector('#'.$id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
        $this->assertSame(['a', 'b', 'c', 'd'], \array_map(static fn (\Dom\Element $element): string => $element->id, iterator_to_array($document->querySelectorAll('i'))));
    }

    #[DataProvider('provideSizing')]
    public function testPhysicalAreasKeepTheirOwnSizeAndPercentageBases(string $html, array $expected, array $owner)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $result = $session->render();
        $grid = $result->getBounds($session->getDocument()->querySelector('#grid'))[0];
        $this->assertSame($owner, [$grid->width, $grid->height]);
        foreach ($expected as $id => $coordinates) {
            $bounds = $result->getBounds($session->getDocument()->querySelector('#'.$id))[0];
            $this->assertSame($coordinates, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testDeferredIntrinsicContentDoesNotMultiplyNestedLayouts()
    {
        $measurer = new class implements TextMeasurerInterface {
            public int $calls = 0;

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                ++$this->calls;

                return (new MonospaceTextMeasurer())->measure($text, $font);
            }
        };
        $html = '';
        for ($depth = 0; $depth < 6; ++$depth) {
            $html .= '<div style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;grid-template-columns:auto;grid-template-rows:1fr"><div>';
        }
        $text = str_repeat('X', 257);
        $html .= $text.str_repeat('</div></div>', 6);
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 240, $measurer, null, null, null, [], ''));
        $session->render();
        $this->assertSame(9, $measurer->calls);
        $this->assertSame($text, $session->getDocument()->body->textContent);
    }

    public function testFinalPhysicalAreaLaysOutDescendantsAndKeepsTheirNativeHitOwner()
    {
        $html = '<!doctype html><div id="grid" style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px"><div id="a" style="height:20px"><div id="leaf" style="width:100%;height:100%;background:red"></div></div><div></div><div></div><div></div></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $leaf = $session->getDocument()->querySelector('#leaf');
        $result = $session->render();
        $bounds = $result->getBounds($leaf)[0];
        $this->assertSame([60.0, 0.0, 40.0, 20.0], [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertSame($leaf, $result->getElementAt(70, 10));
        $backgrounds = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'rectangle' === $operation['type'] && '#ff0000' === ($operation['color'] ?? null)));
        $this->assertCount(1, $backgrounds);
        $this->assertSame([60.0, 0.0, 40.0, 20.0], \array_map(static fn (string $key): float => $backgrounds[0][$key], ['x', 'y', 'width', 'height']));
    }

    public function testDefiniteTrackPercentagesUseTheirLogicalAxes()
    {
        $html = '<!doctype html><div style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;grid-template-columns:25% 1fr;grid-template-rows:50% 1fr;gap:1px 2px"><i id="a"></i><i id="b"></i><i id="c"></i><i id="d"></i></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $result = $session->render();
        foreach (['a' => [50.0, 0.0, 50.0, 20.0], 'b' => [50.0, 22.0, 50.0, 58.0], 'c' => [0.0, 0.0, 49.0, 20.0], 'd' => [0.0, 22.0, 49.0, 58.0]] as $id => $expected) {
            $bounds = $result->getBounds($session->getDocument()->querySelector('#'.$id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public function testDeviceConstraintsFollowThePhysicalTrackAndGapAxes()
    {
        $metrics = new class implements LayoutMetricsInterface {
            public array $axes = [];

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return $resolved;
            }

            public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
            {
                $quantum = $vertical ? 5.0 : 10.0;

                return round($length / $quantum) * $quantum;
            }

            public function outsideMarkerGutter(float $naturalGroupWidth): float
            {
                return 0.0;
            }

            public function scrollbarThickness(bool $vertical, bool $thin = false): float
            {
                return 0.0;
            }

            public function distribute(array $lengths, bool $vertical): array
            {
                $this->axes[] = $vertical;
                $quantum = $vertical ? 5.0 : 10.0;

                return \array_map(static fn (float $length): float => round($length / $quantum) * $quantum, $lengths);
            }
        };
        $html = '<!doctype html><div style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;grid-template-columns:13px 17px;grid-template-rows:31px 1fr;gap:6px 7px"><i id="a"></i><i id="b"></i><i id="c"></i><i id="d"></i></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, $metrics, null, [], ''));
        $result = $session->render();
        foreach (['a' => [70.0, 0.0, 30.0, 15.0], 'b' => [70.0, 20.0, 30.0, 15.0], 'c' => [0.0, 0.0, 60.0, 15.0], 'd' => [0.0, 20.0, 60.0, 15.0]] as $id => $expected) {
            $bounds = $result->getBounds($session->getDocument()->querySelector('#'.$id))[0];
            $this->assertSame($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
        $this->assertSame([true, false], $metrics->axes);
    }

    public static function provideSizing(): iterable
    {
        yield 'vertical-auto-tracks' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;'
                .'grid-template-columns:auto auto;grid-template-rows:auto auto;gap:1px 2px">'
                .'<i id="a" style="width:10px;height:5px" tabindex="0"></i>'
                .'<i id="b" style="width:10px;height:5px" tabindex="0"></i>'
                .'<i id="c" style="width:10px;height:5px" tabindex="0"></i>'
                .'<i id="d" style="width:10px;height:5px" tabindex="0"></i></div>',
            [
                'a' => [90.0, 0.0, 10.0, 5.0],
                'b' => [90.0, 41.0, 10.0, 5.0],
                'c' => [39.5, 0.0, 10.0, 5.0],
                'd' => [39.5, 41.0, 10.0, 5.0],
            ],
            [100.0, 80.0],
        ];
        yield 'vertical-align-center' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px;justify-items:center;'
                .'align-items:center"><i id="a" style="width:10px;height:5px" tabindex="0"></i>'
                .'<i id="b" style="width:10px;height:5px" tabindex="0"></i>'
                .'<i id="c" style="width:10px;height:5px" tabindex="0"></i>'
                .'<i id="d" style="width:10px;height:5px" tabindex="0"></i></div>',
            [
                'a' => [75.0, 7.5, 10.0, 5.0],
                'b' => [75.0, 34.5, 10.0, 5.0],
                'c' => [24.5, 7.5, 10.0, 5.0],
                'd' => [24.5, 34.5, 10.0, 5.0],
            ],
            [100.0, 80.0],
        ];
        yield 'vertical-orthogonal' => [
            '<!doctype html><style>html,body{margin:0}</style>'
                .'<div id="grid" style="display:grid;writing-mode:vertical-rl;width:100px;height:80px;'
                .'grid-template-columns:20px 30px;grid-template-rows:40px 1fr;gap:1px 2px">'
                .'<i id="a" style="writing-mode:horizontal-tb;width:10px;height:5px" tabindex="0"></i>'
                .'<i id="b" style="writing-mode:horizontal-tb;width:10px;height:5px" tabindex="0"></i>'
                .'<i id="c" style="writing-mode:horizontal-tb;width:10px;height:5px" tabindex="0"></i>'
                .'<i id="d" style="writing-mode:horizontal-tb;width:10px;height:5px" tabindex="0"></i></div>',
            [
                'a' => [90.0, 0.0, 10.0, 5.0],
                'b' => [90.0, 22.0, 10.0, 5.0],
                'c' => [49.0, 0.0, 10.0, 5.0],
                'd' => [49.0, 22.0, 10.0, 5.0],
            ],
            [100.0, 80.0],
        ];
    }

    public static function provideAxes(): iterable
    {
        yield 'horizontal-tb-ltr-normal' => ['horizontal-tb', 'ltr', 'normal', ['a' => [0.0, 0.0, 3.0, 40.0], 'b' => [5.0, 0.0, 4.0, 40.0], 'c' => [0.0, 41.0, 3.0, 9.0], 'd' => [5.0, 41.0, 4.0, 9.0]]];
        yield 'horizontal-tb-ltr-grid-rows' => ['horizontal-tb', 'ltr', 'grid-rows', ['a' => [0.0, 0.0, 3.0, 40.0], 'b' => [5.0, 0.0, 4.0, 40.0], 'c' => [0.0, 41.0, 3.0, 9.0], 'd' => [5.0, 41.0, 4.0, 9.0]]];
        yield 'horizontal-tb-ltr-grid-columns' => ['horizontal-tb', 'ltr', 'grid-columns', ['a' => [0.0, 0.0, 3.0, 40.0], 'b' => [5.0, 0.0, 4.0, 40.0], 'c' => [0.0, 41.0, 3.0, 9.0], 'd' => [5.0, 41.0, 4.0, 9.0]]];
        yield 'horizontal-tb-rtl-normal' => ['horizontal-tb', 'rtl', 'normal', ['a' => [97.0, 0.0, 3.0, 40.0], 'b' => [91.0, 0.0, 4.0, 40.0], 'c' => [97.0, 41.0, 3.0, 9.0], 'd' => [91.0, 41.0, 4.0, 9.0]]];
        yield 'horizontal-tb-rtl-grid-rows' => ['horizontal-tb', 'rtl', 'grid-rows', ['a' => [97.0, 0.0, 3.0, 40.0], 'b' => [91.0, 0.0, 4.0, 40.0], 'c' => [97.0, 41.0, 3.0, 9.0], 'd' => [91.0, 41.0, 4.0, 9.0]]];
        yield 'horizontal-tb-rtl-grid-columns' => ['horizontal-tb', 'rtl', 'grid-columns', ['a' => [97.0, 0.0, 3.0, 40.0], 'b' => [91.0, 0.0, 4.0, 40.0], 'c' => [97.0, 41.0, 3.0, 9.0], 'd' => [91.0, 41.0, 4.0, 9.0]]];
        yield 'vertical-rl-ltr-normal' => ['vertical-rl', 'ltr', 'normal', ['a' => [60.0, 0.0, 40.0, 3.0], 'b' => [60.0, 5.0, 40.0, 4.0], 'c' => [0.0, 0.0, 59.0, 3.0], 'd' => [0.0, 5.0, 59.0, 4.0]]];
        yield 'vertical-rl-ltr-grid-rows' => ['vertical-rl', 'ltr', 'grid-rows', ['a' => [60.0, 0.0, 40.0, 3.0], 'b' => [60.0, 5.0, 40.0, 4.0], 'c' => [0.0, 0.0, 59.0, 3.0], 'd' => [0.0, 5.0, 59.0, 4.0]]];
        yield 'vertical-rl-ltr-grid-columns' => ['vertical-rl', 'ltr', 'grid-columns', ['a' => [60.0, 0.0, 40.0, 3.0], 'b' => [60.0, 5.0, 40.0, 4.0], 'c' => [0.0, 0.0, 59.0, 3.0], 'd' => [0.0, 5.0, 59.0, 4.0]]];
        yield 'vertical-rl-rtl-normal' => ['vertical-rl', 'rtl', 'normal', ['a' => [60.0, 47.0, 40.0, 3.0], 'b' => [60.0, 41.0, 40.0, 4.0], 'c' => [0.0, 47.0, 59.0, 3.0], 'd' => [0.0, 41.0, 59.0, 4.0]]];
        yield 'vertical-rl-rtl-grid-rows' => ['vertical-rl', 'rtl', 'grid-rows', ['a' => [60.0, 47.0, 40.0, 3.0], 'b' => [60.0, 41.0, 40.0, 4.0], 'c' => [0.0, 47.0, 59.0, 3.0], 'd' => [0.0, 41.0, 59.0, 4.0]]];
        yield 'vertical-rl-rtl-grid-columns' => ['vertical-rl', 'rtl', 'grid-columns', ['a' => [60.0, 47.0, 40.0, 3.0], 'b' => [60.0, 41.0, 40.0, 4.0], 'c' => [0.0, 47.0, 59.0, 3.0], 'd' => [0.0, 41.0, 59.0, 4.0]]];
        yield 'vertical-lr-ltr-normal' => ['vertical-lr', 'ltr', 'normal', ['a' => [0.0, 0.0, 40.0, 3.0], 'b' => [0.0, 5.0, 40.0, 4.0], 'c' => [41.0, 0.0, 59.0, 3.0], 'd' => [41.0, 5.0, 59.0, 4.0]]];
        yield 'vertical-lr-ltr-grid-rows' => ['vertical-lr', 'ltr', 'grid-rows', ['a' => [0.0, 0.0, 40.0, 3.0], 'b' => [0.0, 5.0, 40.0, 4.0], 'c' => [41.0, 0.0, 59.0, 3.0], 'd' => [41.0, 5.0, 59.0, 4.0]]];
        yield 'vertical-lr-ltr-grid-columns' => ['vertical-lr', 'ltr', 'grid-columns', ['a' => [0.0, 0.0, 40.0, 3.0], 'b' => [0.0, 5.0, 40.0, 4.0], 'c' => [41.0, 0.0, 59.0, 3.0], 'd' => [41.0, 5.0, 59.0, 4.0]]];
        yield 'vertical-lr-rtl-normal' => ['vertical-lr', 'rtl', 'normal', ['a' => [0.0, 47.0, 40.0, 3.0], 'b' => [0.0, 41.0, 40.0, 4.0], 'c' => [41.0, 47.0, 59.0, 3.0], 'd' => [41.0, 41.0, 59.0, 4.0]]];
        yield 'vertical-lr-rtl-grid-rows' => ['vertical-lr', 'rtl', 'grid-rows', ['a' => [0.0, 47.0, 40.0, 3.0], 'b' => [0.0, 41.0, 40.0, 4.0], 'c' => [41.0, 47.0, 59.0, 3.0], 'd' => [41.0, 41.0, 59.0, 4.0]]];
        yield 'vertical-lr-rtl-grid-columns' => ['vertical-lr', 'rtl', 'grid-columns', ['a' => [0.0, 47.0, 40.0, 3.0], 'b' => [0.0, 41.0, 40.0, 4.0], 'c' => [41.0, 47.0, 59.0, 3.0], 'd' => [41.0, 41.0, 59.0, 4.0]]];
    }
}
