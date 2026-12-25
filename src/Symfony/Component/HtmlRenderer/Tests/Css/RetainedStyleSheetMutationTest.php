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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Css\StylesheetLoaderInterface;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

final class RetainedStyleSheetMutationTest extends TestCase
{
    public function testFocusWithinAndHover()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.card:focus-within { color: red } tui-text:hover { color: blue } input:focus { font-weight: bold }</style><tui-root><div class="card"><input><tui-text>x</tui-text></div></tui-root>');
        $card = $document->querySelector('.card');
        $input = $card->firstElementChild;
        $text = $card->lastElementChild;
        $source = $document->saveHtml();
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(640, 384));
        $result = $session->render();
        $this->assertSame('#000000', $result->getComputedStyle($card)['color']);
        $this->assertSame('400', $result->getComputedStyle($input)['font-weight']);
        $this->assertNoAuthorDeclarations($document, $card, $input);
        $session->focus($input);
        $bounds = $session->render()->getBounds($text)[0];
        $this->assertSame($text, $session->handlePointerAt($bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2));
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($card)['color']);
        $this->assertSame('700', $result->getComputedStyle($input)['font-weight']);
        $this->assertSame('blue', $result->getComputedStyle($text)['color']);
        $session->focus(null);
        $session->handlePointerAt(-1, -1);
        $result = $session->render();
        $this->assertSame('#000000', $result->getComputedStyle($card)['color']);
        $this->assertSame('#000000', $result->getComputedStyle($text)['color']);
        $this->assertNoAuthorDeclarations($document, $card, $text);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testTheRulesOfAFewElementsFollowTheDocument()
    {
        $css = '.on { color: red } .ON.x, #first { color: blue } tui-text.on:hover { color: green } div .on, .x .on { font-weight: bold }';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><tui-root>'.str_repeat('<tui-text>t</tui-text>', 100).'</tui-root>');
        $texts = iterator_to_array($document->getElementsByTagName('tui-text'), false);
        $this->assertCount(100, $texts);
        $texts[0]->setAttribute('id', 'first');
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(640, 384));
        $result = $session->render();
        $this->assertSame('blue', $result->getComputedStyle($texts[0])['color']);
        $this->assertNoAuthorDeclarations($document, $texts[5]);
        $texts[5]->setAttribute('class', 'on');
        $texts[7]->setAttribute('class', 'On x');
        $texts[8]->setAttribute('class', 'ON x');
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($texts[5])['color']);
        $this->assertNoAuthorDeclarations($document, $texts[7]);
        $this->assertSame('blue', $result->getComputedStyle($texts[8])['color']);
        $this->assertSame('400', $result->getComputedStyle($texts[5])['font-weight']);
        $bounds = $result->getBounds($texts[5])[0];
        $this->assertSame($texts[5], $session->handlePointerAt($bounds->x + $bounds->width / 2, $bounds->y + $bounds->height / 2));
        $this->assertSame('green', $session->render()->getComputedStyle($texts[5])['color']);
        $texts[5]->removeAttribute('class');
        $this->assertSame('#000000', $session->render()->getComputedStyle($texts[5])['color']);
        $this->assertNoAuthorDeclarations($document, $texts[5]);
    }

    public function testAddingRulesRematches()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>.x { color: red }</style><tui-root><tui-text class="x">a</tui-text></tui-root>');
        $target = $document->querySelector('tui-text');
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(640, 384));
        $this->assertSame('red', $session->render()->getComputedStyle($target)['color']);
        $source = $document->createElement('style');
        $source->textContent = '.x { color: blue }';
        $document->head->appendChild($source);
        $this->assertSame('blue', $session->render()->getComputedStyle($target)['color']);
    }

    public function testImport()
    {
        $loader = new class implements StylesheetLoaderInterface {
            public array $loaded = [];

            public function load(string $href): string
            {
                $this->loaded[] = $href;

                return '.x { color: red }';
            }
        };
        $resources = new ResourceLoader($loader->load(...));
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>@import "app.css";</style><tui-root><tui-text class="x">a</tui-text></tui-root>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(640, 384, null, $resources));
        $this->assertSame('red', $result->getComputedStyle($document->querySelector('tui-text'))['color']);
        $this->assertSame(['app.css'], $loader->loaded);
    }

    public function testRulesOfNonAsciiClassesAndIdsApply()
    {
        $html = '<style>.café { color: #ff0000 } #été { color: #00ff00 } div.naïve > p { color: #0000ff }</style><p id="a" class="café">a</p><p id="été">b</p><div class="naïve"><p id="c">c</p></div>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(640, 384));
        $document = $session->getDocument();
        $result = $session->render();
        $this->assertSame('#ff0000', $result->getComputedStyle($document->getElementById('a'))['color']);
        $this->assertSame('#00ff00', $result->getComputedStyle($document->getElementById('été'))['color']);
        $this->assertSame('#0000ff', $result->getComputedStyle($document->getElementById('c'))['color']);
    }

    private function assertNoAuthorDeclarations(\Dom\HTMLDocument $document, \Dom\Element ...$elements): void
    {
        $resolver = new StyleResolver();
        $resolver->resolve($document, 640, 384);
        foreach ($elements as $element) {
            $this->assertSame([], array_filter($resolver->getCascadeRecord($element)['declarations'], static fn (array $declaration): bool => 'author' === $declaration['origin']));
        }
    }
}
