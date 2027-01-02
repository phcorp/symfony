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

final class TextControlHitWitnessTest extends TestCase
{
    #[DataProvider('provideControls')]
    public function testTheHitWitnessCarriesOnlyThePositiveSemanticControlFact(string $tag, string $attributes, bool $textControl)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><'.$tag.' id="p" '.$attributes.' style="display:block;width:100px;height:20px"></'.$tag.'>', new RenderingContext(200, 80, null, null, null, null, [], ''));
        $result = $session->render();
        $hit = $result->getHitWitness(1, 1);
        $this->assertSame($textControl, $hit['text-control'] ?? false);
        if ($textControl) {
            $this->assertSame($session->getDocument()->querySelector('#p'), $hit['element']);
        } else {
            $this->assertArrayNotHasKey('text-control', $hit ?? []);
        }
    }

    public static function provideControls(): iterable
    {
        foreach (['text', 'search', 'email', 'tel', 'url', 'password', 'number', 'date', 'time', 'datetime-local', 'month', 'week', 'color', 'file', 'bogus'] as $type) {
            yield $type => ['input', 'type="'.$type.'"', true];
        }
        foreach (['hidden', 'checkbox', 'radio', 'button', 'submit', 'reset', 'image', 'range'] as $type) {
            yield $type => ['input', 'type="'.$type.'"', false];
        }
        yield 'readonly' => ['input', 'readonly', true];
        yield 'disabled' => ['input', 'disabled', true];
        yield 'textarea' => ['textarea', '', true];
        yield 'ordinary text' => ['p', '', false];
    }

    public function testTheSemanticFactUsesLiveSourceTypingLikeOtherHitEligibility()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><input id="p" style="width:100px;height:20px">', new RenderingContext(200, 80, null, null, null, null, [], ''));
        $result = $session->render();
        $element = $session->getDocument()->querySelector('#p');
        $this->assertTrue($result->getHitWitness(1, 1)['text-control']);
        $element->setAttribute('type', 'checkbox');
        $this->assertArrayNotHasKey('text-control', $result->getHitWitness(1, 1));
        $element->setAttribute('type', 'text');
        $this->assertTrue($result->getHitWitness(1, 1)['text-control']);
    }

    public function testTheExistingCapturedInputTypeIsNotReadAgain()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><input id="p" type="checkbox">', \LIBXML_NOERROR);
        $element = $document->querySelector('#p');
        $this->assertTrue(\Symfony\Component\HtmlRenderer\Form\ControlState::isTextControl($element, 'text'));
        $this->assertFalse(\Symfony\Component\HtmlRenderer\Form\ControlState::isTextControl($element, 'checkbox'));
    }

    public function testForeignInputNamesDoNotAcquireTheHtmlSemanticFact()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body></body>', \LIBXML_NOERROR);
        $element = $document->createElementNS('urn:foreign', 'input');
        $element->setAttribute('style', 'display:block;width:100px;height:20px');
        $document->body->appendChild($element);
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 80, null, null, null, null, [], ''));
        $this->assertSame($element, $result->getElementAt(1, 1));
        $this->assertArrayNotHasKey('text-control', $result->getHitWitness(1, 1));
    }
}
