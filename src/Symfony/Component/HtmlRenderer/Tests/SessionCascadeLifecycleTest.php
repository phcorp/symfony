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

final class SessionCascadeLifecycleTest extends TestCase
{
    public function testNativeMutationsPrecedeCascadeAndUnchangedFramesReuseTheirResult()
    {
        $session = new HtmlRenderer()->createSession('<style>p:empty{color:red}p{font-weight:700}p::before{content:"before";color:blue}</style><p>text</p>', new RenderingContext(400, 300));
        $node = $session->getDocument()->querySelector('p');
        $first = $session->render();
        $operations = $first->getDisplayList()->getOperations();
        $this->assertSame('text', $node->textContent);
        $this->assertNotSame('red', $first->getComputedStyle($node)['color']);
        $this->assertSame('700', $first->getComputedStyle($node)['font-weight']);
        $this->assertContains('before', array_column($operations, 'text'));
        $this->assertSame($first, $session->render());
        $node->textContent = '';
        $changed = $session->render();
        $this->assertSame($node, $session->getDocument()->querySelector('p'));
        $this->assertSame('red', $changed->getComputedStyle($node)['color']);
        $this->assertNotSame($first, $changed);
        $this->assertContains('before', array_column($changed->getDisplayList()->getOperations(), 'text'));
        $this->assertSame($operations, $first->getDisplayList()->getOperations());
        $node->textContent = 'again';
        $restored = $session->render();
        $this->assertNotSame('red', $restored->getComputedStyle($node)['color']);
        $node->textContent = '';
        $emptyAgain = $session->render();
        $this->assertSame('red', $emptyAgain->getComputedStyle($node)['color']);
        $this->assertSame($emptyAgain, $session->render());
    }

    public function testUnsubscribingDropsOnlyItsCallbackOwnerAndLeavesSessionUsable()
    {
        $session = new HtmlRenderer()->createSession('<p style="color:red">text</p>', new RenderingContext(400, 300));
        $first = $session->render();
        $owner = new \stdClass();
        $owner->calls = 0;
        $weak = \WeakReference::create($owner);
        $unsubscribe = $session->onInvalidation(static function () use ($owner): void { ++$owner->calls; });
        unset($owner);
        $this->assertNotNull($weak->get());
        $other = $session->onInvalidation(static function (): void {});
        $other();
        $this->assertNotNull($weak->get());
        $session->invalidate();
        $this->assertSame(1, $weak->get()->calls);
        $unsubscribe();
        gc_collect_cycles();
        $this->assertNull($weak->get());
        $next = $session->render();
        $this->assertSame($first->getDocument(), $next->getDocument());
        $this->assertSame('red', $next->getComputedStyle($session->getDocument()->querySelector('p'))['color']);
    }

    public function testChangedUserAgentDefaultsStayBelowAuthoredRules()
    {
        $session = new HtmlRenderer()->createSession('<style>#authored{color:red}</style><p>plain</p><p id="authored">authored</p>', new RenderingContext(400, 300, null, null, null, null, [], 'html{color:#123456}'));
        [$plain, $authored] = iterator_to_array($session->getDocument()->querySelectorAll('p'));
        $first = $session->render();
        $this->assertSame('#123456', $first->getComputedStyle($plain)['color']);
        $this->assertSame('red', $first->getComputedStyle($authored)['color']);
        $session->setContext(new RenderingContext(400, 300, null, null, null, null, [], 'html{color:#654321}'));
        $second = $session->render();
        $this->assertSame('#654321', $second->getComputedStyle($plain)['color']);
        $this->assertSame('red', $second->getComputedStyle($authored)['color']);
        $this->assertNotSame($first, $second);
    }

    public function testNodeUserAgentColorsRefreshBelowImportantAuthorRules()
    {
        $session = new HtmlRenderer()->createSession('<style>#authored{color:red!important}</style><p>plain</p><p id="authored">authored</p>', new RenderingContext(400, 300, null, null, null, null, [], 'html{color:#123456}'));
        [$plain, $authored] = iterator_to_array($session->getDocument()->querySelectorAll('p'));
        $source = $session->getDocument()->saveHtml();
        foreach (['#112233', '#334455'] as $color) {
            $session->setUserAgentStyle($plain, ['color' => $color]);
            $session->setUserAgentStyle($authored, ['color' => $color]);
            $result = $session->render();
            $this->assertSame($color, $result->getComputedStyle($plain)['color']);
            $this->assertSame('red', $result->getComputedStyle($authored)['color']);
            $this->assertSame($result, $session->render());
            $this->assertSame($source, $session->getDocument()->saveHtml());
        }
    }

    public function testNodeUserAgentPseudoStylesStayBelowAuthorRulesInActualLayout()
    {
        $session = new HtmlRenderer()->createSession('<style>p,p::before{width:10px;padding:2px}p::before{content:"part";display:block}#authored,#authored::before{box-sizing:content-box}</style><p>plain</p><p id="authored">authored</p>', new RenderingContext(400, 300));
        [$plain, $authored] = iterator_to_array($session->getDocument()->querySelectorAll('p'));
        $source = $session->getDocument()->saveHtml();
        foreach ([$plain, $authored] as $node) {
            $session->setUserAgentStyle($node, ['box-sizing' => 'border-box']);
            $session->setUserAgentStyle($node, ['box-sizing' => 'border-box'], 'before');
        }
        $result = $session->render();
        $this->assertSame('border-box', $result->getComputedStyle($plain)['box-sizing']);
        $this->assertSame('content-box', $result->getComputedStyle($authored)['box-sizing']);
        $this->assertSame(10.0, $result->getBounds($plain)[0]->width);
        $this->assertSame(14.0, $result->getBounds($authored)[0]->width);
        $this->assertSame(10.0, $result->getBounds($plain, 'before')[0]->width);
        $this->assertSame(14.0, $result->getBounds($authored, 'before')[0]->width);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testViewportAndDocumentChangesCannotReuseAnotherComputedFrame()
    {
        $html = '<!doctype html><style>p{width:50vw;color:blue}@media(min-width:90px){p{color:red}}</style><p>Target</p>';
        $renderer = new HtmlRenderer();
        $session = $renderer->createSession($html, new RenderingContext(80, 24));
        $node = $session->getDocument()->querySelector('p');
        $source = $session->getDocument()->saveHtml();
        $first = $session->render();
        $this->assertSame('blue', $first->getComputedStyle($node)['color']);
        $this->assertSame(40.0, $first->getBounds($node)[0]->width);
        $session->setContext(new RenderingContext(100, 40));
        $changed = $session->render();
        $this->assertNotSame($first, $changed);
        $this->assertSame('red', $changed->getComputedStyle($node)['color']);
        $this->assertSame(50.0, $changed->getBounds($node)[0]->width);
        $this->assertSame($source, $session->getDocument()->saveHtml());
        $other = $renderer->createSession($html, new RenderingContext(80, 24))->render();
        $this->assertSame([], $other->getComputedStyle($node));
        $this->assertSame('blue', $other->getComputedStyle($other->getDocument()->querySelector('p'))['color']);
        $this->assertSame('red', $changed->getComputedStyle($node)['color']);
    }
}
