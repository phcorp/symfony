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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedDocumentStructureTest extends TestCase
{
    public function testDocumentsLargerThanTheLimitAreRefused()
    {
        $renderer = new HtmlRenderer(100);
        $this->assertInstanceOf(\Dom\HTMLDocument::class, $renderer->createSession(str_repeat('a', 100), new RenderingContext(100, 100))->getDocument());
        $this->expectException(\LengthException::class);
        $renderer->createSession(str_repeat('a', 101), new RenderingContext(100, 100));
    }

    public function testSingleRootElementKeepsItsNativeIdentity()
    {
        $document = new HtmlRenderer()->createSession('<section id="main"></section>', new RenderingContext(100, 100))->getDocument();
        $section = $document->body->firstElementChild;
        $this->assertInstanceOf(\Dom\HTMLElement::class, $section);
        $this->assertSame('main', $section->id);
        $this->assertSame(['section', ['id' => 'main']], [$section->localName, self::attributes($section)]);
        $this->assertSame($section, $document->getElementById('main'));
    }

    public function testHtmlAndBodyKeepTheirAttributes()
    {
        $document = new HtmlRenderer()->createSession('<!DOCTYPE html><html lang="fr" class="page"><body dir="rtl"><p>x</p></body></html>', new RenderingContext(100, 100))->getDocument();
        $this->assertSame(['lang' => 'fr', 'class' => 'page'], self::attributes($document->documentElement));
        $this->assertSame(['dir' => 'rtl'], self::attributes($document->body));
    }

    public function testFullDocumentKeepsItsTitleStyleAndText()
    {
        $session = new HtmlRenderer()->createSession('<!DOCTYPE html><html><head><title>T</title><style>p { color: red }</style></head><body><p>x</p></body></html>', new RenderingContext(100, 100));
        $document = $session->getDocument();
        $paragraph = $document->body->firstElementChild;
        $this->assertInstanceOf(\Dom\HTMLElement::class, $paragraph);
        $this->assertSame('p', $paragraph->localName);
        $this->assertSame('x', $paragraph->textContent);
        $this->assertSame('T', $document->title);
        $result = $session->render();
        $this->assertSame('red', $result->getComputedStyle($paragraph)['color']);
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertCount(1, $text);
        $this->assertSame('x', $text[0]['text']);
        $this->assertSame('#ff0000', $text[0]['color']);
    }

    public function testTheIdsTheParserLeftUnmarkedSurviveRemovingTheFirstDuplicate()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p id="a">b</p><div><p id="a">c</p></div>', \LIBXML_NOERROR);
        $second = $document->querySelector('div p');
        $second->setIdAttribute('id', false);
        new HtmlRenderer()->createSession($document, new RenderingContext(100, 100));
        $document->getElementById('a')->remove();
        $this->assertSame($second, $document->getElementById('a'));
    }

    public function testTheRootIdTheParserLeftUnmarkedSurvivesRemovingTheDuplicate()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html id="x"><body><div id="x"></div></body></html>', \LIBXML_NOERROR);
        $root = $document->documentElement;
        $root->setIdAttribute('id', false);
        new HtmlRenderer()->createSession($document, new RenderingContext(100, 100));
        $document->querySelector('div')->remove();
        $this->assertSame($root, $document->getElementById('x'));
    }

    private static function attributes(\Dom\Element $element): array
    {
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }

        return $attributes;
    }
}
