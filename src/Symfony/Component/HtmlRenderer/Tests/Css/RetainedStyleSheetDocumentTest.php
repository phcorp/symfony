<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedStyleSheetDocumentTest extends TestCase
{
    public function testEqualStylesheetSourcesKeepTheirDocumentOrderAndIdentity()
    {
        $red = '.x { color: red }';
        $blue = '.x { color: blue }';
        $session = new HtmlRenderer()->createSession('<style>'.$red.'</style><style>'.$blue.'</style><style>'.$red.'</style><p class="x">X</p>', new RenderingContext(200, 100));
        $document = $session->getDocument();
        $element = $document->querySelector('p');
        $sheets = iterator_to_array($document->querySelectorAll('style'), false);
        $source = $document->saveHtml();
        $this->assertSame([$red, $blue, $red], \array_map(static fn (\Dom\Element $sheet): string => $sheet->textContent, $sheets));
        $this->assertSame('red', $session->render()->getComputedStyle($element)['color']);
        $this->assertSame($source, $document->saveHtml());
        $parent = $sheets[2]->parentNode;
        $sheets[2]->remove();
        $this->assertSame('blue', $session->render()->getComputedStyle($element)['color']);
        $this->assertSame($element, $document->querySelector('p'));
        $parent->appendChild($sheets[2]);
        $this->assertSame('red', $session->render()->getComputedStyle($element)['color']);
        $this->assertSame($sheets, iterator_to_array($document->querySelectorAll('style'), false));
        $this->assertSame($source, $document->saveHtml());
    }

    public function testHostLoadingStateAndNativeDisabledStateKeepTheirAuthoredRules()
    {
        $css = '.x:loading { color: red } .x:enabled { font-weight: bold } .x:disabled { opacity: .5 }';
        $session = new HtmlRenderer()->createSession('<style>'.$css.'</style><input class="x">', new RenderingContext(200, 100, null, null, null, null, [], ''));
        $document = $session->getDocument();
        $element = $document->querySelector('input');
        $source = $document->saveHtml();
        $this->assertSame('700', $session->render()->getComputedStyle($element)['font-weight']);
        $session->setState($element, 'loading');
        $this->assertSame($source, $document->saveHtml());
        $element->setAttribute('disabled', '');
        $result = $session->render();
        $style = $result->getComputedStyle($element);
        $this->assertSame('red', $style['color']);
        $this->assertNotSame('700', $style['font-weight'] ?? '400');
        $this->assertSame(.5, (float) $style['opacity']);
        $groups = array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'push-opacity' === $operation['type']);
        $this->assertContains(.5, array_column($groups, 'opacity'));
        $element->removeAttribute('disabled');
        $this->assertSame('700', $session->render()->getComputedStyle($element)['font-weight']);
        $session->setState($element, 'loading', false);
        $this->assertNotSame('red', $session->render()->getComputedStyle($element)['color']);
        $this->assertSame($source, $document->saveHtml());
    }
}
