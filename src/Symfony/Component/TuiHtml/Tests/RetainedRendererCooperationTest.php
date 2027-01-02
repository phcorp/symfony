<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer as NativeRenderer;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Render\WidgetRect;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedRendererCooperationTest extends TestCase
{
    public function testOriginalCaretStylesStayInTheDocumentThroughNativeDecorators()
    {
        foreach ([\Symfony\Component\TuiHtml\Style\Density::Regular, \Symfony\Component\TuiHtml\Style\Density::Condensed] as $density) {
            foreach (['plain', 'decorated', 'nested'] as $mode) {
                $inner = new NativeRenderer();
                $renderer = match ($mode) {
                    'plain' => $inner,
                    'decorated' => new RetainedDecoratingRenderer($inner),
                    'nested' => new RetainedDecoratingRenderer(new RetainedDecoratingRenderer($inner)),
                };
                $tui = new Tui(null, new VirtualTerminal(20, 5), null, null, $renderer);
                $view = (new HtmlBuilder())->build('<style>p { caret-color: #123456 }</style><p id="text">Hello</p>');
                $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
                $owner = $view->getById('text');
                $source = $view->getDocument()->saveHtml();
                $view->mount($tui);
                try {
                    $tui->start();
                    $tui->processRender();
                    $this->assertSame($renderer, $tui->getRenderer());
                    $this->assertNotNull($renderer->getWidgetRect($view->getRoot()));
                    $this->assertSame('#123456', $view->getSession()->render()->getComputedStyle($owner)['caret-color']);
                    $this->assertSame($owner, $view->getById('text'));
                    $this->assertSame($source, $view->getDocument()->saveHtml());
                } finally {
                    $view->unmount();
                    $tui->stop();
                }
            }
        }
    }

    public function testOriginalPointerCoordinatesFollowTheDecoratedFrameOffset()
    {
        foreach ([\Symfony\Component\TuiHtml\Style\Density::Regular, \Symfony\Component\TuiHtml\Style\Density::Condensed] as $density) {
            $tui = new Tui(null, new VirtualTerminal(30, 5), null, null, new RetainedDecoratingRenderer(new NativeRenderer(), [2, 3]));
            $view = Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build('<p id="p">Go <a href="#end">down</a> <a href="/x">x</a></p><div style="height: 10"></div><p id="end">End</p>');
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $view->mount($tui);
            try {
                $tui->start();
                $tui->processRender();
                $link = $view->querySelector('a');
                $this->assertNotNull($link);
                $rect = $tui->getWidgetRect($view->getRoot());
                $this->assertNotNull($rect);
                $point = $rect->toRelative(2, 7);
                $this->assertSame(['row' => 0, 'col' => 4], $point);
                $this->assertSame($link, $view->getRoot()->handlePointerAt($point['row'], $point['col']));
                $this->assertNull($view->getCursorAt(2, 7));
                $tui->processRender();
                $this->assertSame('pointer', $view->getCursorAt(2, 7));
                $this->assertSame('#end', $view->getHrefAt(2, 7));
                $view->getRoot()->handlePointerAt($point['row'], $point['col'], true);
                $this->assertSame($view->getById('end'), $view->getSession()->getTarget());
            } finally {
                $view->unmount();
                $tui->stop();
            }
        }
    }

    public function testOriginalUnstartedViewCanNavigateAfterRendererReplacement()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $view = (new HtmlBuilder())->build('<p id="text">x</p>')->mount($tui);
        $tui->setRenderer(new NativeRenderer());
        try {
            $view->getRoot()->handlePointerAt(0, 0, true);
            $this->assertTrue($view->getSession()->navigate('text'));
            $this->assertSame($view->getById('text'), $view->getSession()->getTarget());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}

/**
 * A renderer of its own, which draws with another one.
 */
final class RetainedDecoratingRenderer implements RendererInterface
{
    /**
     * @param array{int, int} $offset Where it draws the frame of the renderer it decorates, like a window showing it lower
     */
    public function __construct(private readonly RendererInterface $inner, private readonly array $offset = [0, 0])
    {
    }

    public function addStyleSheet(StyleSheet $styleSheet): void
    {
        $this->inner->addStyleSheet($styleSheet);
    }

    public function resolveElement(AbstractWidget $widget, string $element): Style
    {
        return $this->inner->resolveElement($widget, $element);
    }

    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        $rect = $this->inner->getWidgetRect($widget);

        return null === $rect ? null : new WidgetRect($rect->row + $this->offset[0], $rect->col + $this->offset[1], $rect->columns, $rect->rows);
    }

    public function removeWidgetRect(AbstractWidget $widget): void
    {
        $this->inner->removeWidgetRect($widget);
    }

    public function renderFrame(ContainerWidget $root, int $columns, int $rows): LineBufferInterface
    {
        return $this->inner->renderFrame($root, $columns, $rows);
    }

    public function renderUnplacedWidgetLines(AbstractWidget $widget, RenderContext $context): LineBufferInterface
    {
        return $this->inner->renderUnplacedWidgetLines($widget, $context);
    }

    public function renderWidgetLinesAt(AbstractWidget $widget, RenderContext $context, int $row, int $column): LineBufferInterface
    {
        return $this->inner->renderWidgetLinesAt($widget, $context, $row, $column);
    }

    public function resolveStyle(AbstractWidget $widget): Style
    {
        return $this->inner->resolveStyle($widget);
    }
}
