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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class CollapsibleWhitespaceLineTest extends TestCase
{
    public function testOverflowingCollapsibleSpaceDoesNotCreateAnEmptyLineBetweenAtomicItems()
    {
        $space = new Box(null, 'inline', [], [], " \n ");
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [new Box(null, 'inline-block', ['width' => '24px', 'height' => '16px', 'vertical-align' => 'top']), $space, new Box(null, 'inline-block', ['width' => '24px', 'height' => '16px', 'vertical-align' => 'top'])]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 24, 100);
        $this->assertSame(32.0, $fragment->bounds->height);
        $this->assertSame([0.0, 16.0], \array_map(static fn ($child): float => $child->bounds->y, $fragment->children));
        $this->assertSame(" \n ", $space->text);
    }

    public function testPreservedAndDecoratedSpacesStillParticipateInLineLayout()
    {
        foreach ([['white-space' => 'pre'], ['white-space' => 'pre-wrap'], ['white-space' => 'break-spaces'], ['background-color' => 'red']] as $spaceStyle) {
            $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [
                new Box(null, 'inline-block', ['width' => '24px', 'height' => '16px', 'vertical-align' => 'top']),
                new Box(null, 'inline', $spaceStyle, [], ' '),
                new Box(null, 'inline-block', ['width' => '24px', 'height' => '16px', 'vertical-align' => 'top']),
            ]);
            $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 24, 100);
            $this->assertSame(isset($spaceStyle['background-color']) ? 32.0 : 48.0, $fragment->bounds->height);
            if (isset($spaceStyle['background-color'])) {
                $this->assertSame([0.0, 16.0], [$fragment->children[0]->bounds->y, $fragment->children[2]->bounds->y]);
            }
            $this->assertCount(3, $fragment->children);
        }
    }

    public function testPreLineCarriageReturnsRemainSegmentBreaks()
    {
        foreach (["\r", "\r\n", "\n"] as $segmentBreak) {
            $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [
                new Box(null, 'inline-block', ['width' => '24px', 'height' => '16px', 'vertical-align' => 'top']),
                new Box(null, 'inline', ['white-space' => 'pre-line'], [], $segmentBreak),
                new Box(null, 'inline-block', ['width' => '24px', 'height' => '16px', 'vertical-align' => 'top']),
            ]);
            $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 24, 100);
            $this->assertSame(48.0, $fragment->bounds->height);
            $this->assertCount(3, $fragment->children);
        }
    }

    public function testNativeTextMutationPreservesPreLineSegmentBreaksAndSourceIdentity()
    {
        foreach ([24, 48, 64] as $width) {
            foreach (['pre-line', 'normal'] as $whiteSpace) {
                foreach (["\r", "\r\n", "\n"] as $segmentBreak) {
                    $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>main{width:'.$width.'px;font-size:16px;line-height:16px}i{display:inline-block;width:24px;height:16px;vertical-align:top}span{white-space:'.$whiteSpace.'}</style><main><i></i><span></span><i></i></main>');
                    $span = $document->querySelector('span');
                    $text = $document->createTextNode($segmentBreak);
                    $span->appendChild($text);
                    $source = $document->saveHtml();
                    $result = (new HtmlRenderer())->render($document, new RenderingContext($width, 100, null, null, null, null, [], ''));
                    $breaks = 'pre-line' === $whiteSpace || $width < 64;
                    $this->assertSame($breaks ? 32.0 : 16.0, $result->getLayout()->bounds->height);
                    $items = $document->querySelectorAll('i');
                    $first = $result->getBounds($items[0])[0];
                    $second = $result->getBounds($items[1])[0];
                    $this->assertSame($first->y + ($breaks ? 16.0 : 0.0), $second->y);
                    if ($breaks) {
                        $this->assertSame($first->x, $second->x);
                    } else {
                        $this->assertGreaterThan($first->x + 24.0, $second->x);
                    }
                    $this->assertSame(24.0, $second->width);
                    $this->assertSame($text, $span->firstChild);
                    $this->assertSame($segmentBreak, $text->data);
                    $this->assertSame($source, $document->saveHtml());
                }
            }
        }
    }

    public function testSpaceAfterMultilineAtomicContentCollapsesAtTheNewLine()
    {
        $provider = new class implements ReplacedContentInterface {
            public function getIntrinsicSize(): IntrinsicSize
            {
                return new IntrinsicSize(8, 64, 16);
            }

            public function layout(float $width, float $availableHeight): ContentLayout
            {
                return new ContentLayout(ceil(64 / $width) * 16, new DisplayList());
            }
        };
        foreach (['normal', 'nowrap', 'pre-line'] as $whiteSpace) {
            foreach ([' ', "\t", "\f", "\r", "\r\n", "\n"] as $separator) {
                $text = new Box(null, 'inline', ['white-space' => $whiteSpace], [], $separator.'Z');
                $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [
                    new Box(null, 'inline', [], [], 'A'),
                    new Box(null, 'inline', ['max-width' => '100%', 'vertical-align' => 'top'], [], null, null, null, null, null, null, null, $provider),
                    $text,
                ]);
                $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 24, 200);
                $operations = array_values(array_filter((new Painter())->paint($fragment)->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
                $this->assertSame(['A', 'Z'], array_column($operations, 'text'));
                $this->assertSame([0.0, 0.0], array_column($operations, 'x'));
                $segmentBreak = 'pre-line' === $whiteSpace && strpbrk($separator, "\r\n");
                $this->assertSame([0.0, $segmentBreak ? 80.0 : 64.0], array_column($operations, 'y'));
                $this->assertSame($separator.'Z', $text->text);
            }
        }
    }

    public function testGeneratedTabCollapsesAtTheBeginningOfItsLine()
    {
        $html = '<style>p{width:24px;font-size:16px;line-height:16px}i{display:inline-block;width:24px;height:48px;vertical-align:top}span::before{content:"\\9 Z"}</style><p><i></i><span></span></p>';
        $result = (new HtmlRenderer())->render($html, new RenderingContext(24, 200, null, null, null, null, [], ''));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['Z'], array_column($text, 'text'));
        $this->assertSame([0.0], array_column($text, 'x'));
        $this->assertSame([48.0], array_column($text, 'y'));
    }

    public function testDescendantPreservedWhitespaceAndNonBreakingSpacesAreNotTrimmed()
    {
        foreach (['pre', 'pre-wrap', 'break-spaces'] as $whiteSpace) {
            $leaf = new Box(null, 'inline', ['white-space' => $whiteSpace], [], ' Z');
            $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [
                new Box(null, 'inline-block', ['width' => '24px', 'height' => '16px', 'vertical-align' => 'top']),
                new Box(null, 'inline', [], [$leaf]),
            ]);
            $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 24, 100);
            $text = array_values(array_filter((new Painter())->paint($fragment)->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
            $this->assertSame([' Z'], array_column($text, 'text'));
            $this->assertSame(' Z', $leaf->text);
        }
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [new Box(null, 'inline', [], [], "\u{00A0}Z")]);
        $text = array_values(array_filter((new Painter())->paint((new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 24, 100))->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(["\u{00A0}Z"], array_column($text, 'text'));
    }

    public function testNestedInlineContinuationPreservesItsSameLineSeparator()
    {
        $leaf = new Box(null, 'inline', [], [], ' C');
        $box = new Box(null, 'block', ['font-size' => '16px', 'line-height' => '16px'], [
            new Box(null, 'inline', [], [], 'A '),
            new Box(null, 'inline-block', ['width' => '40px', 'height' => '16px', 'vertical-align' => 'top']),
            new Box(null, 'inline', [], [$leaf]),
        ]);
        $fragment = (new LayoutEngine(new MonospaceTextMeasurer()))->layout($box, 80, 100);
        $text = array_values(array_filter((new Painter())->paint($fragment)->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['A ', ' C'], array_column($text, 'text'));
        $this->assertSame([0.0, 56.0], array_column($text, 'x'));
        $this->assertSame([0.0, 0.0], array_column($text, 'y'));
        $this->assertSame(' C', $leaf->text);
    }

    public function testNestedWhitespaceKeepsItsSourceBoundsAndPointerTarget()
    {
        foreach (['span', 'a href="#x"', 'span style="text-decoration:underline"'] as $tag) {
            $name = strtok($tag, ' ');
            $result = (new HtmlRenderer())->render('<style>p{margin:0;font-size:16px;line-height:16px}</style><p>A<'.$tag.' id="gap"> </'.$name.'>B</p>', new RenderingContext(100, 100, null, null, null, null, [], ''));
            $element = $result->getDocument()->querySelector('#gap');
            $bounds = $result->getBounds($element);
            $this->assertCount(1, $bounds);
            $this->assertSame([8.0, 0.0, 8.0, 16.0], [$bounds[0]->x, $bounds[0]->y, $bounds[0]->width, $bounds[0]->height]);
            $this->assertSame($element, $result->getElementAt(12, 8));
            $this->assertSame(' ', $element->firstChild->textContent);
            $this->assertContains(' ', array_column($result->getDisplayList()->getOperations(), 'text'));
        }
    }
}
