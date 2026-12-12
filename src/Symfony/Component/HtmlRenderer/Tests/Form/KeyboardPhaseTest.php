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

final class KeyboardPhaseTest extends TestCase
{
    public function testSpaceIsActiveOnlyWhileHeldAndActivatesOnRelease()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#box:active{--active:yes}#owner:active{--ancestor:yes}</style><div id="owner"><input id="box" type="checkbox"></div>', new RenderingContext(320, 160));
        $box = $session->getDocument()->getElementById('box');
        $owner = $session->getDocument()->getElementById('owner');
        $session->focus($box);
        $events = [];
        foreach (['keydown', 'keyup', 'click', 'input', 'change'] as $type) {
            $session->on($type, static function () use (&$events, $session, $box, $type): void { $events[] = [$type, isset($session->render()->getComputedStyle($box)['--active'])]; }, $box);
        }
        $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'down'));
        self::assertFalse($session->isChecked($box));
        self::assertSame('yes', $session->render()->getComputedStyle($box)['--active'] ?? null);
        self::assertArrayNotHasKey('--ancestor', $session->render()->getComputedStyle($owner));
        $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up'));
        self::assertTrue($session->isChecked($box));
        self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($box));
        self::assertSame([['keydown', false], ['keyup', true], ['click', false], ['input', false], ['change', false]], $events);
    }

    public function testCombinedPressKeepsImmediateActionAndEnterDoesNotBecomeActive()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>button:active{--active:yes}</style><button id="save">Save</button>', new RenderingContext(320, 160));
        $save = $session->getDocument()->getElementById('save');
        $session->focus($save);
        $events = [];
        foreach (['keydown', 'keyup', 'click'] as $type) {
            $session->on($type, static function () use (&$events, $type): void { $events[] = $type; }, $save);
        }
        $session->key(new KeyboardEvent('Space'));
        self::assertSame(['keydown', 'click'], $events);
        $events = [];
        $session->key(new KeyboardEvent('Enter', null, false, false, false, false, 'down'));
        self::assertSame(['keydown', 'click'], $events);
        self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save));
        $session->key(new KeyboardEvent('Enter', null, false, false, false, false, 'up'));
        self::assertSame(['keydown', 'click', 'keyup'], $events);
    }

    public function testReleaseCallbacksCannotReplayOrActivateRevokedPresses()
    {
        foreach (['cancel', 'focus', 'detach', 'disable', 'inert', 'reenter', 'supersede', 'throw'] as $mutation) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>button:active{--active:yes}</style><button id="save">Save</button><button id="other">Other</button>', new RenderingContext(320, 160));
            $save = $session->getDocument()->getElementById('save');
            $other = $session->getDocument()->getElementById('other');
            $session->focus($save);
            $clicks = 0;
            $session->on('click', static function () use (&$clicks): void { ++$clicks; }, $save);
            $nested = false;
            $unsubscribe = $session->on('keyup', static function ($event) use ($mutation, $session, $save, $other, &$nested): void {
                if ($nested) {
                    return;
                }
                $nested = true;
                match ($mutation) {
                    'cancel' => $event->preventDefault(),
                    'focus' => $session->focus($other),
                    'detach' => $save->remove(),
                    'disable' => $save->setAttribute('disabled', ''),
                    'inert' => $save->setAttribute('inert', ''),
                    'reenter' => $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up')),
                    'supersede' => $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'down')),
                    'throw' => throw new \RuntimeException('keyup listener'),
                };
            }, $save);
            $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'down'));
            try {
                $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up'));
                self::assertNotSame('throw', $mutation);
            } catch (\RuntimeException $error) {
                self::assertSame('throw', $mutation);
                self::assertSame('keyup listener', $error->getMessage());
            }
            self::assertSame('reenter' === $mutation ? 1 : 0, $clicks, $mutation);
            $unsubscribe();
            if ('supersede' === $mutation) {
                self::assertSame('yes', $session->render()->getComputedStyle($save)['--active'] ?? null);
                $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up'));
                self::assertSame(1, $clicks);
            } elseif ($save->isConnected) {
                self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save), $mutation);
            }
            if ('throw' === $mutation) {
                $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'down'));
                $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up'));
                self::assertSame(1, $clicks);
            }
        }
    }

    public function testHeldCaptureSurvivesUnrelatedInvalidationAdvanceAndRendering()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>button:active{--active:yes}</style><button id="save">Save</button><span id="other">Other</span>', new RenderingContext(320, 160));
        $save = $session->getDocument()->getElementById('save');
        $session->focus($save);
        $clicks = 0;
        $session->on('click', static function () use (&$clicks): void { ++$clicks; }, $save);
        $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'down'));
        $session->invalidate();
        $session->advance(0.25);
        $session->setState($session->getDocument()->getElementById('other'), 'loading', true);
        self::assertSame('yes', $session->render()->getComputedStyle($save)['--active'] ?? null);
        self::assertSame(0, $clicks);
        $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up'));
        self::assertSame(1, $clicks);
        self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save));
    }

    public function testKeydownMutationsCannotCaptureTheOldTarget()
    {
        foreach (['cancel', 'focus', 'detach', 'disable', 'inert', 'throw'] as $mutation) {
            $session = (new HtmlRenderer())->createSession('<!doctype html><style>button:active{--active:yes}</style><button id="save">Save</button><button id="other">Other</button>', new RenderingContext(320, 160));
            $save = $session->getDocument()->getElementById('save');
            $other = $session->getDocument()->getElementById('other');
            $session->focus($save);
            $clicks = 0;
            $session->on('click', static function () use (&$clicks): void { ++$clicks; }, $save);
            $unsubscribe = $session->on('keydown', static function ($event) use ($mutation, $session, $save, $other): void {
                match ($mutation) {
                    'cancel' => $event->preventDefault(),
                    'focus' => $session->focus($other),
                    'detach' => $save->remove(),
                    'disable' => $save->setAttribute('disabled', ''),
                    'inert' => $save->setAttribute('inert', ''),
                    'throw' => throw new \RuntimeException('keydown listener'),
                };
            }, $save);
            try {
                $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'down'));
                self::assertNotSame('throw', $mutation);
            } catch (\RuntimeException $error) {
                self::assertSame('throw', $mutation);
                self::assertSame('keydown listener', $error->getMessage());
            }
            $unsubscribe();
            if ($save->isConnected) {
                self::assertArrayNotHasKey('--active', $session->render()->getComputedStyle($save), $mutation);
            }
            $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up'));
            self::assertSame(0, $clicks, $mutation);
        }
    }

    public function testEmbeddedSpaceAndTabReleasesStayInTheChildDocument()
    {
        $inner = '<style>input:active{--active:yes}</style><input id="box" type="checkbox"><button id="other">Other</button>';
        $session = (new HtmlRenderer())->createSession('<!doctype html><iframe srcdoc="'.htmlspecialchars($inner).'"></iframe><button>Outside</button>', new RenderingContext(800, 500));
        $frame = $session->getDocument()->querySelector('iframe');
        $child = $session->getEmbeddedSession($frame);
        self::assertTrue($session->tab(false, false));
        $box = $child->getDocument()->getElementById('box');
        self::assertSame($box, $child->getFocusedElement());
        $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'down'));
        self::assertSame('yes', $child->render()->getComputedStyle($box)['--active'] ?? null);
        $session->key(new KeyboardEvent('Tab', null, false, false, false, false, 'up'));
        self::assertSame($box, $child->getFocusedElement());
        self::assertFalse($child->isChecked($box));
        $session->key(new KeyboardEvent('Space', null, false, false, false, false, 'up'));
        self::assertTrue($child->isChecked($box));
        self::assertSame($frame, $session->getFocusedElement());
        $session->key(new KeyboardEvent('Tab', null, false, false, false, false, 'down'));
        $other = $child->getDocument()->getElementById('other');
        self::assertSame($other, $child->getFocusedElement());
        $session->key(new KeyboardEvent('Tab', null, false, false, false, false, 'up'));
        self::assertSame($other, $child->getFocusedElement());
    }

    public function testOnlyExplicitSupportedKeyboardPhasesAreAccepted()
    {
        self::assertSame('press', new KeyboardEvent('Space')->phase);
        self::assertSame('down', new KeyboardEvent('Space', null, false, false, false, false, 'down')->phase);
        self::assertSame('up', new KeyboardEvent('Space', null, false, false, false, false, 'up')->phase);
        $this->expectException(\InvalidArgumentException::class);
        new KeyboardEvent('Space', null, false, false, false, false, 'unknown');
    }
}
