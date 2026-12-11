<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Focus;

use Symfony\Component\Tui\Render\RendererInterface;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * The focus policy of a renderer: its own when it implements
 * FocusPolicyInterface, else what Tui does without one, refusing the widgets
 * hidden by their style or by the style of a parent.
 *
 * A renderer decorating another one keeps its focus policy with it.
 *
 * @experimental
 */
final class RendererFocusPolicy implements FocusPolicyInterface
{
    public function __construct(
        private readonly RendererInterface $renderer,
    ) {
    }

    public function allowsFocus(AbstractWidget $widget): bool
    {
        return self::allows($this->renderer, $widget);
    }

    /**
     * What the focus policy of the renderer says about the widget.
     */
    public static function allows(RendererInterface $renderer, AbstractWidget $widget): bool
    {
        if ($renderer instanceof FocusPolicyInterface) {
            return $renderer->allowsFocus($widget);
        }
        for ($current = $widget; null !== $current; $current = $current->getParent()) {
            if ($renderer->resolveStyle($current)->getHidden()) {
                return false;
            }
        }

        return true;
    }

    public function orderFocusCycle(array $widgets): array
    {
        return $this->renderer instanceof FocusPolicyInterface ? $this->renderer->orderFocusCycle($widgets) : $widgets;
    }
}
