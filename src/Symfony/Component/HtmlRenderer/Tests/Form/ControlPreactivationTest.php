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
use Symfony\Component\HtmlRenderer\Event\PointerEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class ControlPreactivationTest extends TestCase
{
    #[DataProvider('provideClickMutations')]
    public function testClickListenersObservePreactivationAndCancellationRestoresCheckedState(string $type, string $mutation, bool $cancel, bool $pointer)
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html><input id="s" type="'.$type.'" name="g"><input id="l" type="'.$type.'" name="g" checked>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $target = $document->getElementById('s');
        $peer = $document->getElementById('l');
        $events = [];
        $session->on('click', static function ($event) use ($session, $target, $peer, $mutation, $cancel, &$events): void {
            $events[] = ['click', $session->isChecked($target), $session->isChecked($peer)];
            if ('none' !== $mutation) {
                $session->setChecked($target, 'true' === $mutation);
            }
            if ($cancel) {
                $event->preventDefault();
            }
        }, $target);
        foreach (['input', 'change'] as $typeName) {
            $session->on($typeName, static function ($event) use ($session, $target, $peer, &$events): void {
                $events[] = [$event->type, $session->isChecked($target), $session->isChecked($peer)];
            }, $target);
        }
        if ($pointer) {
            $bounds = $session->render()->getBounds($target)[0];
            $x = $bounds->x + $bounds->width / 2;
            $y = $bounds->y + $bounds->height / 2;
            $session->handlePointer(new PointerEvent('down', $x, $y));
            $session->handlePointer(new PointerEvent('up', $x, $y));
        } else {
            $session->activate($target);
        }
        $checked = !$cancel && 'false' !== $mutation;
        $peerChecked = $cancel || 'checkbox' === $type;
        $expected = [['click', true, 'checkbox' === $type]];
        if (!$cancel && ('checkbox' === $type || 'false' !== $mutation)) {
            $expected[] = ['input', $checked, $peerChecked];
            $expected[] = ['change', $checked, $peerChecked];
        }
        $this->assertSame($expected, $events);
        $this->assertSame($checked, $session->isChecked($target));
        $this->assertSame($peerChecked, $session->isChecked($peer));
        $this->assertFalse($target->hasAttribute('checked'));
        $this->assertTrue($peer->hasAttribute('checked'));
    }

    public static function provideClickMutations(): iterable
    {
        foreach (['checkbox', 'radio'] as $type) {
            foreach (['none', 'true', 'false'] as $mutation) {
                foreach ([false, true] as $cancel) {
                    foreach ([false, true] as $pointer) {
                        yield implode(' ', [$type, $mutation, $cancel ? 'cancel' : 'allow', $pointer ? 'pointer' : 'activate']) => [$type, $mutation, $cancel, $pointer];
                    }
                }
            }
        }
    }
}
