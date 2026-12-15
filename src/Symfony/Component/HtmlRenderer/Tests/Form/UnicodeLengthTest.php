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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class UnicodeLengthTest extends TestCase
{
    #[DataProvider('provideControls')]
    public function testMinimumLengthAllowsSupplementaryCharacters(string $tag, string $end)
    {
        $session = new HtmlRenderer()->createSession('<form><'.$tag.' name="text" minlength="3">'.$end.'</form>', new RenderingContext(320, 160));
        $control = $session->getDocument()->querySelector($tag);
        $form = $session->getDocument()->querySelector('form');
        $session->focus($control);
        $session->handleKey(new KeyboardEvent('Text', '😀'));
        $this->assertNull($session->submit($form));

        $session->handleKey(new KeyboardEvent('Text', 'a'));

        $this->assertSame(['text' => '😀a'], $session->submit($form)?->values);
    }

    #[DataProvider('provideControls')]
    public function testMaximumLengthPreservesWholeSupplementaryCharacters(string $tag, string $end)
    {
        $session = new HtmlRenderer()->createSession('<form><'.$tag.' name="text" maxlength="3">'.$end.'</form>', new RenderingContext(320, 160));
        $control = $session->getDocument()->querySelector($tag);
        $session->focus($control);
        $session->handleKey(new KeyboardEvent('Text', '😀😀a'));

        $this->assertSame('😀', $session->getValue($control));
        $this->assertSame([1, 1], $session->getTextSelection($control));
        $this->assertSame(['text' => '😀'], $session->submit($session->getDocument()->querySelector('form'))?->values);
    }

    public static function provideControls(): iterable
    {
        yield 'input' => ['input', ''];
        yield 'textarea' => ['textarea', '</textarea>'];
    }

    public function testCompletionDisappearsAtTheUtf16LengthLimit()
    {
        $session = new HtmlRenderer()->createSession('<input maxlength="2">', new RenderingContext(320, 160));
        $input = $session->getDocument()->querySelector('input');
        $session->setSuggestions($input, ['😀tail']);
        $session->focus($input);
        $session->handleKey(new KeyboardEvent('Text', '😀'));

        $this->assertNotContains('tail', array_column($session->render()->getDisplayList()->getOperations(), 'text'));
        $input->setAttribute('maxlength', '6');
        $this->assertContains('tail', array_column($session->render()->getDisplayList()->getOperations(), 'text'));
    }
}
