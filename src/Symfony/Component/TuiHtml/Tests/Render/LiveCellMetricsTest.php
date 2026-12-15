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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class LiveCellMetricsTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testDeviceChangesRebindViewportResolutionPointerAndWheelCoordinates(Density $density)
    {
        $view = new HtmlBuilder()->build('<style>*{margin:0}#space{height:2}button{display:block;padding:0;border:0;width:8ch;height:1}#scroll{height:2;width:8ch;overflow:auto}#content{height:10}@media(resolution:2dppx){#space{--resolution:two}}</style><div id="space"></div><button id="button">Go</button><div id="scroll"><div id="content">Scroll</div></div>');
        $root = $view->getRoot();
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $session = $view->getSession();
        $button = $view->getById('button');
        $scroller = $view->getById('scroll');
        $clicks = [];
        $session->on('click', static function (DocumentEvent $event) use (&$clicks): void { $clicks[] = $event->target; });
        $tui = new Tui(null, new VirtualTerminal(30, 8));
        $view->mount($tui);
        try {
            $tui->start();
            $previous = null;
            foreach ([[8, 16], [8, 32], [16, 32], [8, 16]] as [$width, $height]) {
                $root->setMediaContext((new MediaContext(30, 8))->withDensity($density)->withCellSize(new CellSize($width, $height)));
                $tui->processRender();
                $context = $session->getContext();
                self::assertNotSame($previous, $context);
                self::assertSame([(float) (30 * $width), (float) (8 * $height)], [$context->width, $context->height]);
                self::assertInstanceOf(TerminalTextMeasurer::class, $context->textMeasurer);
                self::assertSame([(float) $width, (float) $height], [$context->textMeasurer->cellWidth, $context->textMeasurer->cellHeight]);
                self::assertSame((float) ($height / 16), $context->mediaFeatures['resolution']);
                self::assertSame(['value' => $density->value], $context->mediaFeatures['tui-density']);
                self::assertSame(32 === $height ? 'two' : null, $session->render()->getComputedStyle($view->getById('space'))['--resolution'] ?? null);
                $root->handlePointerGesture('down', 2, 2);
                $root->handlePointerGesture('up', 2, 2);
                self::assertNotEmpty($clicks);
                self::assertSame($button, $clicks[array_key_last($clicks)], json_encode([$width, $height, $clicks[array_key_last($clicks)]->localName, $clicks[array_key_last($clicks)]->getAttribute('id'), $session->render()->getBounds($button)]));
                self::assertSame($button, $session->getFocusedElement());
                self::assertSame($root, $tui->getFocus());
                $session->scroll($scroller, 0, 0);
                self::assertTrue($root->scrollAt(3, 2, 1));
                self::assertSame([0.0, (float) $height], $session->getScroll($scroller));
                self::assertSame($source, $document->saveHtml());
                $previous = $context;
            }
            self::assertCount(4, $clicks);
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    #[DataProvider('provideDensities')]
    public function testRemovingReportedSizeRestoresTheCallerProviderWithoutMutatingIt(Density $density)
    {
        $metrics = new TerminalTextMeasurer(12, 24, true);
        $view = new HtmlBuilder(null, new \Symfony\Component\HtmlRenderer\HtmlRenderer(), $metrics)->build('<p>One</p>');
        $root = $view->getRoot();
        $render = new RenderContext(20, 5);
        foreach ([null, new CellSize(8, 32), null] as $cell) {
            $root->setMediaContext((new MediaContext(20, 5))->withDensity($density)->withCellSize($cell))->render($render);
            $context = $view->getSession()->getContext();
            self::assertSame([20.0 * ($cell->width ?? 12), 5.0 * ($cell->height ?? 24)], [$context->width, $context->height]);
            self::assertSame([12.0, 24.0, true], [$metrics->cellWidth, $metrics->cellHeight, $metrics->textSizing]);
        }
    }

    #[DataProvider('provideDensities')]
    public function testDefaultBuilderKeepsItsCellPolicyBeforeTheFirstNativeFrame(Density $density)
    {
        $view = new HtmlBuilder()->build('<div id="box" style="width:1;height:1"></div>');
        $view->getRoot()->setDensity($density);
        $session = $view->getSession();
        $element = $view->getById('box');
        $source = $view->getDocument()->saveHtml();
        $before = $session->render()->getBounds($element)[0];
        self::assertSame([8.0, 16.0], [$before->width, $before->height]);
        $view->getRoot()->render(new RenderContext(20, 5));
        $after = $session->render()->getBounds($element)[0];
        self::assertSame([8.0, 16.0], [$after->width, $after->height]);
        self::assertSame($element, $view->getById('box'));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('provideDensities')]
    public function testCallerSuppliedTerminalLayoutMetricsRemainCallerOwned(Density $density)
    {
        $layout = new \Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics(new TerminalTextMeasurer(12, 24));
        $context = new \Symfony\Component\HtmlRenderer\RenderingContext(160, 80, null, null, $layout);
        $view = new HtmlBuilder($context)->build('<div id="box" style="width:1;height:1"></div>');
        foreach ([null, new CellSize(8, 32), null] as $cell) {
            $view->getRoot()->setMediaContext((new MediaContext(20, 5))->withDensity($density)->withCellSize($cell))->render(new RenderContext(20, 5));
            self::assertSame($layout, $view->getSession()->getContext()->layoutMetrics);
            $bounds = $view->getSession()->render()->getBounds($view->getById('box'))[0];
            self::assertSame([12.0, 24.0], [$bounds->width, $bounds->height]);
        }
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }
}
