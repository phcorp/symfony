<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class ButtonBoxSizingTest extends TestCase
{
    #[DataProvider('provideButtons')]
    public function testDefaultButtonSizingIncludesItsPaddingAndBorder(string $html)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>button,input{width:60px;padding:2px;border:1px solid}</style>'.$html, new RenderingContext(300, 200));
        $element = $session->getDocument()->getElementById('control');
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $this->assertSame(60.0, $result->getBounds($element)[0]->width);
        $this->assertSame('border-box', $result->getComputedStyle($element)['box-sizing'] ?? null);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('provideButtons')]
    public function testAuthorCanSelectContentBoxSizing(string $html)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>button,input{width:60px;padding:2px;border:1px solid;box-sizing:content-box}</style>'.$html, new RenderingContext(300, 200));
        $element = $session->getDocument()->getElementById('control');
        $result = $session->render();
        $this->assertSame('content-box', $result->getComputedStyle($element)['box-sizing']);
        $this->assertSame(66.0, $result->getBounds($element)[0]->width);
    }

    #[DataProvider('provideButtons')]
    public function testExplicitEmptyProfileDoesNotReceiveDocumentButtonDefaults(string $html)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>button,input{width:60px;padding:2px;border:1px solid}</style>'.$html, new RenderingContext(300, 200, null, null, null, null, [], ''));
        $element = $session->getDocument()->getElementById('control');
        $this->assertSame(66.0, $session->render()->getBounds($element)[0]->width);
    }

    public static function provideButtons(): iterable
    {
        yield 'button' => ['<button id="control">A</button>'];
        foreach (['button', 'submit', 'reset'] as $type) {
            yield $type.' input' => ['<input id="control" type="'.$type.'" value="A">'];
        }
    }
}
