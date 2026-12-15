<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Paint\BackgroundGeometry;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DisplayListDropShadowTest extends TestCase
{
    public function testTheShadowFollowsPaintedDescendantsInsteadOfTheOwnersBox()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $metrics = new TerminalTextMeasurer(8, Density::Condensed === $density ? 8 : 16);
            $media = new MediaContext(ColorScheme::Dark, $density, false, false);
            $list = new DisplayList([
                ['type' => 'push-drop-shadow', 'x' => 16.0, 'y' => $metrics->cellHeight, 'blur' => 0.0, 'color' => '#ff0000'],
                ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'A B', 'color' => '#ffffff'],
                ['type' => 'pop-drop-shadow'],
            ]);
            $screen = new ScreenBuffer(8, 4);
            $screen->write(implode("\r\n", (new DisplayListRenderer($metrics, $media))->render($list, 8, 4)));
            $cells = $screen->getCells();
            $this->assertSame('A B', rtrim(explode("\n", $screen->getScreen())[0]));
            $this->assertStringContainsString('48;2;255;0;0', $cells[1][2]['style']);
            $this->assertStringNotContainsString('48;2;255;0;0', $cells[1][3]['style']);
            $this->assertStringContainsString('48;2;255;0;0', $cells[1][4]['style']);
        }
    }

    public function testSubsequentFiltersAndShadowsConsumeThePreviousSourceGroup()
    {
        $list = new DisplayList([
            ['type' => 'push-filter', 'functions' => [['invert', 1.0], ['brightness', 1.0]]],
            ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
            ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'X', 'color' => '#ffffff'],
            ['type' => 'pop-drop-shadow'],
            ['type' => 'pop-filter'],
        ]);
        $screen = self::screen($list);
        $this->assertStringContainsString('48;2;0;255;255', $screen->getCells()[1][1]['style']);
        $ops = $list->getOperations();
        array_splice($ops, 0, 1);
        array_pop($ops);
        array_unshift($ops, ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#00ff00']);
        $ops[] = ['type' => 'pop-drop-shadow'];
        $this->assertStringContainsString('48;2;0;255;0', self::screen(new DisplayList($ops))->getCells()[2][2]['style']);
    }

    public function testTransparentSourceAndForcedColorsDoNotCastAShadow()
    {
        $ops = [
            ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
            ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'X', 'color' => 'transparent'],
            ['type' => 'pop-drop-shadow'],
        ];
        $this->assertSame('', trim(self::screen(new DisplayList($ops))->getScreen()));
        $ops[1]['color'] = '#ffffff';
        $media = new MediaContext(ColorScheme::Dark, Density::Regular, false, true);
        $screen = new ScreenBuffer(8, 4);
        $screen->write(implode("\r\n", (new DisplayListRenderer(new TerminalTextMeasurer(), $media))->render(new DisplayList($ops), 8, 4)));
        $this->assertSame('', $screen->getCells()[1][1]['style']);
    }

    public function testLocalOffsetExcludesTransformTranslationAndAncestorClipsStillApply()
    {
        $list = new DisplayList([
            ['type' => 'push-clip', 'x' => 0, 'y' => 0, 'width' => 24, 'height' => 64],
            ['type' => 'push-transform', 'matrix' => [1.0, 0.0, 0.0, 1.0, 8.0, 0.0]],
            ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
            ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'AB', 'color' => '#ffffff'],
            ['type' => 'pop-drop-shadow'],
            ['type' => 'pop-transform'],
            ['type' => 'pop-clip'],
        ]);
        $cells = self::screen($list)->getCells();
        $this->assertStringContainsString('48;2;255;0;0', $cells[1][2]['style']);
        $this->assertSame('', $cells[1][3]['style']);
        $this->assertSame('A', $cells[0][1]['char']);
    }

    public function testSourceTransferDoesNotReencodeWideGraphemesOrTheirStyles()
    {
        $ops = [['type' => 'text', 'x' => 0, 'y' => 0, 'text' => "界e\u{301}", 'color' => '#123456']];
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(ColorScheme::Dark, Density::Regular, false, false));
        $plain = $renderer->render(new DisplayList($ops), 8, 4);
        array_unshift($ops, ['type' => 'push-drop-shadow', 'x' => 10000.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000']);
        $ops[] = ['type' => 'pop-drop-shadow'];
        $this->assertSame($plain, $renderer->render(new DisplayList($ops), 8, 4));
    }

    public function testShadowAlphaUsesTheActualBackdrop()
    {
        $list = new DisplayList([
            ['type' => 'rectangle', 'x' => 0, 'y' => 0, 'width' => 64, 'height' => 64, 'color' => '#0000ff'],
            ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => 'rgba(255, 0, 0, 0.5)'],
            ['type' => 'text', 'x' => 0, 'y' => 0, 'text' => 'X', 'color' => '#ffffff'],
            ['type' => 'pop-drop-shadow'],
        ]);
        $this->assertStringContainsString('48;2;128;0;128', self::screen($list)->getCells()[1][1]['style']);
    }

    public function testTemporaryBudgetCountsColorGroupsAllocatedBeforeTheShadow()
    {
        $list = new DisplayList([
            ['type' => 'push-filter', 'functions' => [['grayscale', 1.0]]],
            ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
        ]);
        $this->expectException(\LengthException::class);
        (new DisplayListRenderer())->render($list, 400, 100);
    }

    public function testAnUnclosedSourceGroupIsRejected()
    {
        $this->expectException(\UnexpectedValueException::class);
        (new DisplayListRenderer())->render(new DisplayList([['type' => 'push-drop-shadow', 'x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000']]), 1, 1);
    }

    public function testSourceAlphaAndOpacityGroupsSurviveShadowTransfers()
    {
        foreach ([16, 8] as $height) {
            $shadow = ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => (float) $height, 'blur' => 0.0, 'color' => '#ff0000'];
            $rect = ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => (float) $height, 'color' => '#ffffff'];
            $pop = ['type' => 'pop-drop-shadow'];
            $half = ['type' => 'push-opacity', 'opacity' => 0.5];
            $end = ['type' => 'pop-opacity'];
            $filter = ['type' => 'push-filter', 'functions' => [['opacity', 0.5]]];
            $unfilter = ['type' => 'pop-filter'];
            foreach ([
                [[$shadow, $half, $rect, $rect, $end, $pop], 1, 128],
                [[$shadow, array_replace($rect, ['color' => 'rgba(255, 255, 255, 0.5)']), $pop], 1, 128],
                [[$half, $shadow, $rect, $rect, $pop, $end], 1, 128],
                [[$shadow, $half, $rect, $end, $half, $rect, $end, $pop], 1, 191],
                [[$shadow, $filter, $rect, $unfilter, $pop], 1, 128],
                [[$shadow, $filter, $shadow, $rect, $pop, $unfilter, $pop], 2, 128],
            ] as [$operations, $offset, $red]) {
                $screen = new ScreenBuffer(8, 4);
                $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8, $height), new MediaContext(ColorScheme::Dark, 8 === $height ? Density::Condensed : Density::Regular, false, false));
                $screen->write(implode("\r\n", $renderer->render(new DisplayList($operations), 8, 4)));
                $this->assertStringContainsString('48;2;'.$red.';0;0', $screen->getCells()[$offset][$offset]['style'], json_encode($operations));
            }
        }
    }

    public function testChainedShadowsRetainTheirOwnColorAlpha()
    {
        foreach ([1.0 => 128, '0.5' => 64] as $opacity => $blue) {
            $ops = [
                ['type' => 'push-opacity', 'opacity' => (float) $opacity],
                ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#0000ff'],
                ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => 'rgba(255, 0, 0, 0.5)'],
                ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'color' => '#ffffff'],
                ['type' => 'pop-drop-shadow'],
                ['type' => 'pop-drop-shadow'],
                ['type' => 'pop-opacity'],
            ];
            $this->assertStringContainsString('48;2;0;0;'.$blue, self::screen(new DisplayList($ops))->getCells()[2][2]['style']);
        }
    }

    public function testOpacitySnapshotsShareTheTemporaryGroupBudgetAndReleaseAfterFailure()
    {
        $renderer = new DisplayListRenderer();
        $shadow = ['type' => 'push-drop-shadow', 'x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'];
        foreach ([
            [array_merge([$shadow], array_fill(0, 64, ['type' => 'push-opacity', 'opacity' => .5])), 1, 1],
            [[$shadow, ['type' => 'push-opacity', 'opacity' => .5]], 32769, 1],
        ] as [$operations, $columns, $rows]) {
            try {
                $renderer->render(new DisplayList($operations), $columns, $rows);
                $this->fail('The snapshot must be reserved before allocation.');
            } catch (\LengthException) {
                $this->assertSame([' '], $renderer->render(new DisplayList(), 1, 1));
            }
        }
    }

    public function testBinaryMasksPreserveSourceAlphaAndTheExistingVisibilityThreshold()
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('GD is required.');
        }
        $axis = BackgroundGeometry::axis(0, 32, 32, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');
        foreach (['0' => false, '.25' => true, '.5' => true, '1' => true] as $alpha => $visible) {
            $mask = ['type' => 'push-mask', 'x' => 0.0, 'y' => 0.0, 'source' => ['mime-type' => 'image/svg+xml', 'data' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect width="16" height="16" opacity="'.$alpha.'"/></svg>'], 'pattern' => ['x' => $axis, 'y' => $axis], 'clip' => ['x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0], 'mode' => 'alpha'];
            $ops = [
                ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
                $mask,
                ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'color' => 'rgba(255, 255, 255, 0.5)'],
                ['type' => 'pop-mask'],
                ['type' => 'pop-drop-shadow'],
            ];
            $cell = self::screen(new DisplayList($ops))->getCells()[1][1];
            if ($visible) {
                $this->assertStringContainsString('48;2;128;0;0', $cell['style']);
            } else {
                $this->assertSame('', $cell['style']);
            }
        }
    }

    public function testSourceTransferKeepsLinksAndScaledTextWhileRetainingAlpha()
    {
        foreach ([['text' => "界e\u{301}", 'href' => 'https://example.test'], ['text' => 'AB', 'font-size' => 32, 'font-family' => 'monospace']] as $text) {
            $op = $text + ['type' => 'text', 'x' => 0, 'y' => 0, 'color' => '#ffffff'];
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8, 16, true), new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, null, false, MediaContext::TRUE_COLORS, true));
            $base = [['type' => 'push-opacity', 'opacity' => .5], $op, ['type' => 'pop-opacity']];
            $expected = $renderer->render(new DisplayList($base), 8, 4);
            $shadow = ['type' => 'push-drop-shadow', 'x' => 10000.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'];
            $this->assertSame($expected, $renderer->render(new DisplayList([$shadow, ...$base, ['type' => 'pop-drop-shadow']]), 8, 4));
        }
    }

    public function testScaledGlyphCoverageCastsAShadowWithoutFillingOrdinaryTextGaps()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8, 16, true), new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, null, false, MediaContext::TRUE_COLORS, true));
        $screen = new ScreenBuffer(8, 4);
        $screen->write(implode("\r\n", $renderer->render(new DisplayList([
            ['type' => 'push-drop-shadow', 'x' => 16.0, 'y' => 32.0, 'blur' => 0.0, 'color' => '#ff0000'],
            ['type' => 'push-opacity', 'opacity' => .5],
            ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'A', 'font-size' => 32.0, 'color' => '#ffffff'],
            ['type' => 'pop-opacity'],
            ['type' => 'pop-drop-shadow'],
        ]), 8, 4)));
        $this->assertStringContainsString('48;2;128;0;0', $screen->getCells()[2][2]['style']);
    }

    public function testSampledBackgroundAndTextMaskPaintRetainTheirFinalAlpha()
    {
        $rectangle = ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'color' => 'rgba(255, 255, 255, 0.5)'];
        $run = ['x' => 0.0, 'y' => 0.0, 'text' => 'A', 'matrix' => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], 'clips' => []];
        $gradient = ['type' => 'gradient', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'gradient' => ['kind' => 'linear', 'center' => [4.0, 8.0], 'direction' => [1.0, 0.0], 'length' => 8.0, 'from' => 0.0, 'repeating' => false, 'space' => 'srgb', 'hue' => 'shorter', 'stops' => [[[[1.0, 1.0, 1.0], .5], 0.0], [[[1.0, 1.0, 1.0], .5], 1.0]]]];
        foreach ([
            $gradient,
            $gradient + ['text-mask' => [$run]],
            ['type' => 'background-group', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'layers' => [$rectangle]],
            $rectangle + ['text-mask' => [$run]],
            ['type' => 'background-group', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'layers' => [$rectangle + ['text-mask' => [$run]]], 'text-mask' => [$run]],
        ] as $paint) {
            $ops = [
                ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
                $paint,
                ['type' => 'pop-drop-shadow'],
            ];
            $this->assertStringContainsString('48;2;128;0;0', self::screen(new DisplayList($ops))->getCells()[1][1]['style'], json_encode($paint));
        }
    }

    public function testOpacitySnapshotBudgetsAcceptTheirExactBoundaries()
    {
        $renderer = new DisplayListRenderer();
        $shadow = ['type' => 'push-drop-shadow', 'x' => 0.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'];
        $operations = [$shadow, ...array_fill(0, 63, ['type' => 'push-opacity', 'opacity' => .5]), ...array_fill(0, 63, ['type' => 'pop-opacity']), ['type' => 'pop-drop-shadow']];
        $this->assertSame([' '], $renderer->render(new DisplayList($operations), 1, 1));
        $this->assertCount(1, $renderer->render(new DisplayList([$shadow, ['type' => 'push-opacity', 'opacity' => .5], ['type' => 'pop-opacity'], ['type' => 'pop-drop-shadow']]), 32768, 1));
    }

    public function testPublicNativeDocumentEmitsAndPaintsTheResolvedSourceGroup()
    {
        foreach ([16, 8] as $height) {
            $metrics = new TerminalTextMeasurer(8, $height);
            $context = new \Symfony\Component\HtmlRenderer\RenderingContext(64, 4 * $height, $metrics, null, new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics($metrics), new \Symfony\Component\HtmlRenderer\Font\FontStyle('monospace', 16, $height), [], '');
            $view = (new \Symfony\Component\TuiHtml\Html\HtmlBuilder($context, new \Symfony\Component\HtmlRenderer\HtmlRenderer(), $metrics))->build('<div id="owner" style="filter:drop-shadow(1ch 1lh #ff0000)"><div style="width:1ch;height:1lh;background:rgb(255 255 255 / .5)"></div></div>');
            $density = 8 === $height ? Density::Condensed : Density::Regular;
            $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density, false, false, false, new \Symfony\Component\TuiHtml\Style\CellSize(8, $height)));
            $source = $view->getDocument()->saveHtml();
            $owner = $view->getById('owner');
            $terminal = new \Symfony\Component\Tui\Terminal\VirtualTerminal(8, 4);
            $tui = new \Symfony\Component\Tui\Tui(null, $terminal);
            try {
                $view->mount($tui);
                $tui->setFocus(null);
                $tui->start();
                $tui->processRender();
                $screen = new ScreenBuffer(8, 4);
                $screen->write($terminal->getOutput());
                $this->assertStringContainsString('48;2;128;0;0', $screen->getCells()[1][1]['style']);
                $this->assertSame($owner, $view->getById('owner'));
                $this->assertSame($source, $view->getDocument()->saveHtml());
                $this->assertContains('push-drop-shadow', array_column($view->getSession()->render()->getDisplayList()->getOperations(), 'type'));
            } finally {
                $tui->stop();
            }
        }
    }

    public function testDimmingDoesNotTurnOrdinarySpacesIntoSourceInk()
    {
        $ops = [
            ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'],
            ['type' => 'push-opacity', 'opacity' => .5],
            ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'A B', 'color' => '#ffffff'],
            ['type' => 'pop-opacity'],
            ['type' => 'pop-drop-shadow'],
        ];
        $cells = self::screen(new DisplayList($ops))->getCells();
        $this->assertStringContainsString('48;2;128;0;0', $cells[1][1]['style']);
        $this->assertSame('', $cells[1][2]['style']);
        $this->assertStringContainsString('48;2;128;0;0', $cells[1][3]['style']);
    }

    public function testIgnoredForcedColorEffectsPreserveOpaqueSourceClearingAndTextTransparency()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), (new MediaContext())->withForcedColors(true));
        $backdrop = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'ABCDE', 'color' => '#ff0000'];
        $shadow = ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'];
        foreach ([
            ['type' => 'rectangle', 'x' => 8.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'color' => '#ffffff'],
            ['type' => 'text', 'x' => 8.0, 'y' => 0.0, 'text' => 'X Y', 'color' => '#ffffff'],
        ] as $source) {
            $this->assertSame($renderer->render(new DisplayList([$backdrop, $source]), 5, 2), $renderer->render(new DisplayList([$backdrop, $shadow, $source, ['type' => 'pop-drop-shadow']]), 5, 2));
        }
    }

    public function testDefaultSourceBackgroundClearsBehindGlyphsWhileUnbackedTextRemainsTransparent()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(ColorScheme::Dark, Density::Regular, false, false));
        $backdrop = [
            ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 40.0, 'height' => 32.0, 'color' => '#0000ff'],
            ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'ABCDE', 'color' => '#ffffff'],
        ];
        $shadow = ['type' => 'push-drop-shadow', 'x' => 10000.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'];
        $canvas = ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'color' => 'default'];
        $text = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'A', 'color' => '#ffffff'];
        $filter = ['type' => 'push-filter', 'functions' => [['brightness', 1.0]]];
        $wrappers = [
            [[$shadow], [['type' => 'pop-drop-shadow']]],
            [[$filter, $shadow], [['type' => 'pop-drop-shadow'], ['type' => 'pop-filter']]],
            [[$shadow, $filter], [['type' => 'pop-filter'], ['type' => 'pop-drop-shadow']]],
        ];
        if (\extension_loaded('gd')) {
            $axis = BackgroundGeometry::axis(0, 32, 32, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');
            $mask = ['type' => 'push-mask', 'x' => 0.0, 'y' => 0.0, 'source' => ['mime-type' => 'image/svg+xml', 'data' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32"><rect width="32" height="32"/></svg>'], 'pattern' => ['x' => $axis, 'y' => $axis], 'clip' => ['x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0], 'mode' => 'alpha'];
            $wrappers[] = [[$shadow, $mask], [['type' => 'pop-mask'], ['type' => 'pop-drop-shadow']]];
        }
        foreach ($wrappers as [$open, $close]) {
            foreach ([[$text], [$canvas, $text]] as $source) {
                $this->assertSame($renderer->render(new DisplayList([...$backdrop, ...$source]), 5, 2), $renderer->render(new DisplayList([...$backdrop, ...$open, ...$source, ...$close]), 5, 2), json_encode($open));
            }
        }
    }

    public function testZeroFilterAlphaDoesNotIntroduceDefaultBackgroundCoverage()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(ColorScheme::Dark, Density::Regular, false, false));
        $backdrop = [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 40.0, 'height' => 32.0, 'color' => '#0000ff'], ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'ABCDE', 'color' => '#ffffff']];
        $shadow = ['type' => 'push-drop-shadow', 'x' => 10000.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'];
        $source = ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 16.0, 'color' => 'default'];
        $this->assertSame($renderer->render(new DisplayList($backdrop), 5, 2), $renderer->render(new DisplayList([$shadow, ...$backdrop, ['type' => 'push-filter', 'functions' => [['opacity', 0.0]]], $source, ['type' => 'pop-filter'], ['type' => 'pop-drop-shadow']]), 5, 2));
    }

    public function testUnknownDefaultBackgroundMaskKeepsTheWholeCellApproximation()
    {
        if (!\extension_loaded('gd')) {
            $this->markTestSkipped('GD is required.');
        }
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(ColorScheme::Dark, Density::Regular, false, false));
        $axis = BackgroundGeometry::axis(0, 32, 32, ['percent' => 0.0, 'offset' => 0.0, 'fromEnd' => false], 'no-repeat');
        $backdrop = [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 40.0, 'height' => 32.0, 'color' => '#0000ff'], ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'ABCDE', 'color' => '#ffffff']];
        $shadow = ['type' => 'push-drop-shadow', 'x' => 10000.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'];
        $source = [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0, 'color' => 'default']];
        foreach (['<rect width="32" height="8"/>', '<rect y="8" width="32" height="8"/>'] as $shape) {
            $mask = ['type' => 'push-mask', 'x' => 0.0, 'y' => 0.0, 'source' => ['mime-type' => 'image/svg+xml', 'data' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32">'.$shape.'</svg>'], 'pattern' => ['x' => $axis, 'y' => $axis], 'clip' => ['x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 32.0], 'mode' => 'alpha'];
            $this->assertSame($renderer->render(new DisplayList([...$backdrop, ...$source]), 5, 2), $renderer->render(new DisplayList([...$backdrop, $shadow, $mask, ...$source, ['type' => 'pop-mask'], ['type' => 'pop-drop-shadow']]), 5, 2));
        }
    }

    public function testExplicitDefaultBackgroundRemainsOwnedBehindScaledSourceGlyphs()
    {
        $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8, 16, true), new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, null, false, MediaContext::TRUE_COLORS, true));
        $backdrop = [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 40.0, 'height' => 48.0, 'color' => '#0000ff']];
        $source = [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 32.0, 'color' => 'default'], ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => 'A', 'font-size' => 32.0, 'color' => '#ffffff']];
        $shadow = ['type' => 'push-drop-shadow', 'x' => 10000.0, 'y' => 0.0, 'blur' => 0.0, 'color' => '#ff0000'];
        $this->assertSame($renderer->render(new DisplayList([...$backdrop, ...$source]), 5, 3), $renderer->render(new DisplayList([...$backdrop, $shadow, ...$source, ['type' => 'pop-drop-shadow']]), 5, 3));
    }

    public function testResolvedLineAndUniformBorderPaintRetainTheirSourceAlpha()
    {
        $model = ['kind' => 'linear', 'center' => [12.0, 24.0], 'direction' => [1.0, 0.0], 'length' => 24.0, 'from' => 0.0, 'repeating' => false, 'space' => 'srgb', 'hue' => 'shorter', 'stops' => [[[[1.0, 1.0, 1.0], .5], 0.0], [[[1.0, 1.0, 1.0], .5], 1.0]]];
        foreach ([
            ['type' => 'border', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 48.0, 'thickness' => 1.0, 'style' => 'solid', 'color' => '#808080', 'source' => ['type' => 'gradient', 'gradient' => $model]],
            ['type' => 'scrollbar', 'axis' => 'y', 'thin' => false, 'track' => ['x' => 0.0, 'y' => 16.0, 'width' => 8.0, 'height' => 16.0], 'thumb' => ['x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => 16.0], 'track-color' => [[1.0, 1.0, 1.0], .5], 'thumb-color' => [[1.0, 1.0, 1.0], .5]],
            ['type' => 'line', 'x1' => 0.0, 'y1' => 0.0, 'x2' => 8.0, 'y2' => 0.0, 'width' => 1.0, 'style' => 'solid', 'color' => [[1.0, 1.0, 1.0], .5]],
            ['type' => 'border', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 48.0, 'thickness' => 1.0, 'style' => 'solid', 'color' => 'rgba(255, 255, 255, 0.5)'],
        ] as $source) {
            $ops = [['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => 16.0, 'blur' => 0.0, 'color' => '#ff0000'], $source, ['type' => 'pop-drop-shadow']];
            $this->assertStringContainsString('48;2;128;0;0', self::screen(new DisplayList($ops))->getCells()[1][1]['style']);
        }
    }

    public function testBorderSideAlphaUsesPaintOwnershipInsteadOfPremixedRgb()
    {
        foreach ([1.0 => [128, 255], '0.5' => [64, 128]] as $opacity => [$top, $right]) {
            $edge = ['thickness' => 1.0, 'style' => 'solid', 'color' => '#808080'];
            $border = ['type' => 'border', 'x' => 0.0, 'y' => 0.0, 'width' => 24.0, 'height' => 48.0, 'color' => '#808080', 'sides' => ['top' => array_replace($edge, ['color' => 'rgba(255, 255, 255, 0.5)']), 'right' => $edge, 'bottom' => $edge, 'left' => $edge]];
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(ColorScheme::Dark, Density::Regular, false, false));
            $screen = new ScreenBuffer(8, 8);
            $ops = [['type' => 'push-opacity', 'opacity' => (float) $opacity], ['type' => 'push-drop-shadow', 'x' => 32.0, 'y' => 64.0, 'blur' => 0.0, 'color' => '#ff0000'], $border, ['type' => 'pop-drop-shadow'], ['type' => 'pop-opacity']];
            $screen->write(implode("\r\n", $renderer->render(new DisplayList($ops), 8, 8)));
            $cells = $screen->getCells();
            $this->assertSame($cells[0][1]['style'], $cells[1][2]['style']);
            $this->assertStringContainsString('48;2;'.$top.';0;0', $cells[4][5]['style']);
            $this->assertStringContainsString('48;2;'.$top.';0;0', $cells[4][6]['style']);
            $this->assertStringContainsString('48;2;'.$right.';0;0', $cells[5][6]['style']);
        }
    }

    public function testOpaqueDefaultBackgroundContributesToTheShadowSourceInBothDensities()
    {
        foreach ([16, 8] as $height) {
            $renderer = new DisplayListRenderer(new TerminalTextMeasurer(8, $height), new MediaContext(ColorScheme::Dark, 8 === $height ? Density::Condensed : Density::Regular, false, false));
            $screen = new ScreenBuffer(4, 3);
            $screen->write(implode("\r\n", $renderer->render(new DisplayList([
                ['type' => 'push-drop-shadow', 'x' => 8.0, 'y' => (float) $height, 'blur' => 0.0, 'color' => '#ff0000'],
                ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => 8.0, 'height' => (float) $height, 'color' => 'default'],
                ['type' => 'pop-drop-shadow'],
            ]), 4, 3)));
            $this->assertStringContainsString('48;2;255;0;0', $screen->getCells()[1][1]['style']);
        }
    }

    private static function screen(DisplayList $list): ScreenBuffer
    {
        $media = new MediaContext(ColorScheme::Dark, Density::Regular, false, false);
        $screen = new ScreenBuffer(8, 4);
        $screen->write(implode("\r\n", (new DisplayListRenderer(new TerminalTextMeasurer(), $media))->render($list, 8, 4)));

        return $screen;
    }
}
