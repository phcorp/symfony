<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class DetailsGroupTest extends TestCase
{
    public function testInitialNativeGroupKeepsTheFirstOpenDetailsAndCachesTheNormalizedFrame()
    {
        $session = self::session('<details name="g" open id="a"><summary>A</summary></details><details name="g" open id="b"><summary>B</summary></details>');
        $result = $session->render();
        $this->assertSame(['a'], self::opened($session));
        $this->assertSame($result, $session->render());
        $this->assertFalse($session->getDocument()->getElementById('b')->hasAttribute('open'));
    }

    public function testInsertedOpenDetailsDoesNotCloseTheCurrentGroupMember()
    {
        $session = self::session('<details name="g" open id="a"><summary>A</summary></details><div id="slot"></div>');
        $session->render();
        $session->getDocument()->getElementById('slot')->innerHTML = '<details name="g" open id="b"><summary>B</summary></details>';
        $session->render();
        $this->assertSame(['a'], self::opened($session));
    }

    public function testSettingOpenOnAnExistingClosedMemberClosesThePriorOpenMember()
    {
        $session = self::session('<details name="g" open id="a"><summary>A</summary></details><details name="g" id="b"><summary>B</summary></details>');
        $session->render();
        $session->getDocument()->getElementById('b')->setAttribute('open', '');
        $session->render();
        $this->assertSame(['b'], self::opened($session));
    }

    public function testRenamingAnOpenDetailsIntoAnExistingGroupClosesTheRenamedMember()
    {
        $session = self::session('<details name="g" open id="a"><summary>A</summary></details><details name="other" open id="b"><summary>B</summary></details>');
        $session->render();
        $session->getDocument()->getElementById('b')->setAttribute('name', 'g');
        $session->render();
        $this->assertSame(['a'], self::opened($session));
    }

    public function testRemovingTheOpenMemberDoesNotOpenAnotherAndReleasesTheOldNativeNode()
    {
        $session = self::session('<details name="g" open id="a"><summary>A</summary></details><details name="g" id="b"><summary>B</summary></details>');
        $session->render();
        $a = $session->getDocument()->getElementById('a');
        $reference = \WeakReference::create($a);
        $a->remove();
        unset($a);
        $session->render();
        $this->assertSame([], self::opened($session));
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testUnslottedNativeMembersRemainInTheSameGroup()
    {
        $session = self::session('<details name="g" open id="a"><summary id="sa">A</summary></details><div><template shadowrootmode="open"><slot></slot></template><details slot="missing" name="g" id="b"><summary>B</summary></details></div>');
        $session->render();
        $document = $session->getDocument();
        $document->getElementById('b')->setAttribute('open', '');
        $session->render();
        $this->assertSame(['b'], self::opened($session));
        $closed = [];
        $session->on('toggle', static function (\Symfony\Component\HtmlRenderer\Event\DocumentEvent $event) use (&$closed): void { $closed[] = $event->target->getAttribute('id'); }, $document->getElementById('b'));
        $session->activate($document->getElementById('sa'));
        $this->assertSame(['a'], self::opened($session));
        $this->assertSame(['b'], $closed);
    }

    public function testShadowNativeGroupsAreIndependentAndRevokedRootsAreReleased()
    {
        $session = self::session('<details name="g" open id="outer"><summary>Outer</summary></details><div><template shadowrootmode="open" id="shadow"><details name="g" open id="inside"><summary>Inside</summary></details><details name="g" open id="second"><summary>Second</summary></details></template></div>');
        $session->render();
        $inside = null;
        $second = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inside' === $element->getAttribute('id')) {
                $inside = $element;
            }
            if ('second' === $element->getAttribute('id')) {
                $second = $element;
            }
        }
        unset($element);
        $this->assertTrue($session->getDocument()->getElementById('outer')->hasAttribute('open'));
        $this->assertTrue($inside->hasAttribute('open'));
        $this->assertFalse($second->hasAttribute('open'));
        $reference = \WeakReference::create($inside);
        $session->getDocument()->getElementById('shadow')->innerHTML = '<p>replacement</p>';
        unset($inside, $second);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testOrdinaryFramesAndUnrelatedNamesKeepTheirOwnState()
    {
        $session = self::session('<p>ordinary</p><details open id="unnamed"><summary>Unnamed</summary></details><details name="a" open id="a"><summary>A</summary></details><details name="b" open id="b"><summary>B</summary></details>');
        $result = $session->render();
        $this->assertSame(['unnamed', 'a', 'b'], self::opened($session));
        $this->assertSame($result, $session->render());
    }

    public function testRawOpenMutationAfterSummaryActivationUsesTheUpdatedNativeState()
    {
        $session = self::session('<details name="g" open id="a"><summary id="sa">A</summary></details><details name="g" id="b"><summary id="sb">B</summary></details>');
        $session->render();
        $session->activate($session->getDocument()->getElementById('sb'));
        $this->assertSame(['b'], self::opened($session));
        $session->getDocument()->getElementById('a')->setAttribute('open', '');
        $session->render();
        $this->assertSame(['a'], self::opened($session));
    }

    public function testOrdinaryInertTemplateContentsDoNotJoinTheActiveNativeGroup()
    {
        $session = self::session('<details name="g" open id="a"><summary>A</summary></details><template><details name="g" open id="inert"><summary>Inert</summary></details></template>');
        $session->render();
        $this->assertSame(['a'], self::opened($session));
    }

    public function testSnapshotRecordsLeaseNativeWrapperIdentityOnlyForTheirOwnLifetime()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><details id="a" name="g"><summary>A</summary></details>');
        $element = $document->getElementById('a');
        $id = spl_object_id($element);
        $reference = \WeakReference::create($element);
        [$snapshot] = \Symfony\Component\HtmlRenderer\Html\Details::normalize([$document], []);
        unset($element);
        $this->assertNotNull($reference->get());
        $this->assertSame($reference->get(), $document->getElementById('a'));
        $this->assertSame($reference->get(), $snapshot[$id][0]);
        unset($snapshot);
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testAClosingGroupListenerMayDetachTheOpeningDetails()
    {
        $session = self::session('<details id="a" name="g"><summary>A</summary></details><details id="b" name="g" open><summary>B</summary></details>');
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->on('toggle', static function () use ($a): void { $a->remove(); }, $b);
        $this->assertNull($session->activate($a->firstElementChild));
        $this->assertFalse($a->isConnected);
        $this->assertSame([], self::opened($session));
        $session->render();
    }

    private static function session(string $body): RenderSession
    {
        return new HtmlRenderer()->createSession('<!doctype html>'.$body, new RenderingContext(480, 256));
    }

    private static function opened(RenderSession $session): array
    {
        return array_values(\array_map(static fn (\Dom\Element $element): string => $element->getAttribute('id'), iterator_to_array($session->getDocument()->querySelectorAll('details[open]'), false)));
    }
}
