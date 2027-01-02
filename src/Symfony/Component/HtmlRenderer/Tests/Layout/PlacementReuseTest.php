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
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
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
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 40)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>p{margin:0}</style><div style="height:60px;overflow:auto"><p id="changed">Changed</p>'.$paragraphs.'</div>', $context);
        $session->render();
        $measurer->texts = [];
        $session->invalidate();
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        $this->assertNotContains('Paragraph 40', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
    }

    public function testTheFirstChangeDoesNotMeasureUnchangedParagraphsAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        $this->assertNotContains('Paragraph 10', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
    }

    public function testRunningTransitionsDoNotMeasureUnchangedParagraphsAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>#changed{transition:color 1s linear} .on{color:red}</style><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $session->getDocument()->getElementById('changed')->setAttribute('class', 'on');
        $session->render();
        $measurer->texts = [];
        $session->advance(0.25);
        $session->render();
        $session->advance(0.25);
        $session->render();
        $this->assertNotContains('Paragraph 10', $measurer->texts);
    }

    public function testContainerQueriesDoNotMeasureUnchangedParagraphsAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>aside{container-type:inline-size} @container (min-width: 100px){.card{color:blue}}</style><aside><div class="card">Card</div></aside><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $session->invalidate();
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        $this->assertNotContains('Paragraph 10', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
    }

    public function testScrollButtonsDoNotMeasureUnchangedParagraphsAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.list{overflow:auto;height:40px} .list::scroll-button(down){content:"v"} .list::scroll-button(down):disabled{color:gray}</style><div class="list"><p>One</p><p>Two</p><p>Three</p></div><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $session->invalidate();
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        $this->assertNotContains('Paragraph 10', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
    }

    public function testScrollButtonsFollowTheScrollOfReusedPlacements()
    {
        $html =
            '<!doctype html><style>.list{overflow:auto;height:80px}'
            .' .list::scroll-button(down){content:"v";color:blue}'
            .' .list::scroll-button(down):disabled{color:gray;padding-left:9px}'
            .' .list::scroll-button(up){content:"^";color:blue} .list::scroll-button(up):disabled{color:gray}'
            .'</style><div class="list"><p>One</p><p>Two</p><p>Three</p><p>Four</p></div>'
            .'<p id="changed">Changed</p><p>Paragraph</p>';
        $context = new RenderingContext(200, 300, null, null, null, null, [], null, [], null, null, null, false, true);
        $session = (new HtmlRenderer())->createSession($html, $context);
        $session->render();
        $list = $session->getDocument()->querySelector('.list');
        foreach ([[0.0, 500.0], [0.0, 0.0], [0.0, 30.0]] as [$x, $y]) {
            $session->scroll($list, $x, $y);
            $session->render();
            $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed at '.$y;
            $session->invalidate();
            $operations = $session->render()->getDisplayList()->getOperations();

            $fresh = (new HtmlRenderer())->createSession($session->getDocument()->saveHtml(), $context);
            $fresh->render();
            $fresh->scroll($fresh->getDocument()->querySelector('.list'), $x, $y);
            $this->assertEquals($fresh->render()->getDisplayList()->getOperations(), $operations, 'Scrolled to '.$y);
        }
    }

    public function testAFrameInsideALayoutTransitionIsDrawnLikeTheSameMomentLaidOutAnew()
    {
        $html = '<!doctype html><style>#grown{transition:padding 1s linear} .on{padding:12px}</style><p id="grown">Grown</p><p>After</p>';
        $session = $this->warm($html);
        $session->getDocument()->getElementById('grown')->setAttribute('class', 'on');
        $session->render();
        $session->advance(0.25);
        $session->render();
        $session->advance(0.25);
        $operations = $session->render()->getDisplayList()->getOperations();

        // A hyphenator keeps a session from reusing placements: it lays every frame out anew
        $fresh = (new HtmlRenderer())->createSession($html, new RenderingContext(200, 300, hyphenator: new class implements HyphenatorInterface {
            public function hyphenate(string $word, string $language): array
            {
                return [];
            }
        }));
        $fresh->render();
        $fresh->getDocument()->getElementById('grown')->setAttribute('class', 'on');
        $fresh->render();
        $fresh->advance(0.5);
        $this->assertEquals($fresh->render()->getDisplayList()->getOperations(), $operations);
    }

    public function testTheFirstScrollDoesNotMeasureTheParagraphsOfTheScrollContainerAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 100, $measurer, null, new PlacementReuseLayoutMetrics(), null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 40)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>p{margin:0}</style><div id="port" style="height:60px;overflow:auto">'.$paragraphs.'</div>', $context);
        $session->render();
        $measurer->texts = [];
        $session->scroll($session->getDocument()->getElementById('port'), 0, 100);
        $operations = $session->render()->getDisplayList()->getOperations();
        $this->assertNotContains('Paragraph 40', $measurer->texts);
        $fresh = (new HtmlRenderer())->createSession('<!doctype html><style>p{margin:0}</style><div id="port" style="height:60px;overflow:auto">'.$paragraphs.'</div>', new RenderingContext(200, 100, new PlacementReuseMeasurer(), null, new PlacementReuseLayoutMetrics(), null, [], null, [], null, null, null, false, true));
        $fresh->scroll($fresh->getDocument()->getElementById('port'), 0, 100);
        $this->assertSame($fresh->render()->getDisplayList()->getOperations(), $operations);
    }

    public function testUnchangedParagraphsBesideAFlexContainerAreNotMeasuredAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><nav style="display:flex"><a href="#">One</a><a href="#">Two</a></nav><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $session->invalidate();
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->invalidate();
        $session->render();
        $this->assertNotContains('Paragraph 10', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
    }

    public function testUnchangedTablesAreNotMeasuredAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(300, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $rows = implode('', \array_map(static fn (int $index): string => '<tr><td>Cell '.$index.'</td><td>Other</td></tr>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>.changed p{color:red}</style><table border="1">'.$rows.'</table>', $context);
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->body->classList->add('changed');
        $session->render();
        $this->assertNotContains('Cell 10', $measurer->texts);
    }

    public function testChangedCellsAreLaidOutAgain()
    {
        $session = $this->warm('<table border="1"><tr><td id="cell">Short</td><td>Kept</td></tr><tr><td>Kept</td><td>Kept</td></tr></table><p>After</p>');
        $this->document($session)->getElementById('cell')->firstChild->data = 'A much longer text in the first column';
        $this->assertLikeAFreshSession($session);
    }

    public function testTablesWithCollapsedBordersAreDrawnLikeAFreshSession()
    {
        $session = $this->warm('<style>.thick td{border-width:4px}</style><div id="top"></div><table id="table" style="border-collapse:collapse"><tr><td style="border:2px solid">One</td><td>Two</td></tr></table><table style="border-collapse:collapse"><tr><td style="border:1px solid">Kept</td></tr></table>');
        $this->document($session)->getElementById('top')->innerHTML = '<p>Inserted</p>';
        $this->assertLikeAFreshSession($session);
        $this->document($session)->getElementById('table')->setAttribute('class', 'thick');
        $this->assertLikeAFreshSession($session);
    }

    public function testATableThatComesOrGoesIsDrawnLikeAFreshSession()
    {
        $session = $this->warm('<div><div id="slot"><table border="1"><tr><td>Cell</td></tr></table></div><p>Paragraph</p></div><p id="last">Last</p>');
        $slot = $this->document($session)->getElementById('slot');
        $slot->innerHTML = '';
        $this->assertLikeAFreshSession($session);
        $slot->innerHTML = '<table border="1"><tr><td>Back</td></tr></table>';
        $this->assertLikeAFreshSession($session);
    }

    public function testParagraphsAfterAReusedTableAreRetainedOnceTheTableIsGone()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $paragraphs = implode('', \array_map(static fn (int $index): string => '<p>Paragraph '.$index.'</p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><table id="table"><tr><td>Cell</td></tr></table><p id="changed">Changed</p>'.$paragraphs, $context);
        $session->render();
        $session->getDocument()->body->classList->add('first');
        $session->render();
        $session->getDocument()->getElementById('table')->remove();
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->render();
        $this->assertNotContains('Paragraph 10', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
    }

    public function testUnchangedContainersOfCenteredControlsAreNotMeasuredAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(200, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        // A label in a smaller font than the line is centered in its button
        $rows = implode('', \array_map(static fn (int $index): string => '<div style="display:flex"><span>Flex '.$index.'</span><button style="font-size:13px">Act</button></div><p>Block '.$index.' <button style="font-size:13px">Act</button></p>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><p id="changed">Changed</p>'.$rows, $context);
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->render();
        $this->assertNotContains('Flex 10', $measurer->texts);
        $this->assertNotContains('Block 10', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
        $this->assertLikeAFreshSession($session);
    }

    public function testUnchangedFlexAndGridContainersAreNotMeasuredAgain()
    {
        $measurer = new PlacementReuseMeasurer();
        $context = new RenderingContext(300, 300, $measurer, null, null, null, [], null, [], null, null, null, false, true);
        $rows = implode('', \array_map(static fn (int $index): string => '<div style="display:flex;gap:4px"><span>Flex '.$index.'</span><button>Act</button></div><div style="display:grid;grid-template-columns:1fr auto"><span>Grid '.$index.'</span><span style="display:inline-block">Cell</span></div>', range(1, 10)));
        $session = (new HtmlRenderer())->createSession('<!doctype html><p id="changed">Changed</p>'.$rows, $context);
        $session->render();
        $measurer->texts = [];
        $session->getDocument()->getElementById('changed')->firstChild->data = 'Changed again';
        $session->render();
        $this->assertNotContains('Flex 10', $measurer->texts);
        $this->assertNotContains('Grid 10', $measurer->texts);
        $this->assertContains('Changed again', $measurer->texts);
    }

    public function testChangedFlexAndGridItemsAreLaidOutAgain()
    {
        $session = $this->warm(
            '<style>.wide .item{flex-basis:70%}</style><div id="top"></div>'
            .'<div style="display:flex;flex-wrap:wrap"><span class="item">One</span><span id="text">Two</span>'
            .'<span>Three</span></div>'
            .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(60px,1fr))"><span>A</span>'
            .'<span id="cell">B</span></div><p>Text <span style="display:inline-block;width:40px">box</span></p>',
        );
        $document = $this->document($session);
        $document->getElementById('text')->firstChild->data = 'A much longer item that wraps';
        $this->assertLikeAFreshSession($session);
        $document->body->setAttribute('class', 'wide');
        $this->assertLikeAFreshSession($session);
        $document->getElementById('top')->innerHTML = '<p>Inserted</p>';
        $document->getElementById('cell')->firstChild->data = 'Wider grid cell';
        $this->assertLikeAFreshSession($session);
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
        $this->assertCount(2, $styles['p']);
        $this->assertCount(2, $styles['a']);
        $this->assertSame($styles['p'][0], $styles['p'][1]);
        $this->assertSame($styles['a'][0], $styles['a'][1]);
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
        $this->assertSame($this->operations($this->session($this->document($session)->saveHtml())), $this->operations($session));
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
