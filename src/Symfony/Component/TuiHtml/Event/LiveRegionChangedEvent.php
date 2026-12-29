<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Event;

use Symfony\Component\Tui\Event\AbstractEvent;
use Symfony\Component\Tui\Widget\AbstractWidget;

/**
 * A logical live-region text change observed while rendering a mounted document.
 *
 * Applications can log or speak these notifications; terminals have no general accessibility protocol.
 *
 * @experimental
 */
class LiveRegionChangedEvent extends AbstractEvent
{
    /** @param 'polite'|'assertive' $politeness */
    public function __construct(AbstractWidget $target, private readonly string $previousText, private readonly string $text, private readonly string $politeness = 'polite', private readonly ?\Dom\Element $element = null)
    {
        parent::__construct($target);
    }

    public function getPreviousText(): string
    {
        return $this->previousText;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function getPoliteness(): string
    {
        return $this->politeness;
    }

    public function isAssertive(): bool
    {
        return 'assertive' === $this->politeness;
    }

    public function getElement(): ?\Dom\Element
    {
        return $this->element;
    }
}
