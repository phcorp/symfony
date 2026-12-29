<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\Layout\AnchorLayout;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\FormattingContextHostInterface;
use Symfony\Component\HtmlRenderer\Layout\Fragment;

final class AnchorPassComplexityTest extends TestCase
{
    /**
     * Each layer laid out again held the layers nested in it, which the pass moved and collected with it, then laid out
     * again in their turn: each level was collected and moved once per level around it. Left to their own layers, they
     * are collected and moved a few times each.
     */
    public function testNestedLayersAreCollectedAndMovedInProportionToTheirLevels()
    {
        $counts = [];
        foreach ([32, 64] as $depth) {
            $counts[] = $this->anchorPass($depth, true);
        }
        $eager = $this->anchorPass(64, false);

        foreach (['collected', 'moved', 'laid out'] as $index => $work) {
            $this->assertLessThan(2.5 * $counts[0][$index], $counts[1][$index], $work);
        }
        $this->assertSame($counts[1][3], $eager[3]);
        // Laid out with the layers nested in them, they are collected and moved once per level around them
        $this->assertGreaterThan(10 * $counts[1][0], $eager[0]);
        $this->assertGreaterThan(10 * $counts[1][1], $eager[1]);
    }

    /**
     * Lays out the layers of a chain of anchored boxes, each nested in the last with its anchor, as a host that lays out
     * each layer with its nested layers, or without them where the pass leaves them to their own layers.
     *
     * @return array{int, int, int, list<array{float, float}>} How many fragments the pass collected, how many it moved,
     *                                                         how many layers were laid out again, and where each layer is
     */
    private function anchorPass(int $depth, bool $deferNested): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body>');
        $body = $document->body;
        $anchors = $layers = $boxes = [];
        $nodes = new \SplObjectStorage();
        for ($parent = $body, $i = 0; $i < $depth; ++$i) {
            $parent->append($anchors[$i] = $document->createElement('div'), $layers[$i] = $document->createElement('div'));
            $boxes[$i] = new Box($layers[$i], 'block', ['position' => 'absolute', 'top' => 'anchor(bottom)'], [], null, null, null, null, null, null, $anchors[$i]);
            $nodes[$anchors[$i]] = $nodes[$layers[$i]] = null;
            $parent = $layers[$i];
        }
        $sources = new \WeakMap();
        $deferred = new \WeakMap();
        $collected = $moved = $laidOut = 0;
        // A layer at its static position, below its anchor, with its anchor and nested layer, those without its subtree
        $layer = static function (int $i, Rect $bounds, bool $nested) use (&$layer, $depth, $anchors, $layers, $boxes, $sources, $deferred): Fragment {
            $children = [];
            if ($i + 1 < $depth) {
                $children[] = new Fragment($anchors[$i + 1], new Rect($bounds->x, $bounds->y, 8.0, 16.0));
                $children[] = $nested ? $layer($i + 1, new Rect($bounds->x, $bounds->y + 16.0, 8.0, 16.0), true) : new Fragment($layers[$i + 1], new Rect($bounds->x, $bounds->y + 16.0, 8.0, 16.0), ['position' => 'absolute'], anchor: $anchors[$i + 1]);
                if (!$nested) {
                    $sources[$children[1]] = [$boxes[$i + 1], []];
                    $deferred[$children[1]] = true;
                }
            }
            $fragment = new Fragment($layers[$i], $bounds, ['position' => 'absolute'], null, $children, anchor: $anchors[$i]);
            $sources[$fragment] = [$boxes[$i], []];

            return $fragment;
        };
        $host = $this->createStub(FormattingContextHostInterface::class);
        $host->method('anchorSource')->willReturnCallback(static function (Fragment $fragment) use (&$collected, $sources): ?array {
            ++$collected;

            return $sources[$fragment] ?? null;
        });
        $host->method('boxOrigin')->willReturnArgument(0);
        $deferredCount = 0;
        $host->method('deferredLayerCount')->willReturnCallback(static function () use (&$deferredCount): int {
            return $deferredCount;
        });
        $host->method('isDeferredLayer')->willReturnCallback(static fn (Fragment $fragment): bool => isset($deferred[$fragment]));
        $host->method('keepAnchorSource')->willReturnCallback(static function (Fragment $from, Fragment $to) use ($sources): void {
            if (isset($sources[$from])) {
                $sources[$to] = $sources[$from];
            }
        });
        $host->method('positionAnchored')->willReturnCallback(static function (Box $box, array $inherited, Rect $bounds, array $collectedLayer, ?Rect $reference, bool $deferNested) use (&$laidOut, &$deferredCount, $layer, $layers, $depth): Fragment {
            ++$laidOut;
            $deferredCount += (int) ($deferNested && array_search($box->node, $layers, true) + 1 < $depth);

            return $layer(array_search($box->node, $layers, true), $bounds, !$deferNested);
        });
        $host->method('translate')->willReturnCallback($translate = static function (Fragment $fragment, float $x, float $y) use (&$translate, &$moved, $sources, $deferred): Fragment {
            ++$moved;
            $copy = new Fragment($fragment->node, new Rect($fragment->bounds->x + $x, $fragment->bounds->y + $y, $fragment->bounds->width, $fragment->bounds->height), $fragment->style, null, \array_map(static fn (Fragment $child): Fragment => $translate($child, $x, $y), $fragment->children), anchor: $fragment->anchor);
            if (isset($sources[$fragment])) {
                $sources[$copy] = $sources[$fragment];
            }
            if (isset($deferred[$fragment])) {
                $deferred[$copy] = true;
            }

            return $copy;
        });
        $host->method('copiedBox')->willReturnArgument(1);

        $root = new Fragment($body, new Rect(0.0, 0.0, 400.0, 200.0), [], null, [new Fragment($anchors[0], new Rect(0.0, 0.0, 8.0, 16.0)), $layer(0, new Rect(0.0, 16.0, 8.0, 16.0), true)]);
        $root = (new AnchorLayout(null, false))->anchorLayers($host, $root, new Rect(0.0, 0.0, 400.0, 200.0), $nodes, $deferNested);
        $this->assertNotNull($root);
        $positions = [];
        for ($fragment = $root->children[1]; null !== $fragment; $fragment = $fragment->children[1] ?? null) {
            $positions[] = [$fragment->bounds->x, $fragment->bounds->y];
        }

        return [$collected, $moved, $laidOut, $positions];
    }
}
