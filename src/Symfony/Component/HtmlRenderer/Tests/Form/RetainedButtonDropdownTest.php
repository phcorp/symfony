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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class RetainedButtonDropdownTest extends TestCase
{
    public function testEnterAndSpacePressTheSameSourceButton()
    {
        $session = new HtmlRenderer()->createSession('<button type="button">Save</button>', new RenderingContext(320, 160));
        $button = $session->getDocument()->querySelector('button');
        $targets = [];
        $session->on('click', static function (DocumentEvent $event) use (&$targets): void { $targets[] = $event->target; }, $button);
        $session->focus($button);
        $session->handleKey(new KeyboardEvent('Enter'));
        $session->handleKey(new KeyboardEvent('Space'));
        $session->handleKey(new KeyboardEvent('x', 'x'));
        $this->assertSame([$button, $button], $targets);
        $this->assertSame($button, $session->getFocusedElement());
    }

    public function testADisabledButtonCannotBePressed()
    {
        $session = new HtmlRenderer()->createSession('<button disabled>Save</button>', new RenderingContext(320, 160));
        $button = $session->getDocument()->querySelector('button');
        $pressed = false;
        $session->on('click', static function () use (&$pressed): void { $pressed = true; }, $button);
        $session->activate($button);
        $this->assertFalse($session->focusNext());
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertFalse($pressed);
    }

    public function testCanceledKeyboardInputTakesPrecedenceOverButtonActivation()
    {
        $session = new HtmlRenderer()->createSession('<button>Save</button>', new RenderingContext(320, 160));
        $button = $session->getDocument()->querySelector('button');
        $pressed = false;
        $session->on('click', static function () use (&$pressed): void { $pressed = true; }, $button);
        $session->on('keydown', static fn (DocumentEvent $event) => $event->preventDefault(), $button);
        $session->focus($button);
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertFalse($pressed);
    }

    public function testEscapeClosesThePickerWithItsOriginalChoice()
    {
        [$session, $select] = $this->select();
        $session->focus($select);
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $this->assertSame($select, $session->getFocusedElement(), 'The semantic select owns focus; there is no separate native list widget.');
        $session->handleKey(new KeyboardEvent('ArrowDown'));
        $session->handleKey(new KeyboardEvent('Escape'));
        $this->assertSame([], $session->render()->getBounds($select, 'picker'));
        $this->assertSame('b', $session->getValue($select));
        $this->assertSame($select, $session->getFocusedElement());
    }

    public function testDownOpensThePickerAndKeepsTheChoiceUntilConfirmation()
    {
        [$session, $select] = $this->select();
        $source = $session->getDocument()->saveHtml();
        $session->focus($select);
        $session->handleKey(new KeyboardEvent('ArrowDown'));
        $this->assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $session->handleKey(new KeyboardEvent('ArrowDown'));
        $this->assertSame('b', $session->getValue($select));
        $session->handleKey(new KeyboardEvent('Enter'));
        $this->assertSame('c', $session->getValue($select));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testFocusLeavingClosesThePicker()
    {
        [$session, $select] = $this->select();
        $session->showPicker($select);
        $this->assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $after = $session->getDocument()->querySelector('#after');
        $session->focus($after);
        $this->assertSame([], $session->render()->getBounds($select, 'picker'));
        $this->assertSame($after, $session->getFocusedElement());
        $this->assertSame('b', $session->getValue($select));
    }

    public function testLabelActivationFocusesItsNativeSelect()
    {
        [$session, $select] = $this->select();
        $label = $session->getDocument()->querySelector('label');
        $session->focus($session->getDocument()->querySelector('#after'));
        $bounds = $session->render()->getBounds($label)[0];
        $session->handlePointer(new PointerEvent('down', $bounds->x + 1, $bounds->y + 1));
        $session->handlePointer(new PointerEvent('up', $bounds->x + 1, $bounds->y + 1));
        $this->assertSame($select, $session->getFocusedElement());
        $this->assertSame('Pick', $label->textContent);
        $this->assertSame($select->id, $label->getAttribute('for'));
    }

    public function testOptionLabelsAndSubmittedValuesKeepTheirNativeSource()
    {
        $html = '<style>option .ko { color: red }</style><select id="s" aria-label="x"><option>Paris <span class="ok">up</span></option><option selected>Boston <span class="ko">down</span></option></select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 160));
        $select = $session->getDocument()->querySelector('#s');
        $source = $session->getDocument()->saveHtml();
        $options = SelectOptions::options($select);
        $this->assertSame(['Paris up', 'Boston down'], \array_map(SelectOptions::label(...), $options));
        $this->assertSame('Boston down', SelectOptions::value($options[1]));
        $this->assertSame('Boston down', $session->getValue($select));
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    private function select(): array
    {
        $html = '<style></style><label for="s">Pick</label><select id="s" class=""><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 160));

        return [$session, $session->getDocument()->querySelector('#s')];
    }
}
