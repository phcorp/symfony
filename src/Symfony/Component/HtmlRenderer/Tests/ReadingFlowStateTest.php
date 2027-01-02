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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ReadingFlowStateTest extends TestCase
{
    public function testSourceMutationsAndReverseTraversalUseFreshOrder()
    {
        $session = (new HtmlRenderer())->createSession('<div id="scope" style="reading-flow:source-order"><button id="a"></button><button id="b" style="reading-order:-1"></button></div>', new RenderingContext(480, 320));
        $document = $session->getDocument();
        $a = $document->querySelector('#a');
        $b = $document->querySelector('#b');
        $session->focusNext();
        $this->assertSame($b, $session->getFocusedElement());
        $session->focusNext();
        $this->assertSame($a, $session->getFocusedElement());
        $session->focusNext(true);
        $this->assertSame($b, $session->getFocusedElement());
        $b->setAttribute('style', 'reading-order:2');
        $session->focus(null);
        $session->focusNext();
        $this->assertSame($a, $session->getFocusedElement());
        $document->querySelector('#scope')->setAttribute('style', 'reading-flow:normal');
        $session->focus(null);
        $session->focusNext();
        $this->assertSame($a, $session->getFocusedElement());
        $this->assertNull($session->render()->getReadingFlows());
        $this->assertSame($a, $document->querySelector('#a'));
        $this->assertSame($b, $document->querySelector('#b'));
    }

    public function testRetainedBlockFlowAdoptsFactsAndStyleChangesDiscardThem()
    {
        $session = (new HtmlRenderer())->createSession('<div id="scope" style="height:16px;overflow:auto;reading-flow:source-order"><div id="a" tabindex="0" style="height:16px"></div><div id="b" tabindex="0" style="height:16px;reading-order:-1"></div></div>', new RenderingContext(480, 320));
        $scope = $session->getDocument()->querySelector('#scope');
        $session->render();
        $session->scroll($scope, 0, 4);
        $second = $session->render();
        $frame = (new \ReflectionProperty($session, 'frame'))->getValue($session);
        $engine = (new \ReflectionProperty($frame, 'layout'))->getValue($frame);
        $this->assertNotNull($engine);
        $flow = new \ReflectionProperty($engine, 'retainedFlow');
        $epoch = $flow->getValue($engine)['epoch'];
        $session->scroll($scope, 0, 8);
        $third = $session->render();
        $this->assertSame($epoch, $flow->getValue($engine)['epoch']);
        $this->assertNotNull($second->getReadingFlows());
        $this->assertNotNull($third->getReadingFlows());
        $this->assertSame($second->getReadingFlows()[$scope], $third->getReadingFlows()[$scope]);
        $scope->setAttribute('style', 'height:16px;overflow:auto;reading-flow:normal');
        $this->assertNull($session->render()->getReadingFlows());
        $session->invalidate();
        $this->assertNull($session->render()->getReadingFlows());
    }

    public function testShadowRanksUseSourceOwnersAndAssignedChildrenOnly()
    {
        $session = (new HtmlRenderer())->createSession('<div><template shadowrootmode="open"><div id="scope" style="reading-flow:source-order"><slot></slot><button id="b" style="reading-order:-1"></button></div></template><button id="a"></button><button id="unassigned" slot="missing"></button></div>', new RenderingContext(480, 320));
        $result = $session->render();
        $nodes = [];
        foreach ($session->getComposedElements() as [$element]) {
            if ('' !== $element->id) {
                $nodes[$element->id] = $element;
            }
        }
        $this->assertArrayNotHasKey('unassigned', $nodes);
        $facts = $result->getReadingFlows();
        $this->assertNotNull($facts);
        $this->assertTrue(isset($facts[$nodes['scope']]));
        foreach ($facts as $scope) {
            $this->assertSame($session->getDocument(), $scope->ownerDocument);
            foreach ($facts[$scope] as $item) {
                $this->assertSame($session->getDocument(), $item->ownerDocument);
            }
        }
        $session->focusNext();
        $this->assertSame($nodes['b'], $session->getFocusedElement());
        $session->focusNext();
        $this->assertSame($nodes['a'], $session->getFocusedElement());
    }

    public function testModalEligibilityAndNegativeCandidatesRemainFiltered()
    {
        $session = (new HtmlRenderer())->createSession('<button id="outside"></button><dialog id="dialog"><div style="reading-flow:source-order"><button id="a"></button><button id="b" style="reading-order:-1"></button><button disabled></button><button tabindex="-1"></button><div inert><button></button></div><button style="display:none"></button></div></dialog>', new RenderingContext(480, 320));
        $document = $session->getDocument();
        $session->showModal($document->querySelector('#dialog'));
        $session->focus(null);
        $session->focusNext();
        $this->assertSame('b', $session->getFocusedElement()->id);
        $session->focusNext();
        $this->assertSame('a', $session->getFocusedElement()->id);
        $session->focusNext();
        $this->assertSame('b', $session->getFocusedElement()->id);
    }

    public function testContainerQueryTrialsAdoptOnlyTheChosenReadingFacts()
    {
        $session = (new HtmlRenderer())->createSession('<style>section{container:card / inline-size;width:100px}@container card (width > 80px){.flow{reading-flow:source-order}}</style><section id="container"><div class="flow"><button id="a"></button><button id="b" style="reading-order:-1"></button></div></section>', new RenderingContext(480, 320));
        $session->focusNext();
        $this->assertSame('b', $session->getFocusedElement()->id);
        $session->getDocument()->querySelector('#container')->setAttribute('style', 'width:40px');
        $session->focus(null);
        $session->focusNext();
        $this->assertSame('a', $session->getFocusedElement()->id);
        $this->assertNull($session->render()->getReadingFlows());
    }

    public function testNonconvergentQueriesRestoreBaseReadingFacts()
    {
        $session = (new HtmlRenderer())->createSession(
            '<style>section{container-type:scroll-state;--reading:true;height:20px;overflow:auto}'
            .'p{height:60px;margin:0;line-height:1px;font-size:1px}'
            .'@container scroll-state(scrollable:bottom){p{height:10px}}'
            .'@container style(--reading:true){p{reading-flow:source-order}}</style><section><p id="scope">'
            .'<span id="a" tabindex="0">a</span><span id="b" tabindex="0" style="reading-order:-1">b</span></p>'
            .'</section>',
            new RenderingContext(480, 320),
        );
        $result = $session->render();
        $this->assertSame(60.0, $result->getBounds($session->getDocument()->querySelector('#scope'))[0]->height);
        $this->assertNull($result->getReadingFlows());
        $session->focusNext();
        $this->assertSame('a', $session->getFocusedElement()->id);
    }

    public function testEmbeddedSessionKeepsItsOwnReadingScopeAndExit()
    {
        $session = (new HtmlRenderer())->createSession('<iframe id="frame" srcdoc="&lt;div style=&quot;reading-flow:source-order&quot;&gt;&lt;button id=a&gt;&lt;/button&gt;&lt;button id=b style=&quot;reading-order:-1&quot;&gt;&lt;/button&gt;&lt;/div&gt;"></iframe><button id="after"></button>', new RenderingContext(480, 320));
        $frame = $session->getDocument()->querySelector('#frame');
        $child = $session->getEmbeddedSession($frame);
        $this->assertNotNull($child);
        $session->focusNext();
        $this->assertSame($frame, $session->getFocusedElement());
        $this->assertSame('b', $child->getFocusedElement()->id);
        $session->focusNext();
        $this->assertSame('a', $child->getFocusedElement()->id);
        $session->focusNext();
        $this->assertSame('after', $session->getFocusedElement()->id);
    }
}
