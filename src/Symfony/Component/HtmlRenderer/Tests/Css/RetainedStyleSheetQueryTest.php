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
use Symfony\Component\HtmlRenderer\Css\Selector;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedStyleSheetQueryTest extends TestCase
{
    public function testStructureChangesRematch()
    {
        $document = $this->document('tui-text:last-child { color: red }', '<tui-root><tui-text class="x">a</tui-text></tui-root>');
        $root = $document->querySelector('tui-root');
        $text = $root->firstElementChild;
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 160));
        $this->assertSame('red', $session->render()->getComputedStyle($text)['color']);
        $last = $document->createElement('tui-text');
        $last->textContent = 'b';
        $root->appendChild($last);
        $result = $session->render();
        $this->assertSame('#000000', $result->getComputedStyle($text)['color']);
        $resolver = new StyleResolver();
        $resolver->resolve($document, 160, 160);
        $this->assertSame([], $resolver->getCascadeRecord($text)['declarations']);
        $this->assertSame('red', $result->getComputedStyle($last)['color']);
        $root->removeChild($last);
        $this->assertSame('red', $session->render()->getComputedStyle($text)['color']);
    }

    public function testRootPseudoClass()
    {
        $document = $this->document(':root { color: red } tui-text:root { color: blue }', '<tui-root><tui-text class="x">a</tui-text></tui-root>');
        $text = $document->querySelector('tui-text');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame('red', $result->getComputedStyle($document->documentElement)['color']);
        $this->assertSame('red', $result->getComputedStyle($text)['color']);
        $this->assertFalse($text->matches(':root'));
    }

    public function testQuerySelectorAll()
    {
        $document = $this->document('', '<tui-root><tui-text class="item">a</tui-text><div><tui-text class="item">b</tui-text></div></tui-root>');
        $root = $document->querySelector('tui-root');
        $a = $root->firstElementChild;
        $box = $root->lastElementChild;
        $b = $box->firstElementChild;
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 160));
        $session->render();
        $this->assertSame([$a, $b], iterator_to_array($document->querySelectorAll('.item'), false));
        $this->assertSame([$b], iterator_to_array($document->querySelectorAll('tui-root > div > .item'), false));
        $this->assertSame([$b], iterator_to_array($box->querySelectorAll('.item'), false));
        $this->assertSame([$a, $b], iterator_to_array(Selector::queryAll($document, 'tui-text:first-child, .item'), false));
        $this->assertSame($source, $document->saveHtml());
    }

    public function testQuerySelectorAllOnAnotherTree()
    {
        $document = $this->document('', '<tui-root><tui-text class="item">a</tui-text></tui-root>');
        $a = $document->querySelector('tui-root')->firstElementChild;
        $this->assertSame([$a], iterator_to_array($document->querySelectorAll('.item'), false));
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 160));
        $this->assertSame($document, $session->getDocument());
        $session->render();
        $this->assertSame([$a], iterator_to_array($session->getDocument()->querySelectorAll('.item'), false));
    }

    public function testQuerySelectorAllInAPartOfTheTree()
    {
        $document = $this->document('tui-root > .item { color: red }', '<tui-root><div class="sub"><tui-text class="item">a</tui-text></div></tui-root>');
        $root = $document->querySelector('tui-root');
        $sub = $root->firstElementChild;
        $a = $sub->firstElementChild;
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 160));
        $session->render();
        $b = $document->createElement('tui-text');
        $b->setAttribute('class', 'item');
        $b->textContent = 'b';
        $sub->appendChild($b);
        $this->assertSame([$a, $b], iterator_to_array($sub->querySelectorAll('.item'), false));
        $this->assertSame('#000000', $session->render()->getComputedStyle($b)['color']);
        $resolver = new StyleResolver();
        $resolver->resolve($document, 160, 160);
        $this->assertSame([], $resolver->getCascadeRecord($b)['declarations']);
        $this->assertSame([$root], iterator_to_array($document->querySelectorAll('tui-root'), false));
        $this->assertSame($root, $sub->parentNode);
    }

    public function testQuerySelectorAllBetweenAChangeAndTheNextCascade()
    {
        $document = $this->document('.item:last-child { color: red }', '<tui-root><tui-text class="item">a</tui-text><tui-text class="item">b</tui-text></tui-root>');
        $root = $document->querySelector('tui-root');
        $a = $root->firstElementChild;
        $b = $root->lastElementChild;
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(160, 160));
        $this->assertSame('red', $session->render()->getComputedStyle($b)['color']);
        $root->removeChild($b);
        $this->assertSame([$a], iterator_to_array($document->querySelectorAll('.item'), false));
        $this->assertSame('red', $session->render()->getComputedStyle($a)['color']);
    }

    private function document(string $css, string $body): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style>'.$body);
    }
}
