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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

class PlacementReuseTest extends TestCase
{
    public function testParagraphsMovedByContentAboveThemAreDrawnWhereTheyNowAre()
    {
        $session = $this->warm('<div id="top"></div><p>First paragraph</p><p>Second <a href="#">link</a></p>');
        $this->document($session)->getElementById('top')->innerHTML = '<p>Inserted</p><p>Another</p>';
        $this->assertLikeAFreshSession($session);
    }

    public function testChangedTextIsLaidOutAgain()
    {
        $session = $this->warm('<p id="changed">Short</p><p>Kept</p>');
        $this->document($session)->getElementById('changed')->firstChild->data = 'A much longer text that wraps over several lines in the narrow viewport';
        $this->assertLikeAFreshSession($session);
    }

    public function testAChangedDescendantStyleIsLaidOutAgain()
    {
        $session = $this->warm('<style>.wide{letter-spacing:4px}</style><p>Text <span id="span">inside</span></p><p>Kept</p>');
        $this->document($session)->getElementById('span')->setAttribute('class', 'wide');
        $this->assertLikeAFreshSession($session);
    }

    public function testANarrowerAncestorLaysItsParagraphsOutAgain()
    {
        $session = $this->warm('<style>.narrow{width:90px}</style><div id="outer"><div><p>Text that wraps differently in a narrower parent</p></div></div>');
        $this->document($session)->getElementById('outer')->setAttribute('class', 'narrow');
        $this->assertLikeAFreshSession($session);
    }

    public function testParagraphsMovedSidewaysAreDrawnWhereTheyNowAre()
    {
        $session = $this->warm('<style>#outer{width:180px}#outer>div{width:150px}.indented{padding-left:24px}</style><div id="outer"><div><p>Text</p></div></div>');
        $this->document($session)->getElementById('outer')->setAttribute('class', 'indented');
        $this->assertLikeAFreshSession($session);
    }

    public function testTheDirectionOfTheParentPlacesParagraphsOfAnotherDirection()
    {
        $session = $this->warm('<style>.rtl{direction:rtl}</style><div id="parent"><p style="direction:ltr;width:60px">Text</p></div>');
        $this->document($session)->getElementById('parent')->setAttribute('class', 'rtl');
        $this->assertLikeAFreshSession($session);
    }

    public function testPlaintextParagraphsKeepTheirDirection()
    {
        $session = $this->warm('<p id="changed">Before</p><p style="unicode-bidi:plaintext">אבג abc</p>');
        $this->document($session)->getElementById('changed')->firstChild->data = 'Changed';
        $this->assertLikeAFreshSession($session);
    }

    public function testInitialLettersKeepTheirSize()
    {
        $session = $this->warm('<style>p::first-letter{initial-letter:2}</style><p id="changed">Before</p><p>Initial letter</p>');
        $this->document($session)->getElementById('changed')->firstChild->data = 'Changed';
        $this->assertLikeAFreshSession($session);
    }

    public function testParagraphsOfATransformedParentFollowTheTransform()
    {
        $session = $this->warm('<style>.moved{transform:translate(12px, 8px)}</style><div id="parent"><p>Text</p><p>More</p></div>');
        $this->document($session)->getElementById('parent')->setAttribute('class', 'moved');
        $this->assertLikeAFreshSession($session);
    }

    public function testBlocksInsideInlineBoxesAreLaidOutWithTheirLine()
    {
        $session = $this->warm('<p id="changed">Before</p><div><span>Start<div>Block</div>End</span></div>');
        $this->document($session)->getElementById('changed')->firstChild->data = 'Changed';
        $this->assertLikeAFreshSession($session);
    }

    public function testAParentStyleThatChildrenDoNotInheritIsLaidOutAgain()
    {
        $session = $this->warm('<style>.columns{display:flex}</style><div id="parent"><p>One</p><p>Two</p></div>');
        $this->document($session)->getElementById('parent')->setAttribute('class', 'columns');
        $this->assertLikeAFreshSession($session);
    }

    public function testFloatsInsideAParagraphStillPushTheContentAfterIt()
    {
        $session = $this->warm('<p>Text<span style="float:left;width:40px;height:100px"></span></p><p id="after">Text after the float wraps beside it</p>');
        $this->document($session)->getElementById('after')->firstChild->data = 'Changed text after the float still wraps beside it';
        $this->assertLikeAFreshSession($session);
    }

    public function testPositionedDescendantsAreStillPlaced()
    {
        $session = $this->warm('<div style="position:relative"><p>Text<span style="position:absolute;left:100px;top:50px">Moved</span></p><p id="after">After</p></div>');
        $this->document($session)->getElementById('after')->firstChild->data = 'Changed';
        $this->assertLikeAFreshSession($session);
    }

    public function testInsertedElementsKeepThePaintOrderOfTheElementsAfterThem()
    {
        $session = $this->warm('<style>p{margin:-8px 0 0;background:#00f}.inserted{background:#ff0}</style><p>First</p><p id="next">Next</p><p>Last</p>');
        $document = $this->document($session);
        foreach (['One', 'Two'] as $text) {
            $inserted = $document->createElement('p');
            $inserted->setAttribute('class', 'inserted');
            $inserted->textContent = $text;
            $document->getElementById('next')->before($inserted);
        }
        $this->assertLikeAFreshSession($session);
    }

    public function testUnchangedParagraphsOfAScrollContainerAreNotMeasuredAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 100, $measurer, null, new PlacementReuseLayoutMetrics(), null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 40)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>p{margin:0}</style><div style="height:60px;overflow:auto"><p id="changed">Changed</p>'.$paragraphs.'</div>', $context);
        $session->render();
        $measurer->texts = [];
        $session->invalidate();
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        self::assertNotContains('Paragraph 40', $measurer->texts);
        self::assertContains('Changed again', $measurer->texts);
    }

    public function testTheFirstChangeDoesNotMeasureUnchangedParagraphsAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        self::assertNotContains('Paragraph 10', $measurer->texts);
        self::assertContains('Changed again', $measurer->texts);
    }

    public function testTheFirstScrollDoesNotMeasureTheParagraphsOfTheScrollContainerAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 100, $measurer, null, new PlacementReuseLayoutMetrics(), null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 40)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>p{margin:0}</style><div id="port" style="height:60px;overflow:auto">'.$paragraphs.'</div>', $context);
        $session->render();
        $measurer->texts = [];
        $session->scroll($session->getDocument()->getElementById('port'), 0, 100);
        $operations = $session->render()->getDisplayList()->getOperations();
        self::assertNotContains('Paragraph 40', $measurer->texts);
        $fresh = (new HtmlRenderer())->createSession('<!doctype html><style>p{margin:0}</style><div id="port" style="height:60px;overflow:auto">'.$paragraphs.'</div>', new RenderingContext(200, 100, new PlacementReuseMeasurer(), null, new PlacementReuseLayoutMetrics(), null, [], null, [], null, null, null, false, true));
        $fresh->scroll($fresh->getDocument()->getElementById('port'), 0, 100);
        self::assertSame($fresh->render()->getDisplayList()->getOperations(), $operations);
    }

    public function testUnchangedParagraphsBesideAFlexContainerAreNotMeasuredAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><nav style="display:flex"><a href="#">One</a><a href="#">Two</a></nav><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $session->invalidate();
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        self::assertNotContains('Paragraph 10', $measurer->texts);
        self::assertContains('Changed again', $measurer->texts);
    }

    public function testParagraphsWithTheSameStyleGetEqualFragmentStyles()
    {
        $layout = $this->session('<p id="first">First <a href="#one">link</a></p><p id="second">Second <a href="#two">link</a></p>')->render()->getLayout();
        $styles = [];
        $stack = [$layout];
        while ($stack) {
            $fragment = array_pop($stack);
            if ($fragment->node instanceof \Dom\Element && \in_array($fragment->node->localName, ['p', 'a'], true)) {
                $styles[$fragment->node->localName][] = $fragment->style;
            }
            array_push($stack, ...$fragment->children);
        }
        self::assertCount(2, $styles['p']);
        self::assertCount(2, $styles['a']);
        self::assertSame($styles['p'][0], $styles['p'][1]);
        self::assertSame($styles['a'][0], $styles['a'][1]);
    }

    private function warm(string $html): RenderSession
    {
        $session = $this->session($html);
        $session->render();
        $session->invalidate();
        $session->render();
        $session->invalidate();

        return $session;
    }

    private function assertLikeAFreshSession(RenderSession $session): void
    {
        $session->invalidate();
        self::assertSame($this->operations($this->session($this->document($session)->saveHtml())), $this->operations($session));
    }

    private function session(string $html, ?RenderingContext $context = null): RenderSession
    {
        return (new HtmlRenderer())->createSession(str_starts_with($html, '<!DOCTYPE') ? $html : '<!doctype html>'.$html, $context ?? new RenderingContext(200, 300));
    }

    private function document(RenderSession $session): \Dom\HTMLDocument
    {
        return $session->getDocument();
    }

    private function operations(RenderSession $session): array
    {
        return $session->render()->getDisplayList()->getOperations();
    }
}

class PlacementReuseMeasurer implements TextMeasurerInterface
{
    public array $texts = [];

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $this->texts[] = $text;

        return (new MonospaceTextMeasurer())->measure($text, $font);
    }
}

class PlacementReuseLayoutMetrics implements LayoutMetricsInterface
{
    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        return $length;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 8;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        return $lengths;
    }
}
