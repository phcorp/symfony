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
use Symfony\Component\HtmlRenderer\Event\DocumentEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class ControlActivationBoundaryTest extends TestCase
{
    #[DataProvider('provideAlreadyCheckedRadios')]
    public function testAlreadyCheckedRadioOnlyDispatchesClick(bool $clear, bool $cancel, bool $expected)
    {
        $session = new HtmlRenderer()->createSession('<input type="radio" name="g" checked>', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $events = [];
        foreach (['click', 'input', 'change'] as $type) {
            $session->on($type, static function ($event) use (&$events): void {
                $events[] = $event->type;
            }, $input);
        }
        $session->on('click', static function ($event) use ($session, $input, $clear, $cancel): void {
            self::assertTrue($session->isChecked($input));
            if ($clear) {
                $session->setChecked($input, false);
            }
            if ($cancel) {
                $event->preventDefault();
            }
        }, $input);
        $session->activate($input);
        $this->assertSame(['click'], $events);
        $this->assertSame($expected, $session->isChecked($input));
        $this->assertTrue($input->hasAttribute('checked'));
    }

    public static function provideAlreadyCheckedRadios(): iterable
    {
        yield 'allow unchanged' => [false, false, true];
        yield 'cancel unchanged' => [false, true, true];
        yield 'allow cleared' => [true, false, false];
        yield 'cancel cleared' => [true, true, true];
    }

    #[DataProvider('provideTypes')]
    public function testRecursiveActivationOfTheSameControlIsIgnored(string $type)
    {
        $session = new HtmlRenderer()->createSession('<input type="'.$type.'">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $events = [];
        $nested = false;
        $session->on('click', static function () use ($session, $input, &$events, &$nested): void {
            $events[] = 'click';
            if (!$nested) {
                $nested = true;
                $session->activate($input);
            }
        }, $input);
        foreach (['input', 'change'] as $typeName) {
            $session->on($typeName, static function ($event) use (&$events): void {
                $events[] = $event->type;
            }, $input);
        }
        $session->activate($input);
        $this->assertSame(['click', 'input', 'change'], $events);
        $this->assertTrue($session->isChecked($input));
    }

    public static function provideTypes(): iterable
    {
        yield 'checkbox' => ['checkbox'];
        yield 'radio' => ['radio'];
    }

    #[DataProvider('provideLabels')]
    public function testLabelsForwardActivationAndCancellationToTheSemanticControl(string $type, string $cancel, array $expectedEvents, bool $expectedChecked)
    {
        $session = new HtmlRenderer()->createSession('<label for="s">Label</label><input id="s" type="'.$type.'">', new RenderingContext(160, 64));
        $document = $session->getDocument();
        $label = $document->querySelector('label');
        $input = $document->getElementById('s');
        $events = [];
        $session->on('click', static function ($event) use (&$events, $cancel): void {
            $events[] = 'label';
            if ('label' === $cancel) {
                $event->preventDefault();
            }
        }, $label);
        $session->on('click', static function ($event) use ($session, $input, &$events, $cancel): void {
            $events[] = 'click';
            self::assertTrue($session->isChecked($input));
            if ('input' === $cancel) {
                $event->preventDefault();
            }
        }, $input);
        foreach (['input', 'change'] as $typeName) {
            $session->on($typeName, static function ($event) use (&$events): void {
                $events[] = $event->type;
            }, $input);
        }
        $session->activate($label);
        $this->assertSame($expectedEvents, $events);
        $this->assertSame($expectedChecked, $session->isChecked($input));
    }

    public static function provideLabels(): iterable
    {
        foreach (['checkbox', 'radio'] as $type) {
            yield $type.' allow' => [$type, 'none', ['label', 'click', 'input', 'change'], true];
            yield $type.' cancel control' => [$type, 'input', ['label', 'click'], false];
            yield $type.' cancel label' => [$type, 'label', ['label'], false];
        }
    }

    public function testCancelledCheckedCheckboxRestoresItsPreviousValueAndKeepsDirtyCheckedness()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox" checked>', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $session->on('click', static function ($event) use ($session, $input): void {
            self::assertFalse($session->isChecked($input));
            $event->preventDefault();
        }, $input);
        $session->activate($input);
        $this->assertTrue($session->isChecked($input));
        $input->removeAttribute('checked');
        $session->render();
        $this->assertTrue($session->isChecked($input));
    }

    public function testDispatchingAnEventDoesNotInvokeTheSeparateDefaultActivationApi()
    {
        $session = new HtmlRenderer()->createSession('<input type="checkbox">', new RenderingContext(160, 64));
        $input = $session->getDocument()->querySelector('input');
        $session->dispatch(new DocumentEvent('click', $input));
        $this->assertFalse($session->isChecked($input));
        $session->activate($input);
        $this->assertTrue($session->isChecked($input));
    }
}
