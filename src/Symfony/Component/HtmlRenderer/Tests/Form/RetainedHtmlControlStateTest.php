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
use Symfony\Component\HtmlRenderer\RenderSession;

final class RetainedHtmlControlStateTest extends TestCase
{
    public function testConstraintValidationFollowsTheValue()
    {
        $view = $this->build('<input id="code" aria-label="Code" required pattern="[a-z]+" maxlength="4">
            <input id="age" aria-label="Age" type="number" min="1" max="9" value="12">
            <input id="mail" aria-label="Mails" type="email" multiple value="a@b.c, d@e.f">
            <input id="bad" aria-label="Bad" pattern="(" value="anything">
            <textarea id="bio" aria-label="Bio" minlength="3">ab</textarea>
            <input id="box" type="checkbox" aria-label="Box" required>');
        $states = fn (string $id) => array_values(array_intersect(['valid', 'invalid', 'user-valid', 'user-invalid', 'in-range', 'out-of-range'], $this->states($view, $id)));
        $this->assertSame(['invalid'], $states('code'));
        $code = $view->getDocument()->getElementById('code');
        $this->assertInstanceOf(\Dom\Element::class, $code);
        $view->focus($code);
        $view->handleKey(new KeyboardEvent('Text', 'a'));
        $this->assertSame(['valid', 'user-valid'], $states('code'));
        $view->handleKey(new KeyboardEvent('Text', 'B'));
        $this->assertSame(['invalid', 'user-invalid'], $states('code'), 'The whole value must match the pattern.');
        $view->setValue($code, 'abcde');
        $this->assertSame(['valid', 'user-valid'], $states('code'), 'A value set by the application is not checked against its length.');
        $this->assertSame(['invalid', 'out-of-range'], $states('age'));
        $this->assertSame(['valid'], $states('mail'));
        $this->assertSame(['valid'], $states('bad'), 'An invalid pattern is ignored.');
        $this->assertSame(['valid'], $states('bio'), 'Length constraints apply only to values the user edited.');
        $bio = $view->getDocument()->getElementById('bio');
        $this->assertInstanceOf(\Dom\Element::class, $bio);
        $view->setValue($bio, 'ab');
        $this->assertSame(['valid'], $states('bio'), 'Nor is a value set by the application.');
        $box = $view->getDocument()->getElementById('box');
        $this->assertInstanceOf(\Dom\Element::class, $box);
        $this->assertSame(['invalid'], $states('box'));
        $view->activate($box);
        $this->assertSame(['valid', 'user-valid'], $states('box'));
    }

    public function testDateAndTimeTypesAreValidatedAgainstTheirFormat()
    {
        $view = $this->build('<input id="d" type="date" aria-label="D" value="2026-02-30">
            <input id="e" type="date" aria-label="E" value="2026-11-05" min="2026-01-01" max="2026-06-30">
            <input id="t" type="time" aria-label="T" value="23:59">
            <input id="u" type="time" aria-label="U" value="24:00">
            <input id="l" type="datetime-local" aria-label="L" value="2026-11-05 10:30" max="2026-11-05T11:00">
            <input id="m" type="month" aria-label="M" value="2026-13">
            <input id="w" type="week" aria-label="W" value="2026-W45">
            <input id="r" type="range" aria-label="R" min="0" max="10" value="3" name="r">');
        $states = fn (string $id) => array_values(array_intersect(['valid', 'invalid', 'in-range', 'out-of-range'], $this->states($view, $id)));
        $this->assertSame(['valid'], $states('d'), 'An invalid default value is sanitized to the empty string.');
        $date = $view->getDocument()->getElementById('d');
        $this->assertInstanceOf(\Dom\Element::class, $date);
        $this->assertSame('', $view->getValue($date));
        $view->setValue($date, '2026-02-30');
        $this->assertSame('', $view->getValue($date), 'February has no 30th, and a value set by the application is sanitized.');
        $this->assertSame(['valid'], $states('d'));
        $this->assertSame(['invalid', 'out-of-range'], $states('e'));
        $this->assertSame(['valid'], $states('t'));
        $this->assertSame(['valid'], $states('u'));
        $time = $view->getDocument()->getElementById('u');
        $this->assertInstanceOf(\Dom\Element::class, $time);
        $view->setValue($time, '24:00');
        $this->assertSame(['valid'], $states('u'));
        $this->assertSame(['valid', 'in-range'], $states('l'), 'A space between the date and the time, like a T.');
        $this->assertSame(['valid'], $states('m'));
        $month = $view->getDocument()->getElementById('m');
        $this->assertInstanceOf(\Dom\Element::class, $month);
        $view->setValue($month, '2026-13', true);
        $this->assertSame(['invalid'], $states('m'), 'Edited by the user, a malformed month is bad input.');
        $this->assertSame(['valid'], $states('w'));
        $this->assertInstanceOf(\Dom\Element::class, $view->getDocument()->getElementById('r'));
        $this->assertSame(3.0, (float) $view->getValue($view->getDocument()->getElementById('r')));
    }

    public function testFormControlStates()
    {
        $view = $this->build('<form>
            <input id="a" aria-label="A" placeholder="hint" required>
            <input id="b" aria-label="B" readonly value="x">
            <input id="c" aria-label="C" disabled>
            <textarea id="d" aria-label="D"></textarea>
            <select id="e" aria-label="E"><option>o</option></select>
            <input id="f" type="checkbox" aria-label="F" required>
        </form>');
        $states = fn (string $id) => array_values(array_intersect(['required', 'optional', 'read-write', 'read-only', 'placeholder-shown'], $this->states($view, $id)));
        $this->assertSame(['required', 'read-write', 'placeholder-shown'], $states('a'));
        $this->assertSame(['optional', 'read-only'], $states('b'));
        $this->assertSame(['optional', 'read-only'], $states('c'));
        $this->assertSame(['optional', 'read-write'], $states('d'));
        $this->assertSame(['optional', 'read-only'], $states('e'));
        $this->assertSame(['required', 'read-only'], $states('f'));
        $input = $view->getDocument()->getElementById('b');
        $this->assertInstanceOf(\Dom\Element::class, $input);
        $this->assertTrue($input->hasAttribute('readonly'));
        $this->assertSame('hint', $view->getDocument()->getElementById('a')->getAttribute('placeholder'));
    }

    private function build(string $html): RenderSession
    {
        $css = '';
        foreach (['valid', 'invalid', 'user-valid', 'user-invalid', 'in-range', 'out-of-range', 'required', 'optional', 'read-write', 'read-only', 'placeholder-shown'] as $state) {
            $css .= 'input:'.$state.',textarea:'.$state.',select:'.$state.'{--retained-'.$state.':1}';
        }

        return (new HtmlRenderer())->createSession('<style>'.$css.'</style>'.$html, new RenderingContext(640, 480));
    }

    private function states(RenderSession $session, string $id): array
    {
        $style = $session->render()->getComputedStyle($session->getDocument()->getElementById($id));
        $states = [];
        foreach ($style as $property => $value) {
            if (str_starts_with($property, '--retained-') && '1' === $value) {
                $states[] = substr($property, 11);
            }
        }

        return $states;
    }
}
