<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Html;

use Symfony\Component\Gui\Mapper\ChildControlsMapperInterface;
use Symfony\Component\Gui\Mapper\HostEvent;
use Symfony\Component\Gui\Mapper\MapContext;
use Symfony\Component\Gui\Mapper\Node;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * Draws HTML documents on a surface, with native controls over it.
 *
 * @internal
 */
final class SurfaceMapper implements ChildControlsMapperInterface
{
    public const KIND = 'surface';
    /** The keys the surface and its controls send rather than use: the document orders the focus */
    private const KEYS = ['tab', 'shift+tab'];

    public function __construct(
        private readonly SurfaceHost $host,
    ) {
    }

    public function supports(AbstractWidget $widget): bool
    {
        return $widget instanceof HtmlWidget;
    }

    public function map(AbstractWidget $widget, MapContext $context): Node
    {
        \assert($widget instanceof HtmlWidget);
        $this->host->checkSurface();
        [$ops, $controls] = $widget->draw($this->host);

        return new Node(self::KIND, array_intersect_key($context->getCommonProps($widget), ['hidden' => true, 'disabled' => true, 'label' => true]) + [
            'grow' => $context->getStyle($widget)->getFlex() ?: 1,
            'focusable' => true,
            'keys' => self::KEYS,
            'ops' => $ops,
        ], $controls);
    }

    public function handle(AbstractWidget $widget, HostEvent $event): void
    {
        if ('focus' === $event->name) {
            \assert($widget instanceof HtmlWidget);
            $widget->keepFocus();
        }
    }

    public function handleChild(AbstractWidget $widget, string $key, HostEvent $event): void
    {
        \assert($widget instanceof HtmlWidget);
        $widget->handleControl($key, $event);
    }

    public function getFocusedChild(AbstractWidget $widget): ?string
    {
        \assert($widget instanceof HtmlWidget);

        return $widget->getFocusedControl();
    }
}
