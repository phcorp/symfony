<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Exception\LogicException;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;

final class RendererSelectionTest extends TestCase
{
    public function testSelectionReachesWidgetsAttachedBeforeIt()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $widget = new TextWidget('native');
        $tui->add($widget);
        $renderer = new Renderer();
        $tui->setRenderer($renderer);
        $this->assertSame($renderer, $widget->getContext()->getRenderer());
        $tui->start();
        try {
            $tui->processRender();
            $this->assertNotNull($tui->getWidgetRect($widget));
        } finally {
            $tui->stop();
        }
    }

    public function testSelectionPreservesTheScrollOffset()
    {
        $tui = new Tui(null, $terminal = new VirtualTerminal(12, 2));
        foreach (['first', 'second', 'third', 'fourth'] as $label) {
            $tui->add(new TextWidget($label));
        }
        $tui->setScrollOffset(2);
        $tui->setRenderer(new Renderer());
        $tui->start();
        try {
            $tui->processRender();
            $this->assertStringContainsString("first\r\nsecond", $terminal->getOutput());
            $this->assertStringNotContainsString('third', $terminal->getOutput());
        } finally {
            $tui->stop();
        }
    }

    public function testSelectionCannotChangeAfterStartingOrStopping()
    {
        $tui = new Tui(null, new VirtualTerminal(20, 5));
        $tui->start();
        $tui->stop();
        $this->expectException(LogicException::class);
        $tui->setRenderer(new Renderer());
    }

    public function testAStyleSheetAddedBetweenFramesChangesTheStylesResolvedBefore()
    {
        $renderer = new Renderer();
        $text = new TextWidget('x');
        $text->addStyleClass('on');
        $this->assertNull($renderer->resolveStyle($text)->getBold());

        $renderer->addStyleSheet(new StyleSheet(['.on' => new Style(null, null, null, null, true)]));

        $this->assertTrue($renderer->resolveStyle($text)->getBold());
    }

    public function testNativeContainersAndCustomWidgetsKeepTheirContracts()
    {
        $widget = new class extends AbstractWidget {
            public ?RenderContext $received = null;

            public function render(RenderContext $context): array
            {
                $this->received = $context;

                return ['native'];
            }
        };
        $container = new ContainerWidget();
        $container->add($widget);
        $widget->setStyle(new Style(null, null, null, 'red'));
        $renderer = new Renderer();
        $lines = $renderer->renderFrame($container, 20, 5);
        $this->assertStringContainsString('native', implode('', $lines->toArray()));
        $this->assertInstanceOf(RenderContext::class, $widget->received);
        $this->assertInstanceOf(Style::class, $widget->received->getStyle());
        $this->assertNotNull($renderer->getWidgetRect($widget));
    }

    public function testNativeThemesSurviveRendererSelection()
    {
        $widget = new TextWidget('native');
        $sheet = new StyleSheet([TextWidget::class => new Style(null, null, null, null, true)]);
        $tui = new Tui($sheet, new VirtualTerminal(20, 5));
        $tui->add($widget);
        $renderer = new Renderer();
        $tui->setRenderer($renderer);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertTrue($renderer->resolveStyle($widget)->getBold());
        } finally {
            $tui->stop();
        }
    }
}
