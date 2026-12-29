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

use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;
use Symfony\Component\HtmlRenderer\Text\HighlightRanges;

/** @internal */
final class Navigation
{
    private array $highlights = [];
    /** @var list<array{string, list<\Dom\Text>}> */
    private array $textTargets = [];
    private bool $discoverTextSources = false;
    /** @var array<string, true> */
    private array $visited = [];
    private ?\Dom\Element $target = null;
    private ?\SplObjectStorage $targetOwners = null;
    private string $visitedBase = '';

    public function __construct(private readonly \Dom\HTMLDocument $document, private readonly Composition $composition)
    {
    }

    /** @param list<string>|null $texts */
    public function highlight(string $name, ?array $texts, bool $matchCase = false): void
    {
        $this->highlights = null === $texts ? HighlightRanges::register($this->highlights, $name, null) : HighlightRanges::register($this->highlights, $name, $texts, $matchCase);
    }

    public function target(): ?\Dom\Element
    {
        if (null !== $this->target && (!$this->composition->containsElement($this->target))) {
            $this->target = null;
        }

        return $this->target;
    }

    public function setTarget(?\Dom\Element $target): bool
    {
        if ($this->target === $target) {
            return false;
        }
        $this->target = $target;

        return true;
    }

    /** @param iterable<mixed> $hrefs */
    public function setVisited(iterable $hrefs): bool
    {
        $visited = [];
        foreach ($hrefs as $href) {
            if (!\is_string($href)) {
                throw new InvalidArgumentException('Visited links must be strings.');
            }
            if ('' !== $href = trim($href)) {
                $visited[$href] = true;
            }
        }
        if ($visited === $this->visited) {
            return false;
        }
        $this->visited = $visited;

        return true;
    }

    public function markVisited(string $href): bool
    {
        $href = trim($href);
        if ('' === $href || isset($this->visited[$href])) {
            return false;
        }
        $this->visited[$href] = true;

        return true;
    }

    /** @return list<string> */
    public function visitedLinks(): array
    {
        return \array_map('strval', array_keys($this->visited));
    }

    public function pruneTextTargets(): bool
    {
        $targets = array_values(array_filter($this->textTargets, fn (array $target): bool => array_all($target[1], fn (\Dom\Text $node): bool => $this->composition->ownsSourceNode($node))));
        if ($targets === $this->textTargets) {
            return false;
        }
        $this->textTargets = $targets;

        return true;
    }

    public function clearTextTargets(): bool
    {
        if (!$this->textTargets) {
            return false;
        }
        $this->textTargets = [];

        return true;
    }

    public function discoverTextSources(bool $discover): void
    {
        $this->discoverTextSources = $discover;
    }

    /**
     * @param list<array{\Dom\Element, string, list<array{\Dom\Text, string, int, int}>}> $sources
     * @param list<string>                                                                $patterns
     *
     * @return array{?\Dom\Element, ?array{\Dom\Text, string, int}, ?\Dom\Element}
     */
    public function findTextTargets(array $sources, array $patterns): array
    {
        $textTarget = null;
        $textStart = null;
        $textElement = null;
        foreach ($patterns as $pattern) {
            $first = null;
            foreach ($sources as [$owner, $source, $texts]) {
                if (!preg_match($pattern, $source, $match, \PREG_OFFSET_CAPTURE)) {
                    continue;
                }
                [$text, $offset] = $match[1];
                $nodes = [];
                $position = null;
                foreach ($texts as [$node, $raw, $start, $order]) {
                    if ($start < $offset + \strlen($text) && $start + \strlen($raw) > $offset) {
                        $nodes[] = $node;
                        $position ??= [$order, max(0, $offset - $start), $raw];
                    }
                }
                if ($nodes && (null === $first || $position < $first[0])) {
                    $first = [$position, $owner, $nodes];
                }
            }
            if (null !== $first) {
                $this->textTargets[] = [$pattern, $first[2]];
                if (null === $textTarget) {
                    $textTarget = $first[1];
                    $textStart = [$first[2][0], $first[0][2], $first[0][1]];
                    $view = $this->composition->view();
                    $common = $view['mirrors'][$first[2][0]] ?? $first[2][0];
                    foreach ($first[2] as $node) {
                        $mirror = $view['mirrors'][$node] ?? $node;
                        while (null !== $common && !$common->contains($mirror)) {
                            $common = $common->parentNode;
                        }
                    }
                    $textElement = null === $common ? null : ($view['owners'][$common] ?? $common);
                    if (null !== $textElement && !$textElement instanceof \Dom\Element) {
                        $textElement = $textElement->parentElement;
                    }
                }
            }
        }

        return [$textTarget, $textStart, $textElement];
    }

    public function beginFrame(): bool
    {
        $this->targetOwners = null;
        if ($this->textTargets) {
            $this->targetOwners = new \SplObjectStorage();
            foreach ($this->textTargets as [, $nodes]) {
                foreach ($nodes as $node) {
                    for ($owner = $node->parentElement; null !== $owner; $owner = $owner->parentElement) {
                        if (isset($this->targetOwners[$owner])) {
                            break;
                        }
                        $this->targetOwners[$owner] = true;
                    }
                }
            }
        }
        $this->visitedBase = $this->visited ? UrlResolver::baseOf($this->document) : '';

        return $this->highlights || $this->textTargets || $this->discoverTextSources || $this->visited || null !== $this->target;
    }

    public function contributeText(\Dom\Element $element, array &$state): void
    {
        if ($element === $this->document->documentElement && $this->highlights) {
            $state['highlights'] = $this->highlights;
        }
        if ($element === $this->document->documentElement && ($this->discoverTextSources || $this->textTargets)) {
            $state['collect-text-sources'] = true;
            $state['target-texts'] = $this->textTargets;
        }
        if (null !== $this->targetOwners && isset($this->targetOwners[$element])) {
            $state['active-pseudo-elements'][] = 'target-text';
        }
    }

    public function contributeLink(\Dom\Element $element, array &$state): void
    {
        if ($element === $this->target()) {
            $state[] = 'target';
        }
        if ($this->visited && \in_array($element->localName, ['a', 'area'], true)) {
            $href = trim($element->getAttribute('href') ?? '');
            if ('' !== $href && (isset($this->visited[$href]) || isset($this->visited[UrlResolver::resolve($href, $this->visitedBase)]))) {
                $state[] = 'visited';
            }
        }
    }
}
