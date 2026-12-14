<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Event;

use Symfony\Component\Gui\Html\HtmlWidget;
use Symfony\Component\Tui\Event\AbstractEvent;

/**
 * Dispatched when the user follows a link of an HTML document to somewhere
 * else than a part of it.
 *
 * Nothing opens by itself: a listener shows another document, or gives the
 * link to the browser of the user.
 *
 * @experimental
 */
final class LinkEvent extends AbstractEvent
{
    public function __construct(
        HtmlWidget $target,
        private readonly string $href,
        private readonly \Dom\Element $element,
    ) {
        parent::__construct($target);
    }

    /**
     * Where the link goes, resolved against the base URL of the document.
     */
    public function getHref(): string
    {
        return $this->href;
    }

    public function getElement(): \Dom\Element
    {
        return $this->element;
    }
}
