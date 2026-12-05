<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class NativeNodeIdentityTest extends TestCase
{
    #[DataProvider('replacements')]
    public function testIdenticalMarkupReplacementKeepsCurrentNativeElementAndTextOwners(float $width, float $height, float $dpr, string $mode, bool $shadow)
    {
        $html = '<p id="p" style="color:red">Hello</p>';
        if ($shadow) {
            $html = '<div><template shadowrootmode="open">'.$html.'</template></div>';
        }
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr]));
        $document = $session->getDocument();
        $first = $session->render();
        $paragraph = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('p' === $element->id) {
                $paragraph = $element;
                break;
            }
        }
        self::assertNotNull($paragraph);
        for ($iteration = 0; $iteration < 3; ++$iteration) {
            $previous = $session->render();
            $text = $paragraph->firstChild;
            self::assertInstanceOf(\Dom\Text::class, $text);
            $style = $previous->getComputedStyle($paragraph);
            $bounds = $previous->getBounds($text);
            $source = $document->saveHtml();
            $root = $paragraph->parentNode;
            $markup = $document->saveHtml($root);
            if ('element' === $mode) {
                $replacement = $document->createElement('p');
                $replacement->id = 'p';
                $replacement->setAttribute('style', 'color:red');
                $replacement->textContent = 'Hello';
                $paragraph->replaceWith($replacement);
                $paragraph = $replacement;
            } elseif ('textContent' === $mode) {
                $paragraph->textContent = 'Hello';
            } else {
                $text->replaceWith($document->createTextNode('Hello'));
            }
            self::assertSame($source, $document->saveHtml());
            self::assertSame($markup, $document->saveHtml($root));
            $current = $session->render();
            self::assertNotSame($previous, $current);
            self::assertSame($style, $current->getComputedStyle($paragraph));
            self::assertNotSame([], $current->getBounds($paragraph->firstChild));
            self::assertEquals($bounds, $current->getBounds($paragraph->firstChild));
            self::assertSame([], $current->getBounds($text));
            self::assertTrue($session->containsElement($paragraph));
            self::assertSame($current, $session->render());
            self::assertSame($bounds, $previous->getBounds($text));
        }
        self::assertNotSame($first, $session->render());
    }

    public function testARealNoOpOnTheExistingNativeTextNodeRetainsTheFrame()
    {
        $session = (new HtmlRenderer())->createSession('<p style="color:red">Hello</p>', new RenderingContext(390, 844));
        $paragraph = $session->getDocument()->querySelector('p');
        $text = $paragraph->firstChild;
        self::assertInstanceOf(\Dom\Text::class, $text);
        $result = $session->render();
        $attribute = $paragraph->getAttributeNode('style');
        $paragraph->setAttribute('style', 'color:red');
        self::assertSame($attribute, $paragraph->getAttributeNode('style'));
        $text->data = 'Hello';
        self::assertSame($text, $paragraph->firstChild);
        self::assertSame($result, $session->render());
    }

    public function testReplacingAnIdenticalFormControlDropsItsOldLiveValueAndFocus()
    {
        $session = (new HtmlRenderer())->createSession('<div id="host"><input id="field" value="default"></div>', new RenderingContext(390, 844));
        $document = $session->getDocument();
        $host = $document->getElementById('host');
        $old = $document->getElementById('field');
        $session->setValue($old, 'edited');
        $session->focus($old, true);
        $previous = $session->render();
        $source = $document->saveHtml();
        $host->innerHTML = $host->innerHTML;
        $field = $document->querySelector('#field');
        self::assertInstanceOf(\Dom\Element::class, $field);
        self::assertNotSame($old, $field);
        self::assertSame($source, $document->saveHtml());
        $result = $session->render();
        self::assertNotSame($previous, $result);
        self::assertNotSame([], $result->getBounds($field));
        self::assertSame([], $result->getBounds($old));
        self::assertSame('default', $session->getValue($field));
        self::assertNull($session->getFocusedElement());
        $texts = array_column(array_filter($result->getDisplayList()->getOperations(), static fn ($operation) => 'text' === $operation['type']), 'text');
        self::assertContains('default', $texts);
        self::assertNotContains('edited', $texts);
    }

    #[DataProvider('treeKinds')]
    public function testReorderingIdenticalNativeElementsRefreshesTheirStyleAndGeometry(bool $shadow)
    {
        $html = '<style>p:nth-of-type(1){color:red}p:nth-of-type(2){color:blue}</style><p>Same</p><p>Same</p>';
        if ($shadow) {
            $html = '<div><template shadowrootmode="open">'.$html.'</template></div>';
        }
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(390, 844));
        $before = $session->render();
        $paragraph = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('p' === $element->localName) {
                $paragraph = $element;
                break;
            }
        }
        self::assertNotNull($paragraph);
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $root = $paragraph->parentNode;
        $markup = $document->saveHtml($root);
        self::assertSame('red', $before->getComputedStyle($paragraph)['color']);
        $y = $before->getBounds($paragraph)[0]->y;
        $root->appendChild($paragraph);
        self::assertSame($source, $document->saveHtml());
        self::assertSame($markup, $document->saveHtml($root));
        $after = $session->render();
        self::assertNotSame($before, $after);
        self::assertSame('blue', $after->getComputedStyle($paragraph)['color']);
        self::assertGreaterThan($y, $after->getBounds($paragraph)[0]->y);
        self::assertSame($after, $session->render());
    }

    #[DataProvider('treeKinds')]
    public function testAttributeNamespaceMutationWithIdenticalHtmlInvalidatesTheFrame(bool $shadow)
    {
        $html = '<svg><use xlink:href="#shape"></use></svg>';
        if ($shadow) {
            $html = '<div><template shadowrootmode="open">'.$html.'</template></div>';
        }
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(390, 844));
        $before = $session->render();
        $use = null;
        foreach ($session->getComposedElements() as [$element]) {
            if ('use' === $element->localName) {
                $use = $element;
                break;
            }
        }
        self::assertNotNull($use);
        $root = $use->parentNode;
        $source = $session->getDocument()->saveHtml($root);
        $use->removeAttributeNS('http://www.w3.org/1999/xlink', 'href');
        $use->setAttributeNS('urn:other', 'xlink:href', '#shape');
        self::assertSame($source, $session->getDocument()->saveHtml($root));
        self::assertSame('urn:other', $use->getAttributeNodeNS('urn:other', 'href')->namespaceURI);
        $after = $session->render();
        self::assertNotSame($before, $after);
        self::assertSame($after, $session->render());
    }

    public static function treeKinds(): iterable
    {
        yield 'document' => [false];
        yield 'shadow' => [true];
    }

    public static function replacements(): iterable
    {
        foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
            foreach ([1.0, 2.0] as $dpr) {
                foreach (['element', 'textContent', 'textNode'] as $mode) {
                    foreach ([false, true] as $shadow) {
                        yield $width.' '.$dpr.' '.$mode.' '.($shadow ? 'shadow' : 'document') => [$width, $height, $dpr, $mode, $shadow];
                    }
                }
            }
        }
    }
}
