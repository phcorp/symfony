<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Tests\Fixtures;

use Symfony\Component\Tui\Render\LineBufferInterface;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Render\WidgetRect;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;

/**
 * A renderer that draws with another one.
 */
class WrappingRenderer implements RendererInterface
{
    public function __construct(
        protected readonly RendererInterface $inner,
    ) {
    }

    public function addStyleSheet(StyleSheet $styleSheet): void
    {
        $this->inner->addStyleSheet($styleSheet);
    }

    public function resolveElement(AbstractWidget $widget, string $element): Style
    {
        return $this->inner->resolveElement($widget, $element);
    }

    public function removeWidgetRect(AbstractWidget $widget): void
    {
        $this->inner->removeWidgetRect($widget);
    }

    public function resolveStyle(AbstractWidget $widget): Style
    {
        return $this->inner->resolveStyle($widget);
    }

    public function getWidgetRect(AbstractWidget $widget): ?WidgetRect
    {
        return $this->inner->getWidgetRect($widget);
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
}
