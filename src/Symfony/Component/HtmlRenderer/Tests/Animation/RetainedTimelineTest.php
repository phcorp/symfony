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
use Symfony\Component\HtmlRenderer\Animation\Timeline;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

final class RetainedTimelineTest extends TestCase
{
    public function testActualTargetTextActivationAndRemovalOwnTheirTimeline()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>p::target-text{color:#ff0000;transition:color 1s linear}p.hot::target-text{color:#0000ff}</style><p id="target">text</p>', new RenderingContext(640, 384));
        $initialColors = self::textColors($session, 'text');
        $this->assertNotContains('#ff0000', $initialColors);
        $this->assertFalse($session->isAnimating());
        $this->assertTrue($session->navigate(':~:text=text'));
        $this->assertSame(['#ff0000'], self::textColors($session, 'text'));
        $session->advance(.5);
        $session->getDocument()->getElementById('target')->className = 'hot';
        $this->assertSame(['#ff0000'], self::textColors($session, 'text'));
        $session->advance(.5);
        $this->assertSame(['#800080'], self::textColors($session, 'text'));
        $this->assertTrue($session->isAnimating());
        $this->assertFalse($session->navigate(''));
        $session->render();
        $this->assertFalse($session->isAnimating());
        $this->assertSame($initialColors, self::textColors($session, 'text'));
    }

    public function testGeneratedStyleInheritsTheAnimatedOwnerColor()
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>@keyframes tone{from{color:#000000}to{color:#ffffff}}p{animation:tone 1s linear both}p::before{content:"Prefix"}</style><p id="target">Target</p>', new RenderingContext(640, 384));
        $session->render();
        $session->advance(.5);
        $this->assertSame(['#808080'], self::textColors($session, 'Prefix'));
        $this->assertSame(['#808080'], self::textColors($session, 'Target'));
    }

    public function testPreparedTimelineMatchesFullPreparationAcrossTicksAndMutations()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>@keyframes fade{from{color:red;width:1ch}to{color:blue;width:3ch}}p{animation:fade 1s linear infinite}p.hot{font-weight:700}p:hover{font-style:italic}</style><p id="target"><span>Child</span></p>');
        $target = $document->getElementById('target');
        $full = new StyleResolver();
        $prepared = new StyleResolver();
        $fullTimeline = new Timeline();
        $preparedTimeline = new Timeline();
        $prepared->resolve($document, 640, 384, [], $preparedTimeline, 0, null, null, null, [], null, true);
        $prepared->releaseComputedStyles();
        foreach ([0., .25, .5, .75] as $time) {
            $expected = $full->resolve($document, 640, 384, [], $fullTimeline, $time);
            $actual = $prepared->resolvePrepared($preparedTimeline, $time);
            foreach ($expected as $element) {
                $this->assertSame($expected[$element], $actual[$element]);
                $this->assertSame($full->getCascadeRecord($element), $prepared->getCascadeRecord($element));
            }
            $this->assertTrue($preparedTimeline->hasPendingFrames($time));
        }
        $target->className = 'hot';
        $states = [[$target, ['hover']]];
        $width = 640;
        $time = .875;
        foreach (['state', 'rules', 'ua', 'device'] as $change) {
            if ('rules' === $change) {
                $document->querySelector('style')->textContent .= 'p{padding:1ch;background-color:#123456}';
            } elseif ('ua' === $change) {
                $states[0][1]['user-agent-styles'] = ['' => ['border' => '1px solid green']];
            } elseif ('device' === $change) {
                $width = 800;
            }
            $expected = $full->resolve($document, $width, 384, $states, $fullTimeline, $time);
            $prepared->resolve($document, $width, 384, $states, $preparedTimeline, $time, null, null, null, [], null, true);
            $prepared->releaseComputedStyles();
            $actual = $prepared->resolvePrepared($preparedTimeline, $time);
            foreach ($expected as $element) {
                $this->assertSame($expected[$element], $actual[$element], $change);
                $this->assertSame($full->getCascadeRecord($element), $prepared->getCascadeRecord($element), $change);
            }
            $this->assertSame('700', $actual[$target]['font-weight']);
            $this->assertSame('italic', $actual[$target]['font-style']);
            if ('state' !== $change) {
                $this->assertSame('#123456', $actual[$target]['background-color']);
            }
            if (\in_array($change, ['ua', 'device'], true)) {
                $this->assertSame('1px', $actual[$target]['border-top-width']);
                $this->assertSame('green', $actual[$target]['border-top-color']);
            }
            $this->assertTrue($preparedTimeline->hasPendingFrames($time));
            $time += .03125;
        }
    }

    private static function textColors(RenderSession $session, string $text): array
    {
        return array_values(\array_map(static fn (array $operation): string => $operation['color'], array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && $text === $operation['text'])));
    }
}
