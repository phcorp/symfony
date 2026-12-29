<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\ReadingFlow;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class ReadingFlowHelperTest extends TestCase
{
    public function testNullFactsNeverObserveParentsOrStyles()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><button id="a"></button>');
        $items = [$document->querySelector('#a')];
        $observe = static function (): never { throw new \LogicException('Unexpected observation'); };
        $this->assertSame($items, ReadingFlow::order($items, null, $observe, $observe));
    }

    public function testNestedScopesAndContentsPreserveHierarchicalOrder()
    {
        $session = (new HtmlRenderer())->createSession('<div id="scope"><button id="a"></button><div id="group" style="display:contents;reading-order:-1"><button id="b"></button><button id="c"></button></div><button id="d"></button></div>', new RenderingContext(480, 320));
        $result = $session->render();
        $document = $session->getDocument();
        $get = static fn (string $id): \Dom\Element => $document->querySelector('#'.$id);
        $scopes = new \SplObjectStorage();
        $scopes[$get('scope')] = [$get('c'), $get('a'), $get('b'), $get('d')];
        $ordered = ReadingFlow::order([$get('a'), $get('b'), $get('c'), $get('d')], $scopes, static fn (\Dom\Element $node): ?\Dom\Element => $node->parentElement, $result->getComputedStyle(...));
        $this->assertSame(['c', 'b', 'a', 'd'], \array_map(static fn (\Dom\Element $node): string => $node->id, $ordered));
    }

    public function testPositiveTabindexIsIgnoredOnlyInsideActiveScopes()
    {
        $session = (new HtmlRenderer())->createSession('<button id="outside" tabindex="1"></button><div id="scope"><button id="a" tabindex="3"></button><button id="b" tabindex="2"></button><button id="c"></button></div><button id="after"></button>', new RenderingContext(480, 320));
        $result = $session->render();
        $document = $session->getDocument();
        $get = static fn (string $id): \Dom\Element => $document->querySelector('#'.$id);
        $scopes = new \SplObjectStorage();
        $scopes[$get('scope')] = [$get('a'), $get('b'), $get('c')];
        $ordered = ReadingFlow::order([$get('outside'), $get('a'), $get('b'), $get('c'), $get('after')], $scopes, static fn (\Dom\Element $node): ?\Dom\Element => $node->parentElement, $result->getComputedStyle(...));
        $this->assertSame(['outside', 'a', 'b', 'c', 'after'], \array_map(static fn (\Dom\Element $node): string => $node->id, $ordered));
    }

    public function testNestedScopeRanksUseComposedParents()
    {
        $session = (new HtmlRenderer())->createSession('<div id="outer"><div id="groupA" style="reading-order:2"><button id="a1"></button><button id="a2"></button></div><div id="groupB" style="reading-order:1"><button id="b1"></button></div></div>', new RenderingContext(480, 320));
        $result = $session->render();
        $document = $session->getDocument();
        $get = static fn (string $id): \Dom\Element => $document->querySelector('#'.$id);
        $scopes = new \SplObjectStorage();
        $scopes[$get('outer')] = [$get('groupA'), $get('groupB')];
        $scopes[$get('groupA')] = [$get('a2'), $get('a1')];
        $composedParents = new \SplObjectStorage();
        $composedParents[$get('a2')] = $get('groupA');
        $ordered = ReadingFlow::order([$get('a1'), $get('a2'), $get('b1')], $scopes, static fn (\Dom\Element $node): ?\Dom\Element => $composedParents[$node] ?? $node->parentElement, $result->getComputedStyle(...));
        $this->assertSame(['b1', 'a2', 'a1'], \array_map(static fn (\Dom\Element $node): string => $node->id, $ordered));
    }

    public function testFocusableScopeOwnerKeepsOuterTabindexAndOwnsItsDescendants()
    {
        $session = (new HtmlRenderer())->createSession('<button id="one" tabindex="1"></button><div id="scope" tabindex="2"><button id="positive" tabindex="1"></button><button id="zero"></button></div><button id="three" tabindex="3"></button><button id="after"></button>', new RenderingContext(480, 320));
        $result = $session->render();
        $document = $session->getDocument();
        $get = static fn (string $id): \Dom\Element => $document->querySelector('#'.$id);
        $scopes = new \SplObjectStorage();
        $scopes[$get('scope')] = [$get('positive'), $get('zero')];
        $ordered = ReadingFlow::order([$get('one'), $get('scope'), $get('positive'), $get('zero'), $get('three'), $get('after')], $scopes, static fn (\Dom\Element $node): ?\Dom\Element => $node->parentElement, $result->getComputedStyle(...));
        $this->assertSame(['one', 'scope', 'positive', 'zero', 'three', 'after'], \array_map(static fn (\Dom\Element $node): string => $node->id, $ordered));
    }

    public function testNegativeScopeOwnerExcludesItsDescendantsOnlyFromSequentialOrder()
    {
        $session = (new HtmlRenderer())->createSession('<button id="one" tabindex="1"></button><div id="scope" tabindex="-1"><button id="positive" tabindex="1"></button><button id="zero"></button></div><button id="three" tabindex="3"></button><button id="after"></button>', new RenderingContext(480, 320));
        $result = $session->render();
        $document = $session->getDocument();
        $get = static fn (string $id): \Dom\Element => $document->querySelector('#'.$id);
        $candidates = [$get('one'), $get('positive'), $get('zero'), $get('three'), $get('after')];
        $scopes = new \SplObjectStorage();
        $scopes[$get('scope')] = [$get('positive'), $get('zero')];
        $parent = static fn (\Dom\Element $node): ?\Dom\Element => $node->parentElement;
        $ordered = ReadingFlow::order($candidates, $scopes, $parent, $result->getComputedStyle(...));
        $this->assertSame(['one', 'three', 'after'], \array_map(static fn (\Dom\Element $node): string => $node->id, $ordered));
        $this->assertSame($candidates, ReadingFlow::order($candidates, null, $parent, $result->getComputedStyle(...)));
        $session->focus($get('zero'));
        $this->assertSame($get('zero'), $session->getFocusedElement());
    }

    public function testComposedParentOverridesNativeTreeForRankOwnership()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="scope"></div><button id="a"></button><button id="b"></button>');
        $scope = $document->querySelector('#scope');
        $a = $document->querySelector('#a');
        $b = $document->querySelector('#b');
        $scopes = new \SplObjectStorage();
        $scopes[$scope] = [$b, $a];
        $parent = static fn (\Dom\Element $node): ?\Dom\Element => $node === $a || $node === $b ? $scope : $node->parentElement;
        $this->assertNotSame($scope, $a->parentElement);
        $this->assertSame([$b, $a], ReadingFlow::order([$a, $b], $scopes, $parent, static fn (\Dom\Element $node): array => []));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeepSharedAncestorsDoNotAllocateOnePathPerCandidate()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body></body>');
        $scope = $document->body;
        $parent = $scope;
        for ($index = 0; $index < 500; ++$index) {
            $child = $document->createElement('div');
            $parent->appendChild($child);
            $parent = $child;
        }
        $elements = [];
        for ($index = 0; $index < 1000; ++$index) {
            $child = $document->createElement('button');
            $parent->appendChild($child);
            $elements[] = $child;
        }
        $source = $document->saveHtml();
        $scopes = new \SplObjectStorage();
        $scopes[$scope] = $elements;
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $ordered = ReadingFlow::order($elements, $scopes, static fn (\Dom\Element $node): ?\Dom\Element => $node->parentElement, static fn (\Dom\Element $node): array => []);
        $growth = memory_get_peak_usage() - $before;
        $this->assertLessThan(8388608, $growth, 'Shared native ancestors must not be copied into every candidate path.');
        $this->assertSame($elements, $ordered);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testResultOwnsTheContainerAndItemRecords()
    {
        $session = (new HtmlRenderer())->createSession('<div id="scope"><button id="a"></button><button id="b"></button></div>', new RenderingContext(480, 320));
        $result = $session->render();
        $document = $session->getDocument();
        $scope = $document->querySelector('#scope');
        $a = $document->querySelector('#a');
        $b = $document->querySelector('#b');
        $item = $a;
        $items = [&$item];
        $scopes = new \SplObjectStorage();
        $scopes[$scope] = $items;
        $owned = new RenderingResult($document, new \SplObjectStorage(), $result->getLayout(), $result->getDisplayList(), null, null, null, null, [], $scopes);
        $item = $b;
        $scopes->removeAll($scopes);
        $this->assertSame([$a], $owned->getReadingFlows()[$scope]);
        $exposed = $owned->getReadingFlows();
        $exposed[$scope] = [$b];
        $this->assertSame([$a], $owned->getReadingFlows()[$scope]);
        $this->assertNull($result->getReadingFlows());
    }
}
