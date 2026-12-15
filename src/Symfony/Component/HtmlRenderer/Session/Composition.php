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

use Symfony\Component\HtmlRenderer\Html\ComposedTree;
use Symfony\Component\HtmlRenderer\Html\SelectMarkup;
use Symfony\Component\HtmlRenderer\Html\ShadowRoots;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;

/** @internal */
final class Composition
{
    private ?ShadowRoots $roots = null;
    private ?array $view = null;
    private ?string $sourceRevision = null;
    private ?string $revision = null;
    private ?array $sourceNodes = null;
    private int $sourceIdentityRevision = 0;

    /**
     * @param \Closure(\Dom\Document): void $releaseDocument
     */
    public function __construct(private readonly \Dom\HTMLDocument $document, private readonly ComposedTree $tree, private readonly \Closure $releaseDocument, private readonly int $maxTextBytes, private readonly ?SelectMarkup $selectMarkup = null)
    {
    }

    public function view(): ?array
    {
        return $this->view;
    }

    public function roots(): ?ShadowRoots
    {
        return $this->roots;
    }

    /** @return list<\Dom\Document|\Dom\DocumentFragment> */
    public function sourceRoots(): array
    {
        $roots = [$this->document];
        if (null !== $this->view) {
            foreach ($this->view['roots'] as $host) {
                $roots[] = $this->view['roots'][$host];
            }
        }

        return $roots;
    }

    /** @return array{revision: string, view: ?array} */
    public function refreshDocument(): array
    {
        return $this->refresh($this->sourceRevision($this->document->saveHtml()));
    }

    /** @return array{revision: string, view: ?array} */
    public function refresh(string $sourceRevision): array
    {
        if (null === $this->roots) {
            if ($this->sourceRevision === $sourceRevision || null === $this->document->querySelector('template[shadowrootmode]')) {
                $this->sourceRevision = $sourceRevision;

                return ['revision' => $sourceRevision, 'view' => $this->view];
            }
            $this->roots = new ShadowRoots($this->maxTextBytes, $this->selectMarkup);
        }
        $revision = hash('xxh128', $sourceRevision."\0".$this->roots->getFingerprint());
        if ($revision !== $this->revision) {
            $view = $this->roots->createView($this->document);
            if (null !== $this->view) {
                ($this->releaseDocument)($this->view['document']);
            }
            $this->view = $view['depths'] ? $view : null;
            $this->tree->setParents($this->view['parents'] ?? null);
            $this->revision = hash('xxh128', $sourceRevision."\0".$view['fingerprint']);
            if (null === $this->view) {
                $this->roots = null;
                $this->revision = null;
            }
        }
        $this->sourceRevision = $sourceRevision;

        return ['revision' => $this->revision ?? $sourceRevision, 'view' => $this->view];
    }

    public function sourceRevision(string $serialized): string
    {
        $nodes = [];
        foreach ((new \Dom\XPath($this->document))->query('descendant::node()', $this->document) as $node) {
            if ($node instanceof \Dom\Element || $node instanceof \Dom\CharacterData) {
                $nodes[] = $node;
            }
            if ($node instanceof \Dom\Element) {
                foreach ($node->attributes as $attribute) {
                    $nodes[] = $attribute;
                }
            }
        }
        if (null !== $this->sourceNodes && $this->sourceNodes !== $nodes) {
            ++$this->sourceIdentityRevision;
        }
        $this->sourceNodes = $nodes;
        $revision = hash('xxh128', $serialized."\0".$this->sourceIdentityRevision);
        $base = UrlResolver::baseOf($this->document);

        return '' === $base || 'about:blank' === $base ? $revision : hash('xxh128', $revision."\0".$base);
    }

    /** @return iterable<\Dom\Element> */
    public function elements(string $selector): iterable
    {
        if (null === $this->view) {
            return $this->document->querySelectorAll($selector);
        }
        $elements = [];
        foreach ($this->view['document']->querySelectorAll($selector) as $element) {
            $elements[] = $this->view['owners'][$element];
        }

        return $elements;
    }

    /**
     * Forgets the elements of the storage that are no longer in the composed tree.
     *
     * @template V
     *
     * @param \SplObjectStorage<\Dom\Element, V> $storage
     */
    public function pruneDetached(\SplObjectStorage $storage): void
    {
        $detached = [];
        foreach ($storage as $element) {
            if (!$this->containsElement($element)) {
                $detached[] = $element;
            }
        }
        foreach ($detached as $element) {
            unset($storage[$element]);
        }
    }

    public function containsElement(\Dom\Element $element): bool
    {
        if ($element->ownerDocument !== $this->document) {
            return false;
        }
        if (null === $this->view) {
            return $element->isConnected;
        }
        if (!$this->roots->isActiveNode($element, $this->document)) {
            return false;
        }
        $view = $this->view;
        if (!isset($view['mirrors'][$element])) {
            $view = $this->refreshDocument()['view'];
        }

        return null === $view ? $element->isConnected : isset($view['mirrors'][$element]);
    }

    public function ownsSourceNode(\Dom\Node $node): bool
    {
        return $node->ownerDocument === $this->document && ($node->isConnected || ($this->roots?->isActiveNode($node, $this->document) ?? false));
    }
}
