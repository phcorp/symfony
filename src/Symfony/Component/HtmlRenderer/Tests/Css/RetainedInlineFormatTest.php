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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedInlineFormatTest extends TestCase
{
    #[DataProvider('provideViewports')]
    public function testRepeatedInlineFormatsRetainTheirOwnersAndCounterEffects(int $width, int $height, int $resolution)
    {
        $html = '<style>p{counter-reset:n}span{counter-increment:n}b::before{content:counter(n)}</style><p id="p"><span>a</span><span>b</span><span>c</span><b></b></p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $paragraph = $document->getElementById('p');
        $elements = iterator_to_array($document->querySelectorAll('#p > *'));
        $result = $session->render();
        $text = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text');
        $this->assertSame('abc3', implode('', $text));
        $this->assertCount(4, $elements);
        $this->assertSame($result->getComputedStyle($elements[0]), $result->getComputedStyle($elements[1]));
        $this->assertSame($result->getComputedStyle($elements[1]), $result->getComputedStyle($elements[2]));
        foreach ($elements as $index => $element) {
            $this->assertSame($paragraph, $element->parentNode);
            $this->assertNotEmpty($result->getBounds($element));
            if (3 === $index) {
                $this->assertNotEmpty($result->getBounds($element, 'before'));
            } else {
                $this->assertSame([], $result->getBounds($element, 'before'));
            }
        }
        $fragments = [];
        $collect = static function (\Symfony\Component\HtmlRenderer\Layout\Fragment $fragment) use (&$collect, &$fragments, $elements): void {
            if ($fragment->node === $elements[0] || $fragment->node === $elements[1]) {
                $fragments[] = $fragment;
            }
            foreach ($fragment->children as $child) {
                $collect($child);
            }
        };
        $collect($result->getLayout());
        $this->assertNotEmpty($fragments);
        $original = $fragments[0]->style;
        try {
            new \ReflectionProperty($fragments[0], 'style')->setValue($fragments[0], ['letter-spacing' => '4px']);
            $this->fail('Inline presentation values must remain readonly.');
        } catch (\Error $error) {
            $this->assertStringContainsString('readonly property', $error->getMessage());
        }
        $this->assertSame($original, $fragments[0]->style);
        $this->assertSame($result, $session->render());
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideViewports')]
    public function testGeneratedAttributesAndNestedQuotesRemainOwnerSpecific(int $width, int $height, int $resolution)
    {
        $html = '<style>span::before{content:attr(data-label)}q{quotes:"[" "]" "(" ")"}</style><p id="p"><span data-label="A">a</span><span data-label="B">b</span><q>c<q>d</q>e</q></p>';
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $result = $session->render();
        $text = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation) => 'text' === $operation['type']), 'text');
        $this->assertSame('AaBb[c(d)e]', implode('', $text));
        foreach ($document->querySelectorAll('span') as $index => $element) {
            $bounds = $result->getBounds($element, 'before');
            $this->assertNotEmpty($bounds);
            $owned = [];
            foreach ($result->getDisplayList() as $operation) {
                // Its box spans the ascent and descent of its font on the line the text is drawn on
                if ('text' === $operation['type'] && $operation['x'] === $bounds[0]->x && $operation['y'] <= $bounds[0]->y && $bounds[0]->y < $operation['y'] + $bounds[0]->height) {
                    $owned[] = $operation['text'];
                }
            }
            $this->assertContains(0 === $index ? 'A' : 'B', $owned);
        }
        $this->assertSame($result, $session->render());
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideViewports(): iterable
    {
        foreach ([[390, 844], [768, 1024], [1440, 900]] as [$width, $height]) {
            foreach ([1, 2] as $resolution) {
                yield $width.'x'.$height.'@'.$resolution => [$width, $height, $resolution];
            }
        }
    }
}
