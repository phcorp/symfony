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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class CheckedInteractionInvalidationTest extends TestCase
{
    public function testInputAndChangeListenersSeeTheUserValidity()
    {
        $session = self::session('<input id="box" type="checkbox" required>');
        $box = $session->getDocument()->getElementById('box');
        $source = $session->getDocument()->saveHtml();
        $events = [];
        foreach (['input', 'change'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use ($session, $box, &$events): void {
                $style = $session->render()->getComputedStyle($box);
                $events[] = [$event->type, $style['--valid'] ?? null, $style['--user-valid'] ?? null, $session->isChecked($box)];
            }, $box);
        }
        $session->render();
        $session->activate($box);
        $this->assertSame([['input', '1', '1', true], ['change', '1', '1', true]], $events);
        $this->assertSame('1', $session->render()->getComputedStyle($box)['--user-valid'] ?? null);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testRadioListenersSeeBothCurrentCheckedStates()
    {
        $session = self::session('<input id="a" type="radio" name="group" required><input id="b" type="radio" name="group" required>');
        $a = $session->getDocument()->getElementById('a');
        $b = $session->getDocument()->getElementById('b');
        $session->activate($a);
        $events = [];
        foreach (['input', 'change'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use ($session, $a, $b, &$events): void {
                $result = $session->render();
                $events[] = [$event->type, $session->isChecked($a), $session->isChecked($b), $result->getComputedStyle($a)['--user-valid'] ?? null, $result->getComputedStyle($b)['--user-valid'] ?? null];
            }, $b);
        }
        $session->activate($b);
        $this->assertSame([['input', false, true, '1', '1'], ['change', false, true, '1', '1']], $events);
    }

    public function testCancelledClickDoesNotMarkTheControlAsInteracted()
    {
        $session = self::session('<input id="box" type="checkbox" required>');
        $box = $session->getDocument()->getElementById('box');
        $events = [];
        $session->on('click', static function (DocumentEvent $event): void { $event->preventDefault(); }, $box);
        foreach (['input', 'change'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use (&$events): void { $events[] = $event->type; }, $box);
        }
        $session->activate($box);
        $style = $session->render()->getComputedStyle($box);
        $this->assertFalse($session->isChecked($box));
        $this->assertArrayNotHasKey('--user-valid', $style);
        $this->assertArrayNotHasKey('--user-invalid', $style);
        $this->assertSame([], $events);
    }

    public function testProgrammaticCheckednessDoesNotDispatchOrMarkUserInteraction()
    {
        $session = self::session('<input id="box" type="checkbox" required>');
        $box = $session->getDocument()->getElementById('box');
        $events = [];
        foreach (['input', 'change'] as $type) {
            $session->on($type, static function (DocumentEvent $event) use (&$events): void { $events[] = $event->type; }, $box);
        }
        $session->setChecked($box, true);
        $style = $session->render()->getComputedStyle($box);
        $this->assertSame('1', $style['--valid']);
        $this->assertArrayNotHasKey('--user-valid', $style);
        $this->assertArrayNotHasKey('--user-invalid', $style);
        $this->assertSame([], $events);
    }

    private static function session(string $html): RenderSession
    {
        return (new HtmlRenderer())->createSession('<!doctype html><style>input:valid{--valid:1}input:user-valid{--user-valid:1}input:user-invalid{--user-invalid:1}</style>'.$html, new RenderingContext(320, 160));
    }
}
