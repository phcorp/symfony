<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmphasisMutationTest extends TestCase
{
    #[DataProvider('viewports')]
    public function testRetainedFramesMatchFreshRenderingAfterStyleTextAndViewportMutations(float $width, float $height, int $dpr)
    {
        $context = new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr.'dppx']);
        $session = new HtmlRenderer()->createSession('<!doctype html><style>*{margin:0}p{font:16px/16px monospace;width:80px}</style><p id="p">abc</p>', $context);
        $paragraph = $session->getDocument()->getElementById('p');
        $text = $paragraph->firstChild;
        $this->assertInstanceOf(\Dom\Text::class, $text);
        foreach (['', 'text-emphasis:circle', 'text-emphasis:circle;text-emphasis-position:under', 'font-size:23.5px;line-height:40px;text-emphasis:open triangle', 'text-emphasis:none', 'text-emphasis:circle;color:rgb(20,40,60);text-emphasis-color:blue'] as $index => $style) {
            $paragraph->setAttribute('style', $style);
            if (3 === $index) {
                $text->data = "日本 e\u{0301}abc";
            }
            $source = $session->getDocument()->saveHtml();
            $actual = $session->render();
            $freshSession = new HtmlRenderer()->createSession($source, $context);
            $fresh = $freshSession->render();
            $this->assertSame($fresh->getDisplayList()->getOperations(), $actual->getDisplayList()->getOperations());
            $this->assertEquals($fresh->getBounds($freshSession->getDocument()->getElementById('p')), $actual->getBounds($paragraph));
            $this->assertSame($fresh->getComputedStyle($freshSession->getDocument()->getElementById('p')), $actual->getComputedStyle($paragraph));
            $this->assertSame($source, $session->getDocument()->saveHtml());
            $this->assertSame($text, $paragraph->firstChild);
        }
        $context = $context->withViewport($width / 2 + 0.5, $height);
        $session->setContext($context);
        $freshSession = new HtmlRenderer()->createSession($session->getDocument()->saveHtml(), $context);
        $this->assertSame($freshSession->render()->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations());
    }

    public static function viewports(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1, 2] as $dpr) {
                yield [$width, $height, $dpr];
            }
        }
    }
}
