<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

class RadioSourceStateTest extends TestCase
{
    public function testInitialLastCheckedWinsBeforeRenderingWithoutChangingSourceDefaults()
    {
        $session = new HtmlRenderer()->createSession('<form><input id="a" type="radio" name="size" checked><input id="b" type="radio" name="size" checked></form>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
        $this->assertTrue($a->hasAttribute('checked'));
        $this->assertTrue($b->hasAttribute('checked'));
        $result = $session->render();
        $this->assertSame($result, $session->render());
        $this->assertSame($a, $document->getElementById('a'));
    }

    #[DataProvider('provideJoiningMutations')]
    public function testCheckedMemberJoiningAGroupWinsSilently(string $mutation)
    {
        $session = new HtmlRenderer()->createSession('<form id="one"></form><form id="two"></form><input id="a" type="radio" name="size" form="one" checked><input id="b" type="radio" name="'.('name' === $mutation ? 'other' : 'size').'" form="'.('form' === $mutation ? 'two' : 'one').'"'.(\in_array($mutation, ['name', 'form'], true) ? ' checked' : '').'>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->render();
        $events = [];
        $session->on('change', static function () use (&$events): void {
            $events[] = 'change';
        });
        if ('insert' === $mutation) {
            $b->remove();
            $session->render();
            $b->setAttribute('checked', '');
            $document->body->append($b);
        } elseif ('name' === $mutation) {
            $b->setAttribute('name', 'size');
        } elseif ('form' === $mutation) {
            $b->setAttribute('form', 'one');
        } else {
            $b->setAttribute('checked', '');
        }
        $session->render();
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
        $this->assertTrue($a->hasAttribute('checked'));
        $this->assertTrue($b->hasAttribute('checked'));
        $this->assertSame([], $events);
    }

    public static function provideJoiningMutations(): iterable
    {
        foreach (['insert', 'attribute', 'name', 'form'] as $mutation) {
            yield $mutation => [$mutation];
        }
    }

    public function testDirtyCheckedPropertySurvivesDefaultAttributeChangesAndResetUsesDefaults()
    {
        $session = new HtmlRenderer()->createSession('<form><input id="a" type="radio" name="size" checked><input id="b" type="radio" name="size"></form>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->setChecked($b, false);
        $b->setAttribute('checked', '');
        $session->render();
        $this->assertTrue($session->isChecked($a));
        $this->assertFalse($session->isChecked($b));
        $this->assertTrue($b->hasAttribute('checked'));
        $session->reset($document->querySelector('form'));
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
        $a->removeAttribute('checked');
        $session->render();
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
    }

    public function testRemovingTheCheckedMemberDoesNotSelectAnotherAndReleasesIt()
    {
        $session = new HtmlRenderer()->createSession('<input id="a" type="radio" name="size"><input id="b" type="radio" name="size" checked>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->render();
        $weak = \WeakReference::create($b);
        $b->remove();
        $session->render();
        $this->assertFalse($session->isChecked($a));
        unset($b);
        gc_collect_cycles();
        $this->assertNull($weak->get());
    }

    public function testEmptyNamesAreIndependent()
    {
        $session = new HtmlRenderer()->createSession('<input id="a" type="radio" checked><input id="b" type="radio" name="" checked>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $this->assertTrue($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
        $session->setChecked($a, false);
        $this->assertTrue($session->isChecked($b));
        $session->setChecked($a, true);
        $this->assertTrue($session->isChecked($b));
    }

    public function testUnslottedCheckedStateControlsTheVisibleGroupsIndeterminateState()
    {
        $session = new HtmlRenderer()->createSession('<style>input:indeterminate{color:red}</style><x-host><template shadowrootmode="open"><slot name="shown"></slot><input id="inner" type="radio" name="size" checked></template><input id="shown" slot="shown" type="radio" name="size"><input id="unassigned" type="radio" name="size" checked></x-host>', new RenderingContext(160, 64));
        $session->render();
        $document = $session->getDocument();
        $shown = $document->getElementById('shown');
        $unassigned = $document->getElementById('unassigned');
        $inner = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inner' === $element->id) {
                $inner = $element;
            }
        }
        $this->assertNotNull($inner);
        $this->assertTrue($session->isChecked($inner));
        $this->assertNotSame('red', $session->render()->getComputedStyle($shown)['color']);
        $session->setChecked($unassigned, false);
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($shown)['color']);
        $this->assertTrue($unassigned->hasAttribute('checked'));
        $this->assertTrue($session->isChecked($inner));
        $this->assertArrayNotHasKey('radio-group-checked', $result->getComputedStyle($shown));
        $session->setChecked($shown, true);
        $this->assertFalse($session->isChecked($unassigned));
        $this->assertTrue($session->isChecked($inner));
    }

    public function testUnslottedCheckedPropertyControlsVisibleRequiredValidity()
    {
        $session = new HtmlRenderer()->createSession('<style>input:invalid{color:red}input:valid{color:blue}</style><x-host><template shadowrootmode="open"><slot name="shown"></slot></template><input id="shown" slot="shown" type="radio" name="size" required><input id="unassigned" type="radio" name="size"></x-host>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $shown = $document->getElementById('shown');
        $unassigned = $document->getElementById('unassigned');
        $this->assertSame('red', $session->render()->getComputedStyle($shown)['color']);
        $session->setChecked($unassigned, true);
        $this->assertSame('blue', $session->render()->getComputedStyle($shown)['color']);
        $this->assertFalse($unassigned->hasAttribute('checked'));
        $session->setChecked($unassigned, false);
        $this->assertSame('red', $session->render()->getComputedStyle($shown)['color']);
    }

    public function testChangingRadioToCheckboxRetainsItsLiveCheckedProperty()
    {
        $session = new HtmlRenderer()->createSession('<style>input:checked{color:red}</style><input id="a" type="radio" name="size"><input id="b" type="radio" name="size">', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->setChecked($a, true);
        $a->setAttribute('type', 'checkbox');
        $session->render();
        $this->assertTrue($session->isChecked($a));
        $session->setChecked($b, true);
        $this->assertTrue($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
        $this->assertSame('red', $session->render()->getComputedStyle($a)['color']);
        $this->assertFalse($a->hasAttribute('checked'));
    }

    public function testMovingACheckedRadioToAnotherFormJoinsItsNativeGroup()
    {
        $session = new HtmlRenderer()->createSession('<form id="one"><input id="a" type="radio" name="size" checked></form><form id="two"><input id="b" type="radio" name="size" checked></form>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $session->render();
        $document->getElementById('one')->append($b);
        $session->render();
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
    }

    public function testCleanCheckedAttributeRemovalClearsTheLiveProperty()
    {
        $session = new HtmlRenderer()->createSession('<input id="a" type="radio" name="size" checked><input type="radio" name="size">', new RenderingContext(160, 64));
        $a = $session->getDocument()->getElementById('a');
        $a->removeAttribute('checked');
        $session->render();
        $this->assertFalse($session->isChecked($a));
    }

    public function testRevokingAShadowSourceReleasesItsRadioSnapshot()
    {
        $session = new HtmlRenderer()->createSession('<x-host><template shadowrootmode="open"><input id="inside" type="radio" name="size" checked></template></x-host>', new RenderingContext(160, 64));
        $session->render();
        $inside = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('inside' === $element->id) {
                $inside = $element;
            }
        }
        $this->assertNotNull($inside);
        $weak = \WeakReference::create($inside);
        $session->getDocument()->querySelector('template')->innerHTML = '<span>Replacement</span>';
        unset($inside, $element);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($weak->get());
    }

    public function testInertTemplateRadiosDoNotJoinLiveGroups()
    {
        $session = new HtmlRenderer()->createSession('<style>input:indeterminate{color:red}</style><input id="live" type="radio" name="size"><template><input type="radio" name="size" checked></template>', new RenderingContext(160, 64));
        $input = $session->getDocument()->getElementById('live');
        $this->assertFalse($session->isChecked($input));
        $this->assertSame('red', $session->render()->getComputedStyle($input)['color']);
    }

    public function testDirectSessionConstructionRejectsOversizedRadioSourceBeforeSnapshotting()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><input type="radio" checked>'.str_repeat('x', 1024));
        $this->expectException(\LengthException::class);
        new RenderSession($document, new RenderingContext(160, 64), 100);
    }
}
