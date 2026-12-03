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

use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Exception\LengthException;
use Symfony\Component\HtmlRenderer\Html\IdAttributes;
use Symfony\Component\HtmlRenderer\Html\SelectMarkup;
use Symfony\Component\HtmlRenderer\Resource\ResourceCollection;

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
            if ($sourceBytes > $this->maxBytes) {
                throw new LengthException('The document exceeds the configured size limit.');
            }
            [$html, $tag] = SelectMarkup::prepare($document);
            $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
            if (null !== $tag) {
                $selectMarkup = new SelectMarkup($this->maxBytes);
                $selectMarkup->restore($document, $tag);
            }
            $overhead = max(0, \strlen($document->saveHtml()) - $sourceBytes);
            $serializedLimit = $this->maxBytes > \PHP_INT_MAX - $overhead ? \PHP_INT_MAX : $this->maxBytes + $overhead;
        } elseif (\strlen($document->saveHtml()) > $serializedLimit) {
            throw new LengthException('The document exceeds the configured size limit.');
        }

        if (null !== $root = $document->documentElement) {
            IdAttributes::mark($root);
        }

        return new RenderSession($document, $context, $serializedLimit, $this->maxBytes, $selectMarkup);
    }

    /** @internal */
    public static function compute(\Dom\HTMLDocument $document, RenderingContext $context, array $states, ?Timeline $timeline = null, float $time = 0, ?ResourceCollection $resources = null, ?StyleResolver $resolver = null, ?\Closure $embedded = null, ?array $view = null): RenderingResult
    {
        return (new RenderingFrame())->compute($document, $context, $states, $timeline, $time, $resources, $resolver, $embedded, $view);
    }
}
