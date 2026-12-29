<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer;

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Html\DocumentSize;
use Symfony\Component\HtmlRenderer\Html\IdAttributes;
use Symfony\Component\HtmlRenderer\Html\SelectMarkup;

/**
 * @experimental
 */
final class HtmlRenderer
{
    public function __construct(private readonly int $maxBytes = 4194304)
    {
        if ($maxBytes <= 0) {
            throw new InvalidArgumentException('The document size limit must be positive.');
        }
    }

    public function render(string|\Dom\HTMLDocument $document, RenderingContext $context): RenderingResult
    {
        return $this->createSession($document, $context)->renderOnce();
    }

    public function createSession(string|\Dom\HTMLDocument $document, RenderingContext $context): RenderSession
    {
        $serializedLimit = $this->maxBytes;
        $selectMarkup = null;
        if (\is_string($document)) {
            $sourceBytes = \strlen($document);
            DocumentSize::assert($sourceBytes, $this->maxBytes);
            [$html, $tag] = SelectMarkup::prepare($document);
            $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
            if (null !== $tag) {
                $selectMarkup = new SelectMarkup($this->maxBytes);
                $selectMarkup->restore($document, $tag);
            }
            $serializedBytes = \strlen($document->saveHtml());
            $serializedLimit = DocumentSize::parsedLimit($this->maxBytes, $sourceBytes, $serializedBytes);
            DocumentSize::assert($serializedBytes, $serializedLimit);
        } else {
            DocumentSize::serialize($document, $serializedLimit);
        }

        if (null !== $root = $document->documentElement) {
            IdAttributes::mark($root);
        }

        return new RenderSession($document, $context, $serializedLimit, $this->maxBytes, $selectMarkup);
    }
}
