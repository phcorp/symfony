<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Session;

use Symfony\Component\HtmlRenderer\Html\EmbeddedDocumentBudget;
use Symfony\Component\HtmlRenderer\RenderSession;

/** @internal */
final class EmbeddedLink
{
    public function __construct(public readonly EmbeddedDocumentBudget $budget, public readonly int $depth = 0, public readonly ?RenderSession $owner = null, public readonly ?\Dom\Element $host = null, public readonly ?object $reservation = null)
    {
    }

    public static function root(int $maxBytes): self
    {
        return new self(new EmbeddedDocumentBudget($maxBytes));
    }

    public function child(RenderSession $owner, \Dom\Element $host, object $reservation): self
    {
        return new self($this->budget, $this->depth + 1, $owner, $host, $reservation);
    }

    public function detached(): self
    {
        return new self($this->budget, $this->depth);
    }
}
