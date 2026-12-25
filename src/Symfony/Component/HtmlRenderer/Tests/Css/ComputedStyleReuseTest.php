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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

class ComputedStyleReuseTest extends TestCase
{
    public function testAListMovedUnderAnotherListGetsTheNestedMarker()
    {
        $session = $this->session('<ul id="outer"><li id="item"></li></ul><div id="wrap"><ul id="inner"><li>Inner</li></ul></div>');
        $inner = $this->element($session, 'inner');
        $this->assertSame('disc', $session->render()->getComputedStyle($inner)['list-style-type']);
        $this->element($session, 'item')->append($this->element($session, 'wrap'));
        $session->invalidate();
        $this->assertSame('circle', $session->render()->getComputedStyle($inner)['list-style-type']);
    }

    public function testDetailsContentStylesFollowTheirDetails()
    {
        $session = $this->session('<style>details.marked::details-content{color:#008000}</style><details id="details" open><summary>Summary</summary><div id="child">Child</div></details>');
        $child = $this->element($session, 'child');
        $this->assertNotSame('#008000', $session->render()->getComputedStyle($child)['color']);
        $this->element($session, 'details')->setAttribute('class', 'marked');
        $session->invalidate();
        $this->assertSame('#008000', $session->render()->getComputedStyle($child)['color']);
    }

    public function testASummaryBecomesTheDisclosureWhenTheFirstOneIsRemoved()
    {
        $session = $this->session('<details open><summary id="first">First</summary><summary id="second">Second</summary></details>');
        $second = $this->element($session, 'second');
        $this->assertSame('block', $session->render()->getComputedStyle($second)['display']);
        $this->element($session, 'first')->remove();
        $session->invalidate();
        $this->assertSame('list-item', $session->render()->getComputedStyle($second)['display']);
    }

    public function testOptionsFollowTheirSelect()
    {
        $session = $this->session('<select id="select"><optgroup id="group" label="Group"><option id="option">One</option></optgroup></select>');
        $option = $this->element($session, 'option');
        $this->assertSame('none', $session->render()->getComputedStyle($option)['display']);
        $this->element($session, 'select')->setAttribute('size', '3');
        $session->invalidate();
        $this->assertSame('block', $session->render()->getComputedStyle($option)['display']);
    }

    public function testOptionsFollowThePickerOfTheirSelect()
    {
        $session = $this->session('<select id="select"><option id="option">One</option><option>Two</option></select>');
        $option = $this->element($session, 'option');
        $this->assertSame('none', $session->render()->getComputedStyle($option)['display']);
        $session->showPicker($this->element($session, 'select'));
        $this->assertSame('block', $session->render()->getComputedStyle($option)['display']);
    }

    #[RequiresPhpExtension('intl')]
    public function testAnAutomaticDirectionFollowsTheText()
    {
        $session = $this->session('<p id="paragraph" dir="auto">abc</p>');
        $paragraph = $this->element($session, 'paragraph');
        $this->assertSame('ltr', $session->render()->getComputedStyle($paragraph)['direction']);
        $paragraph->textContent = 'אבג';
        $session->invalidate();
        $this->assertSame('rtl', $session->render()->getComputedStyle($paragraph)['direction']);
    }

    public function testRootRelativeLengthsFollowTheRoot()
    {
        $session = $this->session('<style>html{font-size:10px}html.large{font-size:20px}body{font-size:16px}p{line-height:2rem}</style><p id="paragraph">Text</p>');
        $paragraph = $this->element($session, 'paragraph');
        $this->assertSame('20px', $session->render()->getComputedStyle($paragraph)['line-height']);
        $session->getDocument()->documentElement->setAttribute('class', 'large');
        $session->invalidate();
        $this->assertSame('40px', $session->render()->getComputedStyle($paragraph)['line-height']);
    }

    public function testSiblingPositionsFollowInsertedSiblings()
    {
        $session = $this->session('<style>p{padding-left:calc(sibling-index() * 1px)}</style><div id="parent"><p id="paragraph">Text</p></div>');
        $paragraph = $this->element($session, 'paragraph');
        $this->assertSame('calc(1 * 1px)', $session->render()->getComputedStyle($paragraph)['padding-left']);
        $paragraph->before($session->getDocument()->createElement('span'));
        $session->invalidate();
        $this->assertSame('calc(2 * 1px)', $session->render()->getComputedStyle($paragraph)['padding-left']);
    }

    public function testCustomPropertiesAreReused()
    {
        $session = $this->session('<style>:root{--gap:4px}.changed{color:#008000}p{padding-left:var(--gap)}</style><p id="changed">One</p><p id="kept">Two</p>');
        $kept = $this->element($session, 'kept');
        $session->render();
        $session->invalidate();
        $style = $session->render()->getComputedStyle($kept);
        $this->element($session, 'changed')->setAttribute('class', 'changed');
        $session->invalidate();
        $this->assertSame($style, $session->render()->getComputedStyle($kept));
        $this->assertSame('4px', $style['padding-left']);
    }

    public function testSiblingsThatReadTheirOwnAttributesKeepTheirOwnStyles()
    {
        $session = $this->session('<style>p{padding-left:attr(data-pad px)}</style><p id="first" data-pad="2">One</p><p id="second" data-pad="5">Two</p>');
        $result = $session->render();
        $this->assertSame('2px', $result->getComputedStyle($this->element($session, 'first'))['padding-left']);
        $this->assertSame('5px', $result->getComputedStyle($this->element($session, 'second'))['padding-left']);
    }

    public function testSiblingsWithTheSameStyleStartTheirOwnTransitions()
    {
        $session = $this->session('<style>p{color:#0000ff;transition:color 10s linear}p.red{color:#ff0000}</style><p id="first">One</p><p id="second">Two</p>');
        $session->render();
        $second = $this->element($session, 'second');
        $second->setAttribute('class', 'red');
        $session->invalidate();
        $session->render();
        $session->advance(5);
        $color = $session->render()->getComputedStyle($second)['color'];
        $this->assertNotSame('#ff0000', $color);
        $this->assertNotSame('#0000ff', $color);
    }

    public function testAnElementThatComesToMatchASiblingKeepsItsTransition()
    {
        $session = $this->session('<style>p{transition:color 10s linear}.red{color:#ff0000}.blue{color:#0000ff}</style><p id="first" class="red">One</p><p id="second" class="blue">Two</p>');
        $session->render();
        $second = $this->element($session, 'second');
        $this->element($session, 'first')->setAttribute('data-touched', '');
        $second->setAttribute('class', 'red');
        $session->invalidate();
        $session->render();
        $session->advance(5);
        $color = $session->render()->getComputedStyle($second)['color'];
        $this->assertNotSame('#ff0000', $color);
        $this->assertNotSame('#0000ff', $color);
    }

    public function testSiblingsRestyledTogetherKeepTheStylesTheirOwnAttributesGive()
    {
        $session = $this->session('<style>p{padding-left:attr(data-pad px)}.on p{color:#ff0000}</style><p id="first" data-pad="2">One</p><p id="second" data-pad="5">Two</p><p id="third" data-pad="5">Three</p>');
        $session->render();
        $session->getDocument()->body->setAttribute('class', 'on');
        $session->invalidate();
        $result = $session->render();
        foreach (['first' => '2px', 'second' => '5px', 'third' => '5px'] as $id => $padding) {
            $this->assertSame($padding, $result->getComputedStyle($this->element($session, $id))['padding-left']);
            $this->assertSame('#ff0000', $result->getComputedStyle($this->element($session, $id))['color']);
        }
    }

    public function testSiblingsRestyledTogetherEachStartTheirTransition()
    {
        $session = $this->session('<style>p{color:#0000ff;transition:color 10s linear}.on p{color:#ff0000}</style><p id="first">One</p><p id="second">Two</p>');
        $session->render();
        $session->getDocument()->body->setAttribute('class', 'on');
        $session->invalidate();
        $session->render();
        $session->advance(5);
        $result = $session->render();
        foreach (['first', 'second'] as $id) {
            $color = $result->getComputedStyle($this->element($session, $id))['color'];
            $this->assertNotSame('#ff0000', $color);
            $this->assertNotSame('#0000ff', $color);
        }
    }

    public function testSiblingsKeepTheStylesTheirOwnAttributesGive()
    {
        $session = $this->session('<p id="first">One</p><p id="hidden" hidden>Two</p><p id="rtl" dir="rtl">Three</p>');
        $result = $session->render();
        $this->assertSame('block', $result->getComputedStyle($this->element($session, 'first'))['display']);
        $this->assertSame('none', $result->getComputedStyle($this->element($session, 'hidden'))['display']);
        $this->assertSame('rtl', $result->getComputedStyle($this->element($session, 'rtl'))['direction']);
    }

    public function testRunningAnimationsAdvanceWithoutOtherChanges()
    {
        $session = $this->session('<style>@keyframes fade{from{opacity:0}to{opacity:1}}p{animation:fade 10s linear}</style><p id="paragraph">Text</p>');
        $paragraph = $this->element($session, 'paragraph');
        $first = $session->render()->getComputedStyle($paragraph)['opacity'];
        $session->advance(5);
        $second = $session->render()->getComputedStyle($paragraph)['opacity'];
        $this->assertNotSame($first, $second);
        $session->advance(2);
        $this->assertNotSame($second, $session->render()->getComputedStyle($paragraph)['opacity']);
    }

    public function testUnchangedElementsKeepTheirComputedStyles()
    {
        $session = $this->session('<style>.changed{color:#008000}</style><p id="changed">One</p><p id="kept">Two <a href="#">link</a></p>');
        $kept = $this->element($session, 'kept');
        $before = $session->render();
        $style = $before->getComputedStyle($kept);
        $this->element($session, 'changed')->setAttribute('class', 'changed');
        $session->invalidate();
        $after = $session->render();
        $this->assertSame('#008000', $after->getComputedStyle($this->element($session, 'changed'))['color']);
        $this->assertSame($style, $after->getComputedStyle($kept));
    }

    public function testNormalLineHeightsFollowMeasurementsThatMayChange()
    {
        $measurer = new ComputedStyleReuseMeasurer();
        $session = (new HtmlRenderer())->createSession('<!doctype html><p id="paragraph" style="font-size:20px">Text</p>', new RenderingContext(400, 300, $measurer));
        $paragraph = $this->element($session, 'paragraph');
        $session->render();
        $session->invalidate();
        $before = $session->render()->getComputedStyle($paragraph)['line-height'];
        $measurer->normalLineHeight = 40.0;
        $session->invalidate();
        $this->assertNotSame($before, $session->render()->getComputedStyle($paragraph)['line-height']);
    }

    private function session(string $html): RenderSession
    {
        return (new HtmlRenderer())->createSession('<!doctype html>'.$html, new RenderingContext(400, 300));
    }

    private function element(RenderSession $session, string $id): \Dom\Element
    {
        return $session->getDocument()->getElementById($id) ?? throw new \LogicException('Missing element '.$id);
    }
}

class ComputedStyleReuseMeasurer implements TextMeasurerInterface
{
    public float $normalLineHeight = 24.0;

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $metrics = (new MonospaceTextMeasurer())->measure($text, $font);

        return new TextMetrics($metrics->width, $metrics->ascent, $metrics->descent, null, null, 20.0 === $font->size ? $this->normalLineHeight : null);
    }
}
