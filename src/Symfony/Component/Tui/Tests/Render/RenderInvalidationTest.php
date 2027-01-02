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
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\TextWidget;

final class RenderInvalidationTest extends TestCase
{
    public function testMutationDuringRenderingDoesNotBecomeACachedParentSubtree()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $parent = new class extends ContainerWidget {
            public int $preparations = 0;

            public function beforeRender(): void
            {
                ++$this->preparations;
            }
        };
        $child = new class('first') extends TextWidget {
            public bool $change = false;

            public function render(RenderContext $context): array
            {
                $lines = parent::render($context);
                if ($this->change) {
                    $this->change = false;
                    $this->setText('second');
                    $this->getContext()->requestRender();
                }

                return $lines;
            }
        };
        $parent->add($child);
        $tui->add($parent);
        $screen = new ScreenBuffer(20, 4);
        $tui->start();
        try {
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertStringContainsString('first', $screen->getScreen());
            $child->change = true;
            $child->invalidate();
            $tui->requestRender();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $preparations = $parent->preparations;
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertStringContainsString('second', $screen->getScreen());
            self::assertGreaterThan($preparations, $parent->preparations);
            $preparations = $parent->preparations;
            $tui->processRender();
            self::assertSame($preparations, $parent->preparations);
            self::assertSame('', $terminal->consumeOutput());
        } finally {
            $tui->stop();
        }
    }

    public function testBeforeRenderChangesStillPopulateTheOrdinaryCache()
    {
        $widget = new class('first') extends TextWidget {
            public int $renders = 0;
            public int $preparations = 0;
            public ?string $nextText = null;

            public function beforeRender(): void
            {
                ++$this->preparations;
                if (null !== $this->nextText) {
                    $this->setText($this->nextText);
                    $this->nextText = null;
                }
            }

            public function render(RenderContext $context): array
            {
                ++$this->renders;

                return parent::render($context);
            }
        };
        $renderer = new Renderer();
        $context = new RenderContext(20, 4);
        $first = $renderer->renderWidgetLines($widget, $context);
        self::assertSame($first, $renderer->renderWidgetLines($widget, $context));
        self::assertSame(1, $widget->renders);
        $widget->nextText = 'second';
        $second = $renderer->renderWidgetLines($widget, $context);
        self::assertStringContainsString('second', AnsiUtils::stripAnsiCodes(implode('', $second->toArray())));
        self::assertSame($second, $renderer->renderWidgetLines($widget, $context));
        self::assertSame(2, $widget->renders);
        self::assertSame(4, $widget->preparations);
    }

    public function testStyleResolutionInvalidationDoesNotCacheATransientHiddenResult()
    {
        $styles = new class extends \Symfony\Component\Tui\Style\StyleSheet {
            private bool $hiddenOnce = true;

            public function resolve(\Symfony\Component\Tui\Widget\AbstractWidget $widget, ?int $columns = null): \Symfony\Component\Tui\Style\Style
            {
                if ($this->hiddenOnce) {
                    $this->hiddenOnce = false;
                    $widget->invalidate();

                    return (new \Symfony\Component\Tui\Style\Style())->withHidden();
                }

                return parent::resolve($widget, $columns);
            }
        };
        $widget = new TextWidget('visible');
        $renderer = new Renderer($styles);
        $context = new RenderContext(20, 4);
        self::assertSame([], $renderer->renderWidgetLines($widget, $context)->toArray());
        $visible = $renderer->renderWidgetLines($widget, $context);
        self::assertStringContainsString('visible', AnsiUtils::stripAnsiCodes(implode('', $visible->toArray())));
        self::assertSame($visible, $renderer->renderWidgetLines($widget, $context));
    }
}
