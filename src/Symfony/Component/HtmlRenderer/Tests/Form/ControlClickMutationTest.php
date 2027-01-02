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

class ControlClickMutationTest extends TestCase
{
    #[DataProvider('provideClickMutations')]
    public function testClickMutationUsesTheCurrentControlTypeAndNativeGroup(string $type, string $mutation, bool $cancel, array $checked, array $expectedEvents)
    {
        $session = new HtmlRenderer()->createSession(
            '<!doctype html><form id="one"></form><form id="two"></form><label id="label" for="s">Label</label><input id="s" type="'
            .$type
            .'" name="g" form="one"><input id="l" type="radio" name="g" form="one" checked>'
            .'<input id="o" type="radio" name="other" form="one" checked>'
            .'<input id="n" type="radio" name="g" form="two" checked>'
            .'<input id="third" type="radio" name="g" form="one">',
            new RenderingContext(640, 240),
        );
        $document = $session->getDocument();
        $target = $document->getElementById('s');
        $nodes = \array_map($document->getElementById(...), ['s', 'l', 'o', 'n', 'third']);
        $events = [];
        $session->on('click', static function ($event) use ($session, $target, $document, $type, $mutation, $cancel, &$events): void {
            $events[] = $event->type;
            self::assertTrue($session->isChecked($target));
            switch ($mutation) {
                case 'disable': $target->setAttribute('disabled', '');
                    break;
                case 'remove': $target->remove();
                    break;
                case 'type-text': $target->setAttribute('type', 'text');
                    break;
                case 'type-other-check': $target->setAttribute('type', 'checkbox' === $type ? 'radio' : 'checkbox');
                    break;
                case 'name': $target->setAttribute('name', 'other');
                    break;
                case 'form': $target->setAttribute('form', 'two');
                    break;
                case 'empty-name': $target->setAttribute('name', '');
                    break;
                case 'select-third': $session->setChecked($document->getElementById('third'), true);
                    break;
                case 'old-peer-name': $document->getElementById('l')->setAttribute('name', 'other');
                    break;
                case 'old-peer-remove': $document->getElementById('l')->remove();
                    break;
            }
            if ($cancel) {
                $event->preventDefault();
            }
        }, $target);
        foreach (['input', 'change'] as $typeName) {
            $session->on($typeName, static function ($event) use (&$events): void {
                $events[] = $event->type;
            }, $target);
        }
        $session->activate($target);
        $this->assertSame($expectedEvents, $events);
        foreach ($nodes as $index => $node) {
            if (!$node->isConnected) {
                $this->assertFalse($session->containsElement($node));
                continue;
            }
            $this->assertSame($checked[$index], $session->isChecked($node), $node->id);
        }
        $this->assertFalse($target->hasAttribute('checked'));
        $this->assertTrue($nodes[1]->hasAttribute('checked'));
        $this->assertSame('type-text' === $mutation ? 'text' : ('type-other-check' === $mutation ? ('checkbox' === $type ? 'radio' : 'checkbox') : $type), $target->getAttribute('type'));
        $this->assertSame('name' === $mutation ? 'other' : ('empty-name' === $mutation ? '' : 'g'), $target->getAttribute('name'));
        $this->assertSame('form' === $mutation ? 'two' : 'one', $target->getAttribute('form'));
    }

    public static function provideClickMutations(): iterable
    {
        yield 'checkbox-disable-allow' => ['checkbox', 'disable', false, [true, true, true, true, false], ['click', 'input', 'change']];
        yield 'checkbox-disable-cancel' => ['checkbox', 'disable', true, [false, true, true, true, false], ['click']];
        yield 'checkbox-remove-allow' => ['checkbox', 'remove', false, [true, true, true, true, false], ['click']];
        yield 'checkbox-remove-cancel' => ['checkbox', 'remove', true, [false, true, true, true, false], ['click']];
        yield 'checkbox-type-text-allow' => ['checkbox', 'type-text', false, [true, true, true, true, false], ['click']];
        yield 'checkbox-type-text-cancel' => ['checkbox', 'type-text', true, [true, true, true, true, false], ['click']];
        yield 'checkbox-type-other-check-allow' => ['checkbox', 'type-other-check', false, [true, false, true, true, false], ['click', 'input', 'change']];
        yield 'checkbox-type-other-check-cancel' => ['checkbox', 'type-other-check', true, [false, false, true, true, false], ['click']];
        yield 'checkbox-name-allow' => ['checkbox', 'name', false, [true, true, true, true, false], ['click', 'input', 'change']];
        yield 'checkbox-name-cancel' => ['checkbox', 'name', true, [false, true, true, true, false], ['click']];
        yield 'checkbox-form-allow' => ['checkbox', 'form', false, [true, true, true, true, false], ['click', 'input', 'change']];
        yield 'checkbox-form-cancel' => ['checkbox', 'form', true, [false, true, true, true, false], ['click']];
        yield 'checkbox-empty-name-allow' => ['checkbox', 'empty-name', false, [true, true, true, true, false], ['click', 'input', 'change']];
        yield 'checkbox-empty-name-cancel' => ['checkbox', 'empty-name', true, [false, true, true, true, false], ['click']];
        yield 'checkbox-select-third-allow' => ['checkbox', 'select-third', false, [true, false, true, true, true], ['click', 'input', 'change']];
        yield 'checkbox-select-third-cancel' => ['checkbox', 'select-third', true, [false, false, true, true, true], ['click']];
        yield 'checkbox-old-peer-name-allow' => ['checkbox', 'old-peer-name', false, [true, true, false, true, false], ['click', 'input', 'change']];
        yield 'checkbox-old-peer-name-cancel' => ['checkbox', 'old-peer-name', true, [false, true, false, true, false], ['click']];
        yield 'checkbox-old-peer-remove-allow' => ['checkbox', 'old-peer-remove', false, [true, true, true, true, false], ['click', 'input', 'change']];
        yield 'checkbox-old-peer-remove-cancel' => ['checkbox', 'old-peer-remove', true, [false, true, true, true, false], ['click']];
        yield 'radio-disable-allow' => ['radio', 'disable', false, [true, false, true, true, false], ['click', 'input', 'change']];
        yield 'radio-disable-cancel' => ['radio', 'disable', true, [false, true, true, true, false], ['click']];
        yield 'radio-remove-allow' => ['radio', 'remove', false, [true, false, true, true, false], ['click']];
        yield 'radio-remove-cancel' => ['radio', 'remove', true, [true, false, true, true, false], ['click']];
        yield 'radio-type-text-allow' => ['radio', 'type-text', false, [true, false, true, true, false], ['click']];
        yield 'radio-type-text-cancel' => ['radio', 'type-text', true, [true, false, true, true, false], ['click']];
        yield 'radio-type-other-check-allow' => ['radio', 'type-other-check', false, [true, false, true, true, false], ['click', 'input', 'change']];
        yield 'radio-type-other-check-cancel' => ['radio', 'type-other-check', true, [false, false, true, true, false], ['click']];
        yield 'radio-name-allow' => ['radio', 'name', false, [true, false, false, true, false], ['click', 'input', 'change']];
        yield 'radio-name-cancel' => ['radio', 'name', true, [true, false, false, true, false], ['click']];
        yield 'radio-form-allow' => ['radio', 'form', false, [true, false, true, false, false], ['click', 'input', 'change']];
        yield 'radio-form-cancel' => ['radio', 'form', true, [true, false, true, false, false], ['click']];
        yield 'radio-empty-name-allow' => ['radio', 'empty-name', false, [true, false, true, true, false], ['click', 'input', 'change']];
        yield 'radio-empty-name-cancel' => ['radio', 'empty-name', true, [true, false, true, true, false], ['click']];
        yield 'radio-select-third-allow' => ['radio', 'select-third', false, [false, false, true, true, true], ['click']];
        yield 'radio-select-third-cancel' => ['radio', 'select-third', true, [false, true, true, true, false], ['click']];
        yield 'radio-old-peer-name-allow' => ['radio', 'old-peer-name', false, [true, false, true, true, false], ['click', 'input', 'change']];
        yield 'radio-old-peer-name-cancel' => ['radio', 'old-peer-name', true, [true, false, true, true, false], ['click']];
        yield 'radio-old-peer-remove-allow' => ['radio', 'old-peer-remove', false, [true, false, true, true, false], ['click', 'input', 'change']];
        yield 'radio-old-peer-remove-cancel' => ['radio', 'old-peer-remove', true, [true, false, true, true, false], ['click']];
    }
}
