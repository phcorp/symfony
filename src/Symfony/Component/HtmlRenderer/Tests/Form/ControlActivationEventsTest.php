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

class ControlActivationEventsTest extends TestCase
{
    #[DataProvider('provideInputMutations')]
    public function testChangeFollowsInputEvenWhenTheInputListenerMutatesItsControl(string $type, string $mutation)
    {
        $session = new HtmlRenderer()->createSession('<div><input type="'.$type.'"></div>', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $events = [];
        $session->on('input', static function ($event) use ($session, $input, $mutation, &$events): void {
            $events[] = ['input', $session->isChecked($input)];
            if ('disabled' === $mutation) {
                $input->setAttribute('disabled', '');
            } elseif ('checked' === $mutation) {
                $session->setChecked($input, false);
            } else {
                $input->remove();
                if ('removed-render' === $mutation) {
                    $session->render();
                }
            }
        }, $input);
        $session->on('change', static function ($event) use ($input, $mutation, &$events): void {
            $events[] = ['change', $input->isConnected, $input->hasAttribute('disabled'), $mutation];
        }, $input);
        $bubbled = [];
        $session->on('change', static function ($event) use (&$bubbled): void {
            $bubbled[] = $event->target;
        });
        $session->activate($input);
        $this->assertSame([['input', true], ['change', !str_starts_with($mutation, 'removed'), 'disabled' === $mutation, $mutation]], $events);
        $this->assertSame(str_starts_with($mutation, 'removed') ? [] : [$input], $bubbled);
        if ('checked' === $mutation) {
            $this->assertFalse($session->isChecked($input));
        }
    }

    public static function provideInputMutations(): iterable
    {
        foreach (['checkbox', 'radio'] as $type) {
            foreach (['disabled', 'removed', 'removed-render', 'checked'] as $mutation) {
                yield $type.' '.$mutation => [$type, $mutation];
            }
        }
    }

    public function testReentrantRadioActivationCompletesBeforeTheFirstChange()
    {
        $session = new HtmlRenderer()->createSession('<input id="a" type="radio" name="size"><input id="b" type="radio" name="size">', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $a = $document->getElementById('a');
        $b = $document->getElementById('b');
        $events = [];
        foreach ([$a, $b] as $target) {
            foreach (['input', 'change'] as $type) {
                $session->on($type, static function ($event) use (&$events, $session): void {
                    $events[] = [$event->type, $event->target->id, $session->isChecked($event->target)];
                }, $target);
            }
        }
        $session->on('input', static fn () => $session->activate($b), $a);
        $session->activate($a);
        $this->assertSame([['input', 'a', true], ['input', 'b', true], ['change', 'b', true], ['change', 'a', false]], $events);
        $this->assertFalse($session->isChecked($a));
        $this->assertTrue($session->isChecked($b));
    }

    public function testUnsubscribingDuringInputRemovesThePendingChangeListener()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $events = [];
        $unsubscribe = $session->on('change', static function () use (&$events): void {
            $events[] = 'change';
        }, $input);
        $session->on('input', static function () use ($input, $session, $unsubscribe): void {
            $unsubscribe();
            $input->remove();
            $session->render();
        }, $input);
        $session->activate($input);
        $this->assertSame([], $events);
    }

    public function testCancelledClickDoesNotToggleOrDispatchControlEvents()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $events = [];
        $session->on('click', static fn ($event) => $event->preventDefault());
        foreach (['input', 'change'] as $type) {
            $session->on($type, static function ($event) use (&$events): void {
                $events[] = $event->type;
            });
        }
        $session->activate($input);
        $this->assertFalse($session->isChecked($input));
        $this->assertSame([], $events);
    }

    public function testDetachedSubtreeKeepsCurrentAncestorChangeListenersDuringReentrantRendering()
    {
        $session = new HtmlRenderer()->createSession('<section><input type="checkbox"></section>', new RenderingContext(160, 64));
        $section = $session->getDocument()->querySelector('section');
        $input = $section->querySelector('input');
        $events = [];
        $session->on('input', static function () use ($section, $session): void {
            $section->remove();
            $session->render();
        }, $input);
        $session->on('change', static function () use (&$events): void {
            $events[] = 'target';
        }, $input);
        $session->on('change', static function () use (&$events): void {
            $events[] = 'section';
        }, $section);
        $session->on('change', static function () use (&$events): void {
            $events[] = 'document';
        });
        $session->activate($input);
        $this->assertSame(['target', 'section'], $events);
    }

    public function testThrowingInputListenerReleasesDetachedTargetListeners()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $weak = \WeakReference::create($input);
        $session->on('input', static function () use ($input, $session): void {
            $input->remove();
            $session->render();
            throw new \RuntimeException('listener');
        }, $input);
        try {
            $session->activate($input);
            $this->fail('The listener exception must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('listener', $exception->getMessage());
        }
        unset($input, $exception);
        $session->render();
        gc_collect_cycles();
        $this->assertNull($weak->get());
    }
}
