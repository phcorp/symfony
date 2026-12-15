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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class RadioControlStateTest extends TestCase
{
    public function testCheckingOneUnchecksTheOthersOfTheGroup()
    {
        $session = new HtmlRenderer()->createSession('<style>input:checked{color:red}</style><input id="s" type="radio" name="size" value="s"><input id="l" type="radio" name="size" value="l" checked>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $small = $document->getElementById('s');
        $large = $document->getElementById('l');
        $events = [];
        $session->on('change', static function ($event) use (&$events, $session): void {
            $events[] = [$session->getValue($event->target), $session->isChecked($event->target) ? '1' : '0'];
        });
        $this->assertTrue($session->isChecked($large));
        $session->focus($small);
        $session->handleKey(new KeyboardEvent('Space'));
        $this->assertTrue($session->isChecked($small));
        $this->assertFalse($session->isChecked($large));
        $this->assertNotSame('red', $session->render()->getComputedStyle($large)['color']);
        $this->assertSame([['s', '1']], $events);
        $this->assertSame([$small, $large], iterator_to_array($document->querySelectorAll('input[name="size"]')));
        $this->assertSame('size', $small->getAttribute('name'));
    }

    public function testRadiosAreIndeterminateWhileNoneOfTheGroupIsChecked()
    {
        $session = new HtmlRenderer()->createSession('<style>input:indeterminate{color:red}</style><input id="s" type="radio" name="size" value="s"><input id="l" type="radio" name="size" value="l"><input id="alone" type="radio">', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $small = $document->getElementById('s');
        $large = $document->getElementById('l');
        $alone = $document->getElementById('alone');
        $this->assertSame('red', $session->render()->getComputedStyle($small)['color']);
        $this->assertSame('red', $session->render()->getComputedStyle($large)['color']);
        $session->setChecked($large, true);
        $this->assertNotSame('red', $session->render()->getComputedStyle($small)['color']);
        $this->assertNotSame('red', $session->render()->getComputedStyle($large)['color']);
        $member = $document->createElement('input');
        $member->setAttribute('type', 'radio');
        $member->setAttribute('name', 'size');
        $member->setAttribute('value', 'm');
        $document->body->append($member);
        $this->assertNotSame('red', $session->render()->getComputedStyle($member)['color']);
        $this->assertSame('red', $session->render()->getComputedStyle($alone)['color']);
        $session->setChecked($alone, true);
        $this->assertNotSame('red', $session->render()->getComputedStyle($alone)['color']);
    }

    public function testPressingACheckedRadioKeepsItCheckedWithoutAnotherChange()
    {
        $session = new HtmlRenderer()->createSession('<input type="radio" checked>', new RenderingContext(160, 64));
        $radio = $session->getDocument()->querySelector('input');
        $events = [];
        $session->on('change', static function ($event) use (&$events): void {
            $events[] = $event->target;
        });
        $session->focus($radio);
        $session->handleKey(new KeyboardEvent('Space'));
        $this->assertTrue($session->isChecked($radio));
        $this->assertSame([], $events);
    }

    public function testCheckedAtCreationUnchecksTheOthers()
    {
        $session = new HtmlRenderer()->createSession('<input id="a" type="radio" name="group" value="a" checked><input id="b" type="radio" name="group" value="b" checked>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $this->assertFalse($session->isChecked($document->getElementById('a')));
        $this->assertTrue($session->isChecked($document->getElementById('b')));
    }

    public function testADisabledRadioCannotBeChecked()
    {
        $session = new HtmlRenderer()->createSession('<input type="radio" disabled>', new RenderingContext(160, 64));
        $radio = $session->getDocument()->querySelector('input');
        $this->assertFalse($session->focusNext());
        $session->handleKey(new KeyboardEvent('Space'));
        $this->assertFalse($session->isChecked($radio));
    }
}
