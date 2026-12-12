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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DocumentRenderReuseTest extends TestCase
{
    public function testNaturalAndFilledPaintShareTheSameDocumentViewportAndResult()
    {
        [$view, $tui] = self::mount('Before');
        try {
            $widget = $view->getRoot();
            $naturalContext = new RenderContext(20, 10);
            $filledContext = new RenderContext(20, 10, null, $naturalContext->getFontRegistry(), true);
            $natural = $widget->render($naturalContext);
            $first = $view->getSession()->render();
            $filled = $widget->render($filledContext);
            self::assertCount(1, $natural);
            self::assertCount(10, $filled);
            self::assertSame($natural, \array_slice($filled, 0, 1));
            self::assertSame($first, $view->getSession()->render());
            self::assertSame($first->getDisplayList(), $view->getSession()->render()->getDisplayList());
            self::assertSame($natural, $widget->render($naturalContext));
            self::assertSame($filled, $widget->render($filledContext));
            self::assertSame($first, $view->getSession()->render());
            self::assertSame(160.0, $view->getSession()->getContext()->height);
        } finally {
            $tui->stop();
        }
    }

    public function testMountedNativeRenderingReusesUnchangedDocumentsAndInvalidatesTextAndStyle()
    {
        [$view, $tui] = self::mount('Before');
        try {
            $widget = $view->getRoot();
            $context = new RenderContext(20, 10);
            $host = $widget->getContext();
            self::assertNotNull($host);
            $before = $host->renderWidget($widget, $context);
            $first = $view->getSession()->render();
            self::assertSame($before, $host->renderWidget($widget, $context));
            self::assertSame($first, $view->getSession()->render());
            $body = $view->getDocument()->body;
            $body->textContent = 'After';
            $view->getSession()->invalidate();
            $after = $host->renderWidget($widget, $context);
            $changed = $view->getSession()->render();
            self::assertStringContainsString('After', AnsiUtils::stripAnsiCodes($after[0]));
            self::assertNotSame($first, $changed);
            self::assertSame($after, $host->renderWidget($widget, $context));
            self::assertSame($changed, $view->getSession()->render());
            $body->setAttribute('style', 'padding:1lh 1ch');
            $view->getSession()->invalidate();
            $padded = $host->renderWidget($widget, $context);
            self::assertCount(3, $padded);
            self::assertStringStartsWith(' After', AnsiUtils::stripAnsiCodes($padded[1]));
            self::assertNotSame($changed, $view->getSession()->render());
            self::assertSame($body, $view->getDocument()->body);
            self::assertSame($padded, $host->renderWidget($widget, $context));
        } finally {
            $tui->stop();
        }
    }

    public function testNativeOuterPaddingInvalidatesTheMountedBuffer()
    {
        [$view, $tui] = self::mount('Before');
        try {
            $widget = $view->getRoot();
            $context = new RenderContext(20, 10);
            $host = $widget->getContext();
            $host->renderWidget($widget, $context);
            $view->getDocument()->body->textContent = 'After';
            $view->getSession()->invalidate();
            $before = $host->renderWidget($widget, $context);
            $first = $view->getSession()->render();
            $widget->setStyle(new \Symfony\Component\Tui\Style\Style()->withPadding(new \Symfony\Component\Tui\Style\Padding(1, 1, 1, 1)));
            $padded = $host->renderWidget($widget, $context);
            self::assertNotSame($before, $padded);
            self::assertCount(3, $padded);
            self::assertStringStartsWith(' After', AnsiUtils::stripAnsiCodes($padded[1]));
            $changed = $view->getSession()->render();
            self::assertNotSame($first, $changed);
            self::assertSame($padded, $host->renderWidget($widget, $context));
            self::assertSame($changed, $view->getSession()->render());
        } finally {
            $tui->stop();
        }
    }

    public function testAllocationHeightsAreActualDocumentViewportsRatherThanAnIndependentRowCap()
    {
        [$view, $tui] = self::mount('<span id="text" style="display:block;height:100vh">Before</span>');
        try {
            $widget = $view->getRoot();
            $context = new RenderContext(20, 10);
            $registry = $context->getFontRegistry();
            $natural = $widget->render($context);
            $first = $view->getSession()->render();
            self::assertCount(10, $natural);
            foreach ([4, 6] as $rows) {
                $allocation = new RenderContext(20, $rows, null, $registry, true);
                $lines = $widget->render($allocation);
                $result = $view->getSession()->render();
                self::assertCount($rows, $lines);
                self::assertSame($rows * 16.0, $result->getBounds($view->getById('text'))[0]->height);
                self::assertNotSame($first, $result);
                self::assertSame($lines, $widget->render($allocation));
                self::assertSame($result, $view->getSession()->render());
            }
            self::assertSame($natural, $widget->render($context));
            self::assertSame(160.0, $view->getSession()->render()->getBounds($view->getById('text'))[0]->height);
        } finally {
            $tui->stop();
        }
    }

    private static function mount(string $html): array
    {
        $tui = new Tui(null, new VirtualTerminal(20, 10), null, null, new Renderer());
        $tui->start();
        $view = new HtmlBuilder()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(20, 10));
        $view->mount($tui);
        $tui->setFocus(null);

        return [$view, $tui];
    }
}
