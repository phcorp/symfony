<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Animation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;
use Symfony\Component\HtmlRenderer\RenderSession;

final class RetainedAnimationSessionTest extends TestCase
{
    private float $now = 100.0;
    private float $renderedTime = 100.0;

    public function testKeyframesPreserveCustomPropertyNames()
    {
        $session = $this->mount('@keyframes Pulse { from, to { --Color: #123456 } } p { --Color: #ffffff; color: var(--Color); animation: Pulse 2s linear infinite }');
        $this->assertSame('#123456', $this->color($session));
    }

    public function testAnimationNamesAreCaseSensitive()
    {
        $session = $this->mount('@keyframes Pulse { from { color: #123456 } to { color: #ffffff } } p { animation: Pulse 2s linear infinite }');
        $this->assertSame('#123456', $this->color($session));
    }

    public function testColorsAreInterpolated()
    {
        $session = $this->mount('@keyframes pulse { from { color: #000000 } to { color: #ffffff } } p { animation: pulse 2s linear infinite alternate }');
        $this->assertSame('#000000', $this->color($session));
        $this->assertTrue($session->isAnimating());
        $this->now += 1.0;
        $this->render($session);
        $this->assertSame('#808080', $this->color($session), 'Halfway.');
        $this->now += 2.0;
        $this->render($session);
        $this->assertSame('#808080', $this->color($session), 'Alternate: halfway back.');
    }

    public function testStepsAndTheEnd()
    {
        $session = $this->mount('@keyframes blink { 0% { color: #000000 } 50% { color: #ff0000 } 100% { color: #0000ff } } p { animation-name: blink; animation-duration: 1s; animation-timing-function: steps(2); animation-fill-mode: forwards }');
        $this->assertSame('#000000', $this->color($session));
        $this->now += 0.6;
        $this->render($session);
        $this->assertSame('#ff0000', $this->color($session), 'The second step.');
        $this->now += 1.0;
        $this->render($session);
        $this->assertSame('#0000ff', $this->color($session), 'Ended: forwards keeps the last keyframe.');
        $this->assertFalse($session->isAnimating(), 'Nothing to draw anymore.');
    }

    public function testTransitions()
    {
        $session = $this->mount('p { color: #000000; transition: color 1s linear } p:hover { color: #ffffff }');
        $this->assertSame('#000000', $this->color($session));
        $this->assertFalse($session->isAnimating(), 'Nothing changes at first.');
        $session->handlePointerAt(4, 8);
        $this->render($session);
        $this->assertSame('#000000', $this->color($session), 'It starts from the old value.');
        $this->assertTrue($session->isAnimating());
        $this->now += 0.5;
        $this->render($session);
        $this->assertSame('#808080', $this->color($session), 'Halfway.');
        // Back before the end: from where it is
        $session->handlePointerAt(-1, -1);
        $this->render($session);
        $this->assertSame('#808080', $this->color($session));
        $this->now += 1.0;
        $this->render($session);
        $this->assertSame('#000000', $this->color($session));
        $this->assertFalse($session->isAnimating(), 'Done.');
    }

    public function testTheBackgroundShorthandTransitionsItsColor()
    {
        $session = $this->mount('p { background: #000000; transition: background-color 1s linear } p:hover { background: #ffffff }');
        $session->handlePointerAt(4, 8);
        $this->render($session);
        $this->now += 0.5;
        $this->render($session);
        $this->assertSame('#808080', $this->background($session));
    }

    public function testStartingStyleOnFirstRender()
    {
        $session = $this->mount('p { color: #ffffff; transition: color 1s linear; @starting-style { color: #000000 } }');
        $this->assertSame('#000000', $this->color($session), 'Shown: from its starting style.');
        $this->assertTrue($session->isAnimating());
        $this->now += 0.5;
        $this->render($session);
        $this->assertSame('#808080', $this->color($session), 'Halfway.');
        $this->now += 1.0;
        $this->render($session);
        $this->assertSame('#ffffff', $this->color($session));
        $this->assertFalse($session->isAnimating(), 'Done: no new transition from the starting style.');
    }

    public function testStartingStyleWhenShownAgain()
    {
        $session = $this->mount('[popover] { color: #ffffff; transition: color 1s linear } @starting-style { [popover]:popover-open { color: #000000 } }', '<p id="p" popover>text</p>');
        $this->assertFalse($session->isAnimating(), 'Not displayed: no transition.');
        $session->showPopover($session->getDocument()->getElementById('p'));
        $this->render($session);
        $this->assertSame('#000000', $this->color($session), 'Shown: from its starting style.');
        $this->now += 2.0;
        $this->render($session);
        $this->assertSame('#ffffff', $this->color($session));
        $session->hidePopover($session->getDocument()->getElementById('p'));
        $this->render($session);
        $session->showPopover($session->getDocument()->getElementById('p'));
        $this->render($session);
        $this->assertSame('#000000', $this->color($session), 'Shown again after display: none: from its starting style again.');
    }

    public function testStartingStyleIsOutOfTheCascade()
    {
        $session = $this->mount('@starting-style { p { color: #000000 } } p { color: #ffffff }');
        $this->assertSame('#ffffff', $this->color($session), 'Without transition, the starting style does nothing.');
        $this->assertFalse($session->isAnimating());
    }

    public function testCubicBezierAnimation()
    {
        $session = $this->mount('@keyframes fade { from { color: #000000 } to { color: #ffffff } } p { animation: fade 1s cubic-bezier(0, 1, 0, 1) forwards }');
        $this->now += 0.2;
        $this->render($session);
        $this->assertSame('#ededed', $this->color($session), 'The smooth curve at 20%.');
    }

    public function testEveryAnimationOfTheListRuns()
    {
        $session = $this->mount('@keyframes fg { from { color: #000000 } to { color: #ffffff } } @keyframes bg { from { background-color: #000000 } to { background-color: #ff0000 } } p { animation: fg 2s linear forwards, bg 1s linear forwards }');
        $this->now += 1.0;
        $this->render($session);
        $this->assertSame('#808080', $this->color($session), 'The first one, halfway.');
        $this->assertSame('#ff0000', $this->background($session), 'The second one, ended.');
    }

    public function testTheLastAnimationWins()
    {
        $session = $this->mount('@keyframes white { from, to { color: #ffffff } } @keyframes red { from, to { color: #ff0000 } } p { animation: white 1s infinite, red 1s infinite }');
        $this->assertSame('#ff0000', $this->color($session));
        $this->addStyles($session, 'p { animation-name: red, white }');
        $this->render($session);
        $this->assertSame('#ffffff', $this->color($session));
    }

    public function testTheLonghandListsRepeat()
    {
        $session = $this->mount('@keyframes fg { from { color: #000000 } to { color: #ffffff } } @keyframes bg { from { background-color: #000000 } to { background-color: #ff0000 } } p { animation-name: fg, bg; animation-duration: 2s; animation-timing-function: linear; animation-fill-mode: forwards }');
        $this->now += 1.0;
        $this->render($session);
        $this->assertSame('#808080', $this->color($session));
        $this->assertSame('#800000', $this->background($session), 'The one duration is that of both.');
    }

    public function testAnAnimationKeepsGoingWhenAnotherOneIsAdded()
    {
        $session = $this->mount('@keyframes fg { from { color: #000000 } to { color: #ffffff } } @keyframes bg { from { background-color: #000000 } to { background-color: #ff0000 } } p { animation: fg 2s linear forwards } p.both { animation: bg 2s linear forwards, fg 2s linear forwards }');
        $this->now += 1.0;
        $this->render($session);
        $session->getDocument()->getElementById('p')->setAttribute('class', 'both');
        $this->render($session);
        $this->assertSame('#808080', $this->color($session), 'fg is still halfway.');
        $this->assertSame('#000000', $this->background($session), 'bg starts.');
    }

    public function testAnUnknownAnimationDoesNothing()
    {
        $session = $this->mount('p { animation: nowhere 1s infinite; color: #123456 }');
        $this->assertFalse($session->isAnimating());
    }

    public function testMissingOpacityKeyframesUseTheInitialValue()
    {
        $session = $this->mount('@keyframes blink { 50% { opacity: 0 } } p { animation: blink 1s step-end infinite }');
        $p = $session->getDocument()->getElementById('p');
        $this->assertSame('1', $session->render()->getComputedStyle($p)['opacity']);
        $this->now += .6;
        $this->assertSame('0', $this->render($session)->getComputedStyle($p)['opacity']);
    }

    public function testNumericFontWeightTransitionsWithoutAllowDiscrete()
    {
        $session = $this->mount('p { font-weight: normal; transition: all 1s } p:hover { font-weight: bold }');
        $p = $session->getDocument()->getElementById('p');
        $session->handlePointerAt(4, 8);
        $this->assertSame('400', $this->render($session)->getComputedStyle($p)['font-weight']);
        $this->assertTrue($session->isAnimating());
        ++$this->now;
        $this->assertSame('700', $this->render($session)->getComputedStyle($p)['font-weight']);
        $this->assertFalse($session->isAnimating());
    }

    public function testAllowDiscreteKeepsNumericFontWeightInterpolation()
    {
        $session = $this->mount('p { font-weight: normal; transition: all 1s linear allow-discrete } p:hover { font-weight: bold }');
        $p = $session->getDocument()->getElementById('p');
        $session->handlePointerAt(4, 8);
        $this->assertSame('400', $this->render($session)->getComputedStyle($p)['font-weight']);
        $this->assertTrue($session->isAnimating());
        $this->now += .4;
        $this->assertSame('520', $this->render($session)->getComputedStyle($p)['font-weight']);
        $this->now += .2;
        $this->assertSame('580', $this->render($session)->getComputedStyle($p)['font-weight']);
        $this->now += .4;
        $this->assertSame('700', $this->render($session)->getComputedStyle($p)['font-weight']);
        $this->assertFalse($session->isAnimating());
    }

    private function mount(string $css, string $html = '<p id="p">text</p>'): RenderSession
    {
        $session = new HtmlRenderer()->createSession('<style>'.$css.'</style>'.$html, new RenderingContext(160, 64, null, null, null, new FontStyle('monospace', 16, 16), [], 'html,body,p{margin:0}'));
        $session->advance($this->now);
        $this->renderedTime = $this->now;
        $session->render();

        return $session;
    }

    private function render(RenderSession $session): RenderingResult
    {
        $session->advance($this->now - $this->renderedTime);
        $this->renderedTime = $this->now;

        return $session->render();
    }

    private function color(RenderSession $session): ?string
    {
        return $this->render($session)->getComputedStyle($session->getDocument()->getElementById('p'))['color'] ?? null;
    }

    private function background(RenderSession $session): ?string
    {
        return $this->render($session)->getComputedStyle($session->getDocument()->getElementById('p'))['background-color'] ?? null;
    }

    private function addStyles(RenderSession $session, string $css): void
    {
        $style = $session->getDocument()->createElement('style');
        $style->textContent = $css;
        $session->getDocument()->head->append($style);
        $session->invalidate();
    }
}
