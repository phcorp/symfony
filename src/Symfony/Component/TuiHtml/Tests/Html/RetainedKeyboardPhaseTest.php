<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedKeyboardPhaseTest extends TestCase
{
    private const ORIGINAL_HTML = '<style>
  .row { display: flex }
  button:hover { color: red }
  .row:hover { font-weight: bold }
</style>
<main>
  <p id="intro" title="The introduction">Intro</p>
  <div class="row" title="Actions"><button id="save">Save</button><button id="off" disabled>Off</button></div>
  <label><input type="checkbox" id="box"> Box</label>
  <details id="more"><summary>More</summary><p>Hidden</p></details>
</main>';

    public function testOriginalControlsFollowActualKeyboardPhasesWithoutATimedPulse()
    {
        foreach (Density::cases() as $density) {
            foreach ([false, true] as $kitty) {
                $tui = new Tui(null, new VirtualTerminal(50, 12));
                $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build(self::ORIGINAL_HTML.'<style>#save:active,#box:active{--active:yes}.row:active{--ancestor:yes}</style>');
                $view->getRoot()->setDensity($density);
                $view->mount($tui);
                try {
                    $tui->start();
                    $tui->processRender();
                    $session = $view->getSession();
                    $save = $view->getById('save');
                    $box = $view->getById('box');
                    $source = $view->getDocument()->saveHtml();
                    $session->focus($save);
                    $tui->setFocus($view->getRoot());
                    $view->getRoot()->getKeybindings()->getParser()->setKittyProtocolActive($kitty);
                    $clicks = 0;
                    $session->on('click', static function () use (&$clicks): void { ++$clicks; }, $save);
                    $tui->handleInput($kitty ? "\x1b[120;1u" : 'x');
                    self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save));
                    self::assertSame(0, $clicks);
                    $tui->handleInput($kitty ? "\x1b[13;1u" : "\r");
                    self::assertSame(1, $clicks);
                    self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save));
                    self::assertArrayNotHasKey('--ancestor', $session->render()->getComputedStyle($save->parentElement));
                    $session->advance(0.2);
                    self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save));
                    if ($kitty) {
                        $tui->handleInput("\x1b[13;1:3u");
                    }
                    $session->focus($box);
                    $tui->handleInput($kitty ? "\x1b[32;1u" : ' ');
                    self::assertSame($kitty ? 'yes' : null, $session->render()->getComputedStyle($box)['--active'] ?? null);
                    self::assertSame(!$kitty, $session->isChecked($box));
                    if ($kitty) {
                        $tui->handleInput("\x1b[32;1:3u");
                    }
                    self::assertTrue($session->isChecked($box));
                    self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($box));
                    self::assertSame($box, $session->getFocusedElement());
                    self::assertSame($view->getRoot(), $tui->getFocus());
                    self::assertSame($source, $view->getDocument()->saveHtml());
                } finally {
                    $view->unmount();
                    $tui->stop();
                }
            }
        }
    }

    public function testLegacySpaceIsImmediateAndNegotiatedKittyKeepsTheRealRelease()
    {
        foreach (Density::cases() as $density) {
            foreach ([false, true] as $kitty) {
                $terminal = new VirtualTerminal(30, 4);
                $tui = new Tui(null, $terminal);
                $view = (new HtmlBuilder())->build('<style>html,body{margin:0}#box:active{--active:yes}#owner:active{--ancestor:yes}</style><div id="owner"><input id="box" type="checkbox"></div>');
                $view->getRoot()->setDensity($density);
                $view->mount($tui);
                try {
                    $tui->start();
                    $tui->processRender();
                    $session = $view->getSession();
                    $box = $view->getById('box');
                    $owner = $view->getById('owner');
                    $source = $view->getDocument()->saveHtml();
                    $session->focus($box);
                    $tui->setFocus($view->getRoot());
                    $view->getRoot()->getKeybindings()->getParser()->setKittyProtocolActive($kitty);
                    $events = [];
                    foreach (['keydown', 'keyup', 'click'] as $type) {
                        $session->on($type, static function ($event) use (&$events, $type): void { $events[] = [$type, $event->data['key']->phase ?? null]; }, $box);
                    }
                    $tui->handleInput($kitty ? "\x1b[32;1u" : ' ');
                    self::assertSame(!$kitty, $session->isChecked($box));
                    self::assertSame($kitty ? 'yes' : null, $session->render()->getComputedStyle($box)['--active'] ?? null);
                    self::assertArrayNotHasKey('--ancestor', $session->render()->getComputedStyle($owner));
                    $tui->processRender();
                    if ($kitty) {
                        $tui->handleInput("\x1b[32;1:2u");
                        self::assertFalse($session->isChecked($box));
                        $tui->handleInput("\x1b[32;1:3u");
                        self::assertTrue($session->isChecked($box));
                        self::assertSame([['keydown', 'down'], ['keydown', 'down'], ['keyup', 'up'], ['click', null]], $events);
                    } else {
                        self::assertSame([['keydown', 'press'], ['click', null]], $events);
                    }
                    self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($box));
                    self::assertSame($box, $session->getFocusedElement());
                    self::assertSame($view->getRoot(), $tui->getFocus());
                    self::assertSame($source, $view->getDocument()->saveHtml());
                } finally {
                    $view->unmount();
                    $tui->stop();
                }
            }
        }
    }

    public function testKittyTabReleaseDoesNotMoveFocusOrReleaseHeldSpace()
    {
        $terminal = new VirtualTerminal(30, 4);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build('<style>input:active{--active:yes}</style><input id="box" type="checkbox"><button id="other">Other</button>');
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $session = $view->getSession();
            $box = $view->getById('box');
            $session->focus($box);
            $tui->setFocus($view->getRoot());
            $view->getRoot()->getKeybindings()->getParser()->setKittyProtocolActive(true);
            $tui->handleInput("\x1b[32;1u");
            $tui->handleInput("\x1b[9;1:3u");
            self::assertSame($box, $session->getFocusedElement());
            self::assertSame('yes', $session->render()->getComputedStyle($box)['--active'] ?? null);
            self::assertFalse($session->isChecked($box));
            $tui->handleInput("\x1b[32;1:3u");
            self::assertTrue($session->isChecked($box));
            $tui->handleInput("\x1b[32;1u");
            $view->unmount();
            self::assertNull($session->getFocusedElement());
            self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($box));
            self::assertTrue($session->isChecked($box));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
