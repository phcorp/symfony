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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Geometry\Rect;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Fragment;
use Symfony\Component\HtmlRenderer\Paint\Painter;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class RenderingResultTest extends TestCase
{
    public function testClippedContentCannotReceivePointerInput()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div><button>Click</button></div>');
        $parent = $document->querySelector('div');
        $button = $document->querySelector('button');
        $fragment = new Fragment($parent, new Rect(0, 0, 10, 10), ['overflow' => 'hidden'], null, [new Fragment($button, new Rect(15, 0, 10, 10))]);
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, (new Painter())->paint($fragment));
        $this->assertNull($result->getElementAt(16, 2));
    }

    /**
     * Checked against Chrome 159's document.elementFromPoint().
     */
    public function testPointsOfTheViewportOutsideEveryBoxHitTheRootElement()
    {
        $style = '<style>body, p { margin: 0 } p { width: 100px }</style><p>a</p>';
        foreach ([
            '<!doctype html>'.$style => ['html', 'body', 'p', 'html', 'html'],
            '<!doctype html><html style="height: 100px; margin-top: 50px">'.$style => ['html', 'html', 'html', 'p', 'html'],
            '<!doctype html><html style="pointer-events: none">'.$style => ['html', 'html', 'html', 'html', 'html'],
            '<!doctype html><html style="visibility: hidden">'.$style => ['html', 'html', 'html', 'html', 'html'],
            '<!doctype html><html inert>'.$style => ['html', 'html', 'html', 'html', 'html'],
            '<!doctype html><body inert>'.$style => ['html', 'html', 'html', 'html', 'html'],
        ] as $html => $expected) {
            $result = new HtmlRenderer()->render($html, new RenderingContext(390, 300, null, null, null, new FontStyle('serif', 16, 18), [], ''));
            $this->assertSame($expected, \array_map(static fn (array $point): ?string => $result->getElementAt(...$point)?->localName, [[10, 290], [200, 5], [5, 5], [5, 55], [10, 299]]), $html);
            // and nothing past the viewport
            $this->assertNull($result->getElementAt(10, 301), $html);
        }
    }

    public function testTextHitResolvesToSemanticElementEvenOutsideItsBox()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><a>Link</a>');
        $anchor = $document->querySelector('a');
        $fragment = new Fragment($anchor, new Rect(0, 0, 10, 10), [], null, [new Fragment($anchor->firstChild, new Rect(0, 0, 20, 10), [], 'Link')]);
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, (new Painter())->paint($fragment));
        $this->assertSame($anchor, $result->getElementAt(16, 2));
    }

    public function testPointerEventsNoneAndHiddenElementsAreSkipped()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div><button>Click</button></div>');
        $parent = $document->querySelector('div');
        $button = $document->querySelector('button');
        foreach ([['pointer-events' => 'none'], ['visibility' => 'hidden']] as $style) {
            $fragment = new Fragment($parent, new Rect(0, 0, 10, 10), [], null, [new Fragment($button, new Rect(0, 0, 10, 10), $style)]);
            $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, (new Painter())->paint($fragment));
            $this->assertSame($parent, $result->getElementAt(2, 2));
        }
    }

    public function testPositionedStackOrderAgreesWithPainting()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div><button id="front">Front</button><button id="back">Back</button></div>');
        $parent = $document->querySelector('div');
        $front = $document->querySelector('#front');
        $back = $document->querySelector('#back');
        $fragment = new Fragment($parent, new Rect(0, 0, 20, 20), [], null, [new Fragment($front, new Rect(0, 0, 20, 20), ['position' => 'absolute', 'z-index' => '2'], 'Front'), new Fragment($back, new Rect(0, 0, 20, 20), ['position' => 'absolute', 'z-index' => '1'], 'Back')]);
        $list = (new Painter())->paint($fragment);
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, $list);
        $this->assertSame(['Back', 'Front'], array_column($list->getOperations(), 'text'));
        $this->assertSame($front, $result->getElementAt(2, 2));
    }

    public function testOverflowClipsOnlySpecifiedAxes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div><button>Click</button></div>');
        $parent = $document->querySelector('div');
        $button = $document->querySelector('button');
        $fragment = new Fragment($parent, new Rect(0, 0, 10, 10), ['overflow-x' => 'hidden', 'overflow-y' => 'visible'], null, [new Fragment($button, new Rect(0, 15, 5, 5))]);
        $list = (new Painter())->paint($fragment);
        $this->assertTrue($list->getOperations()[0]['clip-x']);
        $this->assertFalse($list->getOperations()[0]['clip-y']);
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, $list);
        $this->assertSame($button, $result->getElementAt(2, 16));
    }

    public function testBoundsIndexRetainsEveryFragmentAndEmptyHiddenNodes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><main><span id="visible">Visible</span><span id="hidden">Hidden</span></main>');
        $visible = $document->querySelector('#visible');
        $hidden = $document->querySelector('#hidden');
        $first = new Rect(1.25, 2.5, 5.5, 10.0);
        $second = new Rect(1.25, 12.5, 3.5, 10.0);
        $fragment = new Fragment($document->querySelector('main'), new Rect(0, 0, 20, 30), [], null, [new Fragment($visible, $first), new Fragment($visible, $second)]);
        $result = new RenderingResult($document, new \SplObjectStorage(), $fragment, (new Painter())->paint($fragment));
        $this->assertSame([], $result->getBounds($hidden));
        $this->assertSame([$first, $second], $result->getBounds($visible));
        $visible->remove();
        $this->assertSame([$first, $second], $result->getBounds($visible));
        $this->assertSame([], $result->getBounds($document));
        $this->assertSame([], $result->getBounds($hidden));
    }

    public function testATextHasOneBoxPerLine()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body, p { margin: 0 }</style><body style="width: 120px"><p>aaa bbb ccc ddd eee fff ggg</p><p>x <b>y</b></p><p>xxxxxxxxxxxxxxxxxxxx y</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''));
        $result = $session->render();
        [$wrapped, $short, $overflowing] = iterator_to_array($session->getDocument()->querySelectorAll('p'));

        // Each spans the 16px content area of the font, in the middle of its 20px line
        $this->assertEquals([new Rect(0, 2, 120, 16), new Rect(0, 22, 88, 16)], $result->getBounds($wrapped->firstChild));
        $this->assertEquals([new Rect(0, 42, 16, 16)], $result->getBounds($short->firstChild));
        $this->assertEquals([new Rect(0, 62, 160, 16), new Rect(0, 82, 8, 16)], $result->getBounds($overflowing->firstChild));
    }

    public function testATextStartingAtAFractionalOffsetHasOneBoxPerRun()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><body style="margin: 0"><div style="margin-left: 10.1px; width: 300px"><p style="margin: 0">If <em>default</em> is given, it is returned if the iterator is exhausted</p></div>', new RenderingContext(390, 200, null, null, null, null, [], ''));
        $result = $session->render();
        $bounds = $result->getBounds($session->getDocument()->querySelector('em')->nextSibling);

        // The space after the element, the rest of the first line, and the second line: the fragment that holds the
        // rest of the first line is not a box of its own, though its edge lands a rounding error away from its run's
        $this->assertCount(3, $bounds);
        // The margin of 10.1px is 10.09375px in Chrome's layout units of 1/64 pixel
        $this->assertEqualsWithDelta([98.09375, 1.6015625, 192.0, 16.0], [$bounds[1]->x, $bounds[1]->y, $bounds[1]->width, $bounds[1]->height], 1e-9);
    }

    public function testAFormControlIsOneBox()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><body style="margin: 0"><input value="ab"><select><option>x</option></select><textarea>t</textarea><input type="checkbox" checked>', new RenderingContext(390, 200, null, null, null, null, [], ''));
        $result = $session->render();

        // Like Element.getClientRects(), the text a control draws inside its box is not a box of the control
        foreach (['input', 'select', 'textarea', 'input[type=checkbox]'] as $selector) {
            $this->assertCount(1, $result->getBounds($session->getDocument()->querySelector($selector)), $selector);
        }
    }

    public function testAForcedBreakLiftedOutOfARelativelyPositionedBoxCountsItsOffsetsOnce()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><b><span>a<br>b</span></b>');
        $b = $document->querySelector('b');
        $span = $document->querySelector('span');
        $br = $document->querySelector('br');
        $painted = ['display' => 'inline', 'background-color' => 'red'];
        $relative = ['display' => 'inline', 'position' => 'relative', '-renderer-relative-y' => '15'];
        // The break the line lifted out of the span holds its offsets, as LineAlignment leaves it
        $fragment = new Fragment($document->body, new Rect(0, 0, 100, 40), ['display' => 'block'], null, [
            new Fragment($b, new Rect(0, 0, 10, 40), $painted, null, [
                new Fragment($span, new Rect(0, 15, 10, 20), $relative, null, [new Fragment($span->firstChild, new Rect(0, 15, 10, 20), [], 'a')]),
                new Fragment($br, new Rect(10, 15, 0, 20), ['display' => 'line-break', '-renderer-relative-x' => '0', '-renderer-relative-y' => '15']),
                new Fragment($span, new Rect(0, 35, 10, 20), $relative, null, [new Fragment($span->lastChild, new Rect(0, 35, 10, 20), [], 'b')]),
            ]),
        ]);
        $styles = new \SplObjectStorage();
        $styles[$b] = $painted;
        $styles[$span] = $relative;
        $styles[$br] = ['display' => 'inline'];
        $result = new RenderingResult($document, $styles, $fragment, (new Painter())->paint($fragment));

        $this->assertEquals([new Rect(0, 0, 10, 20), new Rect(0, 20, 10, 20)], $result->getBounds($b));
    }

    public function testABoxOfNoWidthJoinsTheLineOfTheLeafBeforeItOnlyWhenAlignedWithTheTopOrBottomOfTheLine()
    {
        $painted = ['display' => 'inline', 'background-color' => 'red'];
        $bounds = static function (string $align, Rect $empty, Rect $after) use ($painted): array {
            $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><span>a<i></i>b</span>');
            $span = $document->querySelector('span');
            $i = $document->querySelector('i');
            // One fragment of the span over two lines, as a box laid out as one fragment is
            $fragment = new Fragment($document->body, new Rect(0, 0, 100, 60), ['display' => 'block'], null, [
                new Fragment($span, new Rect(0, 0, 10, 60), $painted, null, [
                    new Fragment($span->firstChild, new Rect(0, 0, 10, 20), [], 'a'),
                    new Fragment($i, $empty, ['display' => 'inline', 'vertical-align' => $align]),
                    new Fragment($span->lastChild, $after, [], 'b'),
                ]),
            ]);
            $styles = new \SplObjectStorage();
            $styles[$span] = $painted;
            $styles[$i] = ['display' => 'inline', 'vertical-align' => $align];

            return (new RenderingResult($document, $styles, $fragment, (new Painter())->paint($fragment)))->getBounds($span);
        };

        // An empty box at the start of the second line is on that line, not on the one of the text before it
        $this->assertEquals([new Rect(0, 0, 10, 20), new Rect(0, 20, 10, 20)], $bounds('baseline', new Rect(0, 24, 0, 10), new Rect(0, 20, 10, 20)));
        // One aligned with the bottom of the line of that text is on it, wherever it lies
        $this->assertEquals([new Rect(0, 0, 10, 20), new Rect(0, 40, 8, 20)], $bounds('bottom', new Rect(10, 30, 0, 16), new Rect(0, 40, 8, 20)));
    }
}
