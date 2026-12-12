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
        $session->key(new KeyboardEvent('Enter'));
        $session->key(new KeyboardEvent('Space'));
        $session->key(new KeyboardEvent('x', 'x'));
        self::assertSame([$button, $button], $targets);
        self::assertSame($button, $session->getFocusedElement());
    }

    public function testADisabledButtonCannotBePressed()
    {
        $session = new HtmlRenderer()->createSession('<button disabled>Save</button>', new RenderingContext(320, 160));
        $button = $session->getDocument()->querySelector('button');
        $pressed = false;
        $session->on('click', static function () use (&$pressed): void { $pressed = true; }, $button);
        $session->activate($button);
        self::assertFalse($session->focusNext());
        $session->key(new KeyboardEvent('Enter'));
        self::assertFalse($pressed);
    }

    public function testCanceledKeyboardInputTakesPrecedenceOverButtonActivation()
    {
        $session = new HtmlRenderer()->createSession('<button>Save</button>', new RenderingContext(320, 160));
        $button = $session->getDocument()->querySelector('button');
        $pressed = false;
        $session->on('click', static function () use (&$pressed): void { $pressed = true; }, $button);
        $session->on('keydown', static fn (DocumentEvent $event) => $event->preventDefault(), $button);
        $session->focus($button);
        $session->key(new KeyboardEvent('Enter'));
        self::assertFalse($pressed);
    }

    public function testEscapeClosesThePickerWithItsOriginalChoice()
    {
        [$session, $select] = $this->select();
        $session->focus($select);
        $session->key(new KeyboardEvent('Enter'));
        self::assertNotEmpty($session->render()->getBounds($select, 'picker'));
        self::assertSame($select, $session->getFocusedElement(), 'The semantic select owns focus; there is no separate native list widget.');
        $session->key(new KeyboardEvent('ArrowDown'));
        $session->key(new KeyboardEvent('Escape'));
        self::assertSame([], $session->render()->getBounds($select, 'picker'));
        self::assertSame('b', $session->getValue($select));
        self::assertSame($select, $session->getFocusedElement());
    }

    public function testDownOpensThePickerAndKeepsTheChoiceUntilConfirmation()
    {
        [$session, $select] = $this->select();
        $source = $session->getDocument()->saveHtml();
        $session->focus($select);
        $session->key(new KeyboardEvent('ArrowDown'));
        self::assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $session->key(new KeyboardEvent('ArrowDown'));
        self::assertSame('b', $session->getValue($select));
        $session->key(new KeyboardEvent('Enter'));
        self::assertSame('c', $session->getValue($select));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testFocusLeavingClosesThePicker()
    {
        [$session, $select] = $this->select();
        $session->showPicker($select);
        self::assertNotEmpty($session->render()->getBounds($select, 'picker'));
        $after = $session->getDocument()->querySelector('#after');
        $session->focus($after);
        self::assertSame([], $session->render()->getBounds($select, 'picker'));
        self::assertSame($after, $session->getFocusedElement());
        self::assertSame('b', $session->getValue($select));
    }

    public function testLabelActivationFocusesItsNativeSelect()
    {
        [$session, $select] = $this->select();
        $label = $session->getDocument()->querySelector('label');
        $session->focus($session->getDocument()->querySelector('#after'));
        $bounds = $session->render()->getBounds($label)[0];
        $session->handlePointer(new PointerEvent('down', $bounds->x + 1, $bounds->y + 1));
        $session->handlePointer(new PointerEvent('up', $bounds->x + 1, $bounds->y + 1));
        self::assertSame($select, $session->getFocusedElement());
        self::assertSame('Pick', $label->textContent);
        self::assertSame($select->id, $label->getAttribute('for'));
    }

    public function testOptionLabelsAndSubmittedValuesKeepTheirNativeSource()
    {
        $html = '<style>option .ko { color: red }</style><select id="s" aria-label="x"><option>Paris <span class="ok">up</span></option><option selected>Boston <span class="ko">down</span></option></select>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 160));
        $select = $session->getDocument()->querySelector('#s');
        $source = $session->getDocument()->saveHtml();
        $options = SelectOptions::options($select);
        self::assertSame(['Paris up', 'Boston down'], array_map(SelectOptions::label(...), $options));
        self::assertSame('Boston down', SelectOptions::value($options[1]));
        self::assertSame('Boston down', $session->getValue($select));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    private function select(): array
    {
        $html = '<style></style><label for="s">Pick</label><select id="s" class=""><option>a</option><option selected>b</option><option>c</option></select><button id="after">After</button>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext(320, 160));

        return [$session, $session->getDocument()->querySelector('#s')];
    }
}
