<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Mapper;

use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * Maps a widget to a node with controls that stand for no widget, like the
 * fields of an HTML document: the children it gives with a key.
 *
 * @experimental
 */
interface ChildControlsMapperInterface extends WidgetMapperInterface
{
    /**
     * Applies what the user did on one of these controls.
     */
    public function handleChild(AbstractWidget $widget, string $key, HostEvent $event): void;

    /**
     * The key of the control that has the focus of the widget, or null when the widget has it.
     */
    public function getFocusedChild(AbstractWidget $widget): ?string;
}
