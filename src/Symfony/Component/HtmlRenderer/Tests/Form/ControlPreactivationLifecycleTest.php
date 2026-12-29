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

class ControlPreactivationLifecycleTest extends TestCase
{
    #[DataProvider('provideNestedActivations')]
    public function testNestedActivationFinishesBeforeOuterCancellation(string $type, bool $cancel, array $expectedEvents, array $expectedChecked)
    {
        $session = new HtmlRenderer()->createSession('<input id="s" type="'.$type.'" name="g"><input id="l" type="radio" name="g" checked><input id="third" type="radio" name="g">', new RenderingContext(320, 100));
        $document = $session->getDocument();
        $target = $document->getElementById('s');
        $peer = $document->getElementById('l');
        $third = $document->getElementById('third');
        $events = [];
        foreach ([$target, $third] as $input) {
            foreach (['click', 'input', 'change'] as $typeName) {
                $session->on($typeName, static function ($event) use (&$events): void {
                    $events[] = [$event->type, $event->target->id];
                }, $input);
            }
        }
        $session->on('click', static function ($event) use ($session, $third, $cancel): void {
            $session->activate($third);
            if ($cancel) {
                $event->preventDefault();
            }
        }, $target);
        $session->activate($target);
        $this->assertSame($expectedEvents, $events);
        $this->assertSame($expectedChecked, \array_map($session->isChecked(...), [$target, $peer, $third]));
    }

    public static function provideNestedActivations(): iterable
    {
        yield 'checkbox allow' => ['checkbox', false, [['click', 's'], ['click', 'third'], ['input', 'third'], ['change', 'third'], ['input', 's'], ['change', 's']], [true, false, true]];
        yield 'checkbox cancel' => ['checkbox', true, [['click', 's'], ['click', 'third'], ['input', 'third'], ['change', 'third']], [false, false, true]];
        yield 'radio allow' => ['radio', false, [['click', 's'], ['click', 'third'], ['input', 'third'], ['change', 'third']], [false, false, true]];
        yield 'radio cancel' => ['radio', true, [['click', 's'], ['click', 'third'], ['input', 'third'], ['change', 'third']], [false, true, false]];
    }

    #[DataProvider('provideTypeChanges')]
    public function testChangingToSubmitUsesTheExistingFormSubmissionDefaultAction(string $type, bool $cancel)
    {
        $session = new HtmlRenderer()->createSession('<form id="f"><input id="s" name="action" type="'.$type.'"></form>', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $input = $document->getElementById('s');
        $events = [];
        $session->on('click', static function ($event) use ($input, $cancel): void {
            $input->setAttribute('type', 'submit');
            if ($cancel) {
                $event->preventDefault();
            }
        }, $input);
        foreach (['input', 'change', 'submit'] as $typeName) {
            $session->on($typeName, static function ($event) use (&$events): void {
                $events[] = $event->type;
            });
        }
        $submission = $session->activate($input);
        if ($cancel) {
            $this->assertNull($submission);
            $this->assertSame([], $events);
        } else {
            $this->assertNotNull($submission);
            $this->assertSame($input, $submission->submitter);
            $this->assertSame(['submit'], $events);
        }
        $this->assertTrue($session->isChecked($input));
        $this->assertFalse($input->hasAttribute('checked'));
    }

    public static function provideTypeChanges(): iterable
    {
        foreach (['checkbox', 'radio'] as $type) {
            yield $type.' allow' => [$type, false];
            yield $type.' cancel' => [$type, true];
        }
    }

    public function testClickListenerRemovalDoesNotSendControlEventsAndReleasesItsTarget()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $weak = \WeakReference::create($input);
        $events = [];
        foreach (['input', 'change'] as $type) {
            $session->on($type, static function ($event) use (&$events): void {
                $events[] = $event->type;
            }, $input);
        }
        $session->on('click', static function () use ($session, $input): void {
            $input->remove();
            $session->render();
        }, $input);
        $session->activate($input);
        $this->assertSame([], $events);
        unset($input);
        gc_collect_cycles();
        $this->assertNull($weak->get());
    }

    public function testThrowingClickListenerReleasesTheActivationGuard()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $unsubscribe = $session->on('click', static function (): void {
            throw new \RuntimeException('click');
        }, $input);
        try {
            $session->activate($input);
            $this->fail('The click listener exception must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('click', $exception->getMessage());
        }
        $unsubscribe();
        $events = [];
        $session->on('click', static function () use (&$events): void {
            $events[] = 'click';
        }, $input);
        $session->activate($input);
        $this->assertSame(['click'], $events);
        $this->assertFalse($session->isChecked($input));
    }

    public function testInvalidationListenerExceptionReleasesThePreclickGuard()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $session->render();
        $unsubscribe = $session->onInvalidation(static function (): void {
            throw new \RuntimeException('invalidate');
        });
        try {
            $session->activate($input);
            $this->fail('The invalidation listener exception must propagate.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('invalidate', $exception->getMessage());
        }
        $unsubscribe();
        $events = [];
        $session->on('click', static function () use (&$events): void {
            $events[] = 'click';
        }, $input);
        $session->activate($input);
        $this->assertSame(['click'], $events);
        $this->assertFalse($session->isChecked($input));
    }

    public function testOversizedClickMutationFailsBeforeSourceNormalizationAndReleasesTheGuard()
    {
        $session = new HtmlRenderer(1024)->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $input = $document->querySelector('input');
        $excess = $document->createTextNode(str_repeat('x', 2048));
        $radios = [];
        for ($index = 0; $index < 2; ++$index) {
            $radio = $document->createElement('input');
            $radio->setAttribute('type', 'radio');
            $radio->setAttribute('name', 'oversized');
            $radio->setAttribute('checked', '');
            $radios[] = $radio;
        }
        $unsubscribe = $session->on('click', static fn () => $document->body->append(...[...$radios, $excess]), $input);
        try {
            $session->activate($input);
            $this->fail('The oversized source must be rejected.');
        } catch (\LengthException $exception) {
            $this->assertSame('The document exceeds the configured size limit.', $exception->getMessage());
        }
        $this->assertTrue($session->isChecked($radios[0]));
        $this->assertTrue($session->isChecked($radios[1]));
        $excess->remove();
        foreach ($radios as $radio) {
            $radio->remove();
        }
        $unsubscribe();
        $events = [];
        $session->on('click', static function () use (&$events): void {
            $events[] = 'click';
        }, $input);
        $session->activate($input);
        $this->assertSame(['click'], $events);
        $this->assertFalse($session->isChecked($input));
    }

    #[DataProvider('provideCheckables')]
    public function testTemporaryRemovalDuringClickRetainsCheckednessThroughReentrantRendering(string $type)
    {
        $session = new HtmlRenderer()->createSession('<input id="s" type="'.$type.'" name="g">', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $input = $document->getElementById('s');
        $events = [];
        $session->on('click', static function () use ($session, $document, $input): void {
            self::assertTrue($session->isChecked($input));
            $input->remove();
            $session->render();
            $document->body->append($input);
        }, $input);
        foreach (['input', 'change'] as $typeName) {
            $session->on($typeName, static function ($event) use (&$events, $session, $input): void {
                $events[] = [$event->type, $session->isChecked($input)];
            }, $input);
        }
        $session->activate($input);
        $this->assertSame([['input', true], ['change', true]], $events);
        $this->assertTrue($session->isChecked($input));
        $this->assertSame($input, $document->querySelector('#s'));
        $this->assertFalse($input->hasAttribute('checked'));
    }

    public static function provideCheckables(): iterable
    {
        yield 'checkbox' => ['checkbox'];
        yield 'radio' => ['radio'];
    }
}
