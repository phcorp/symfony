<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InitialLetterLayoutTest extends TestCase
{
    #[DataProvider('sizes')]
    public function testMissingInkMetricsUseTypographicBoundsAndPreserveBodyLineProgression(string $value, float $size, float $width, float $height, float $bodyOffset)
    {
        $text = 'Ruby letters begin this paragraph with several words that wrap into enough lines to surround the initial letter. More words follow to expose the end of its exclusion.';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0;width:240px}p::first-letter{initial-letter:'.$value.';color:red}</style><p>'.$text.'</p>');
        $paragraph = $document->querySelector('p');
        $node = $paragraph->firstChild;
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext(390, 844));
        $operations = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame('R', $operations[0]['text']);
        $this->assertEqualsWithDelta($size, $operations[0]['font-size'], 1e-9);
        $this->assertEqualsWithDelta($height, $operations[0]['baseline'], 1e-9);
        $this->assertSame('#ff0000', $operations[0]['color']);
        $bounds = $result->getBounds($node, 'first-letter');
        $this->assertNotEmpty($bounds);
        $this->assertEqualsWithDelta(0.0, $bounds[0]->x, 1e-9);
        $this->assertEqualsWithDelta(0.0, $bounds[0]->y, 1e-9);
        $this->assertEqualsWithDelta($width, $bounds[0]->width, 1e-9);
        $this->assertEqualsWithDelta($size, $bounds[0]->height, 1e-9);
        $this->assertStringStartsWith('uby', $operations[1]['text']);
        $this->assertEqualsWithDelta($width, $operations[1]['x'], 1e-9);
        $this->assertEqualsWithDelta($bodyOffset, $operations[1]['y'], 1e-9);
        $this->assertSame(16.0, $operations[1]['font-size']);
        $this->assertSame(preg_replace('/\s/u', '', $text), preg_replace('/\s/u', '', implode('', array_column($operations, 'text'))));
        $this->assertSame($node, $paragraph->firstChild);
        $this->assertSame($source, $document->saveHtml());
    }

    public function testAuthoredFontSizeAndLineHeightDoNotReplaceInitialLetterSizing()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0}p::first-letter{initial-letter:4;font-size:123px;line-height:200px;font-weight:bold}</style><p>Ruby letters</p>', new RenderingContext(390, 844));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertEqualsWithDelta(76.0, $text[0]['font-size'], 1e-9);
        $this->assertSame(700, $text[0]['font-weight']);
        $this->assertEqualsWithDelta(60.8, $text[0]['baseline'], 1e-9);
        $this->assertSame(0.0, $text[1]['y']);
    }

    public function testNoninheritedBlockValueDoesNotLeakIntoTheFirstLetter()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0;initial-letter:4}p::first-letter{color:red}</style><p>Ruby letters</p>', new RenderingContext(390, 844));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(16.0, $text[0]['font-size']);
        $this->assertSame(8.0, $text[1]['x']);
        $this->assertSame(0.0, $text[1]['y']);
    }

    public function testShortInitialDoesNotExcludeTextInTheFollowingParagraph()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0;width:240px}#initial::first-letter{initial-letter:4}</style><p id="initial">R</p><p>Tail follows the short paragraph.</p>', new RenderingContext(390, 844));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame('R', $text[0]['text']);
        $this->assertStringStartsWith('Tail', $text[1]['text']);
        $this->assertSame([0.0, 16.0], [$text[1]['x'], $text[1]['y']]);
    }

    public function testNestedFontDoesNotReplaceTheContainingBlockReferenceMetrics()
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0;width:240px}p::first-letter{initial-letter:4}</style><p><span style="font-size:24px">Ruby letters begin this paragraph</span> with other words.</p>', new RenderingContext(390, 844));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame('R', $text[0]['text']);
        $this->assertEqualsWithDelta(76.0, $text[0]['font-size'], 1e-9);
    }

    public function testInitialLetterDoesNotChangeTheDeclaredFloat()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0}p::first-letter{initial-letter:4}</style><p>Ruby letters</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(390, 844));
        $styles = [];
        $visit = static function ($fragment) use (&$visit, &$styles): void {
            if ('first-letter' === $fragment->pseudoElement) {
                $styles[] = $fragment->style['float'] ?? 'none';
            }
            foreach ($fragment->children as $child) {
                $visit($child);
            }
        };
        $visit($result->getLayout());
        $this->assertNotEmpty($styles);
        $this->assertSame(['none'], array_values(array_unique($styles)));
    }

    public function testStyleTextAndViewportChangesKeepNativeDocumentIdentity()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;font:16px/16px monospace}p{margin:0}p::first-letter{initial-letter:2}</style><p>Ruby letters begin this paragraph beside its initial.</p>');
        $textNode = $document->querySelector('p')->firstChild;
        $session = new HtmlRenderer()->createSession($document, new RenderingContext(390.5, 844.25));
        $operations = static fn ($result): array => array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertEqualsWithDelta(36.0, $operations($session->render())[0]['font-size'], 1e-9);
        $document->querySelector('style')->textContent .= 'p::first-letter{initial-letter:4}';
        $session->invalidate();
        $this->assertEqualsWithDelta(76.0, $operations($session->render())[0]['font-size'], 1e-9);
        $textNode->textContent = 'Bold letters begin this paragraph beside its initial.';
        $session->invalidate();
        $this->assertSame('B', $operations($session->render())[0]['text']);
        $session->setContext(new RenderingContext(213.25, 600.5));
        $result = $session->render();
        $this->assertSame(213.25, $result->getLayout()->bounds->width);
        $this->assertEqualsWithDelta(76.0, $operations($result)[0]['font-size'], 1e-9);
        $this->assertSame($document, $session->getDocument());
        $this->assertSame($textNode, $document->querySelector('p')->firstChild);
        $this->assertSame($result->getDisplayList()->getOperations(), $session->render()->getDisplayList()->getOperations());
    }

    public static function sizes(): iterable
    {
        yield 'one' => ['1', 16.0, 8.0, 12.8, 0.0];
        yield 'two' => ['2', 36.0, 18.0, 28.8, 0.0];
        yield 'three' => ['3', 56.0, 28.0, 44.8, 0.0];
        yield 'four' => ['4', 76.0, 38.0, 60.8, 0.0];
        yield 'fraction' => ['1.5', 26.0, 13.0, 20.8, 8.0];
        yield 'raised' => ['2 1', 36.0, 18.0, 28.8, 16.0];
        yield 'longer sink' => ['3 5', 56.0, 28.0, 44.8, 0.0];
    }
}
