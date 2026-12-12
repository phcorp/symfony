<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Internal;

use Symfony\Component\Tui\Render\RendererDecoratorInterface;
use Symfony\Component\Tui\Render\RendererInterface;

/**
 * Finds a renderer through the decorators of the renderer of a TUI.
 *
 * @experimental
 *
 * @internal
 */
final class RendererChain
{
    /**
     * The first renderer of a class, the given one or one it decorates, however deep; null without one, or when the
     * decorators decorate one another in a cycle.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return (RendererInterface&T)|null
     */
    public static function find(?RendererInterface $renderer, string $class): ?RendererInterface
    {
        $visited = [];
        while (null !== $renderer && !$renderer instanceof $class) {
            if (!$renderer instanceof RendererDecoratorInterface || isset($visited[$id = spl_object_id($renderer)])) {
                return null;
            }
            $visited[$id] = true;
            $renderer = $renderer->getDecoratedRenderer();
        }

        return $renderer;
    }
}
