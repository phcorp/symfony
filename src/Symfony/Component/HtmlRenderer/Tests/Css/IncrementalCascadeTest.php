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
use Symfony\Component\HtmlRenderer\RenderSession;

class IncrementalCascadeTest extends TestCase
{
    /**
     * Rules that read an element and its ancestors only match again the elements that changed or whose ancestors did;
     * rules that read siblings, descendants or positions style again the elements whose matches changed.
     */
    #[DataProvider('provideChanges')]
    public function testAChangedDocumentIsStyledLikeAFreshSession(string $html, \Closure $change)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html>'.$html, new RenderingContext(200, 300));
        $session->render();
        $change($session->getDocument());
        $session->invalidate();
        $operations = $session->render()->getDisplayList()->getOperations();

        $this->assertSame($this->freshOperations($session, 200), $operations);
    }

    /**
     * Whether a container query matches follows the layout of its container, which no change of the elements it styles shows.
     */
    #[DataProvider('provideContainerChanges')]
    public function testContainerQueriesFollowTheirContainers(string $html, \Closure $change)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html>'.$html, new RenderingContext(200, 300));
        $paragraph = $session->getDocument()->getElementById('b');
        $this->assertSame('#000000', $session->render()->getComputedStyle($paragraph)['color']);

        $change($session->getDocument());
        $session->invalidate();
        $this->assertSame('red', $session->render()->getComputedStyle($paragraph)['color']);
        $this->assertSame($this->freshOperations($session, 200), $session->render()->getDisplayList()->getOperations());

        $change($session->getDocument());
        $session->invalidate();
        $this->assertSame('#000000', $session->render()->getComputedStyle($paragraph)['color']);
    }

    public static function provideContainerChanges(): iterable
    {
        $paragraphs = '<p id="a">One</p><p id="b">Two</p><p id="c">Three</p>';

        // The paragraphs do not change: the size of their container does
        yield 'size of a container' => ['<style>#d{container-type:inline-size;width:150px} #d.wide{width:190px} @container (min-width: 170px){p{color:red}}</style><div id="d">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->classList->toggle('wide')];
        yield 'style of a container' => ['<style>#d.on{--t:1} @container style(--t: 1){p{color:red}}</style><div id="d">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->classList->toggle('on')];
        yield 'container that comes' => ['<style>#d{width:190px} #d.on{container-type:inline-size} @container (min-width: 170px){p{color:red}}</style><div id="d">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->classList->toggle('on')];
        yield 'container resized by a sibling' => ['<style>#w{display:flex;width:190px} #d{container-type:inline-size;flex:1} #s.on{width:60px} @container (max-width: 150px){p{color:red}}</style><div id="w"><div id="s">Side</div><div id="d">'.$paragraphs.'</div></div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('s')->classList->toggle('on')];
    }

    /**
     * Only an element styled for the first time starts from its @starting-style: one that had a style transitions from it.
     */
    public function testStartingStylesApplyToFirstStylesAlone()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>p.on{transition:color 1s;color:blue} @starting-style{p.on{color:red}}</style><div id="d"><p id="a">One</p></div>', new RenderingContext(200, 300));
        $session->render();
        $document = $session->getDocument();
        $document->getElementById('a')->classList->add('on');
        $added = $document->getElementById('d')->appendChild($document->createElement('p'));
        $added->className = 'on';
        $added->textContent = 'Two';
        $session->invalidate();
        $result = $session->render();

        $this->assertSame('#000000', $result->getComputedStyle($document->getElementById('a'))['color']);
        $this->assertSame('red', $result->getComputedStyle($added)['color']);
    }

    public static function provideChanges(): iterable
    {
        $paragraphs = '<p id="a">One</p><p id="b">Two</p><p id="c">Three</p>';

        yield 'class of the element' => ['<style>.on{color:red}</style>'.$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('b')->classList->add('on')];
        yield 'class of an ancestor' => ['<style>.on p{color:red}</style><div id="d">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->classList->add('on')];
        yield 'element moved to another parent' => ['<style>.box > p{color:red}</style><div class="box" id="d"></div>'.$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->append($document->getElementById('c'))];
        yield 'added element' => ['<style>p{color:red}</style><div id="d"></div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->append($document->createElement('p'), 'text')];
        yield 'removed element' => ['<style>p{color:red}</style>'.$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('b')->remove()];
        yield 'inherited language' => ['<style>p:lang(fr){color:red}</style><div id="d">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->setAttribute('lang', 'fr')];
        yield 'direction from text' => ['<style>:dir(rtl){color:red}</style><p dir="auto" id="d">abc <b>bold</b></p>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->firstChild->data = 'שלום '];
        yield 'checked state' => ['<style>:checked + label, input:checked{outline:1px solid}</style><input type="checkbox" id="d"><label>Label</label>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->setAttribute('checked', '')];
        yield 'pseudo-element' => ['<style>.on::before{content:"x"}</style>'.$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('b')->classList->add('on')];
        yield 'inline style' => [$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('b')->setAttribute('style', 'color:red')];
        yield 'presentational hint' => ['<table><tr><td id="d">Cell</td></tr></table>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->setAttribute('bgcolor', 'red')];
        yield 'color scheme of a meta' => ['<meta name="color-scheme" content="light" id="m"><style>p{color:canvastext;background:canvas}</style>'.$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('m')->setAttribute('content', 'dark')];
        yield 'next sibling' => ['<style>.on + p{color:red}</style>'.$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('a')->classList->add('on')];
        yield 'later sibling' => ['<style>.on ~ p{color:red}</style>'.$paragraphs, static fn (\Dom\HTMLDocument $document) => $document->getElementById('a')->classList->add('on')];
        yield 'descendant of the subject' => ['<style>div:has(.on){color:red}</style><div>'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('b')->classList->add('on')];
        yield 'position among siblings' => ['<style>p:nth-child(2){color:red}</style><div id="d">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->prepend($document->createElement('p'))];
        yield 'first child' => ['<style>p:first-child{color:red}</style><div>'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('a')->remove()];
        yield 'emptiness' => ['<style>p:empty{padding:9px;background:red}</style><p id="d">Text</p>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->firstChild->remove()];
        yield 'element added under a starting style' => ['<style>p{transition:color 1s} @starting-style{p{color:red}}</style><div id="d">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->append($document->createElement('p'), 'text')];
        yield 'element shown under a starting style' => ['<style>#d.hidden{display:none} p{transition:color 1s} @starting-style{p{color:red}}</style><div id="d" class="hidden">'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('d')->classList->remove('hidden')];
        yield 'element shown by a sibling under a starting style' => ['<style>.x + div{display:none} p{transition:color 1s} @starting-style{p{color:red}}</style><span class="x" id="s">Side</span><div>'.$paragraphs.'</div>', static fn (\Dom\HTMLDocument $document) => $document->getElementById('s')->classList->remove('x')];
    }

    public function testRulesThatComeAndGoWithTheViewportApplyToUnchangedElements()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>@media (min-width: 300px){p{color:red}}</style><p>One</p><p id="b">Two</p>', new RenderingContext(200, 300));
        $session->render();
        $session->getDocument()->getElementById('b')->classList->add('on');
        $session->setContext(new RenderingContext(400, 300));
        $operations = $session->render()->getDisplayList()->getOperations();

        $this->assertSame($this->freshOperations($session, 400), $operations);
    }

    private function freshOperations(RenderSession $session, int $width): array
    {
        return (new HtmlRenderer())->createSession($session->getDocument()->saveHtml(), new RenderingContext($width, 300))->render()->getDisplayList()->getOperations();
    }
}
