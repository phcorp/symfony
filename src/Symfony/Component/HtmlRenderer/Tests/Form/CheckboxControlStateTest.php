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

class CheckboxControlStateTest extends TestCase
{
    public function testSpaceToggles()
    {
        $session = new HtmlRenderer()->createSession('<style>input:checked{color:red}</style><input type="checkbox">', new RenderingContext(160, 64));
        $checkbox = $session->getDocument()->querySelector('input');
        $values = [];
        $session->on('change', static function () use (&$values, $session, $checkbox): void {
            $values[] = $session->isChecked($checkbox) ? '1' : '0';
        });
        $session->focus($checkbox);
        $session->handleKey(new KeyboardEvent('Space'));
        $this->assertTrue($session->isChecked($checkbox));
        $this->assertSame('red', $session->render()->getComputedStyle($checkbox)['color']);
        $session->handleKey(new KeyboardEvent('Space'));
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertFalse($session->isChecked($checkbox));
        $this->assertNotSame('red', $session->render()->getComputedStyle($checkbox)['color']);
        $this->assertSame(['1', '0'], $values);
        $this->assertSame($checkbox, $session->getFocusedElement());
    }

    public function testInitialStateAndValue()
    {
        $session = new HtmlRenderer()->createSession('<style>input:checked{color:red}</style><input type="checkbox" value="yes" checked>', new RenderingContext(160, 64));
        $checkbox = $session->getDocument()->querySelector('input');
        $this->assertTrue($session->isChecked($checkbox));
        $this->assertSame('red', $session->render()->getComputedStyle($checkbox)['color']);
        $this->assertSame('yes', $session->getValue($checkbox));
    }

    public function testSettingWithoutDispatching()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $checkbox = $session->getDocument()->querySelector('input');
        $dispatched = false;
        $session->on('change', static function () use (&$dispatched): void {
            $dispatched = true;
        });
        $session->setChecked($checkbox, true, false);
        $session->setChecked($checkbox, true);
        $this->assertTrue($session->isChecked($checkbox));
        $this->assertFalse($dispatched);
    }

    public function testADisabledCheckboxCannotBeToggled()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox" disabled>', new RenderingContext(160, 64));
        $checkbox = $session->getDocument()->querySelector('input');
        $session->activate($checkbox);
        $this->assertFalse($session->isChecked($checkbox));
        $this->assertFalse($session->focusNext());
        $session->handleKey(new KeyboardEvent('Space'));
        $this->assertFalse($session->isChecked($checkbox));
    }
}
