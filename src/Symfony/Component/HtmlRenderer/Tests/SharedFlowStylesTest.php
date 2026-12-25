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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SharedFlowStylesTest extends TestCase
{
    #[DataProvider('paragraphCounts')]
    public function testRetainedFlowSharesRepeatedStylesWithoutChangingRendering(int $count, bool $retained)
    {
        $metrics = new SharedFlowStylesMetrics();
        $context = new RenderingContext(800, 640, $metrics, null, null, null, [], null, [], null, null, null, false, true);
        $source = '<!doctype html><style>html,body{margin:0;padding:0;color:#e5e5e5;background:#000;font:16px/16px monospace}p{margin:0}#scroller{height:320px;overflow:auto}</style><div id="scroller">';
        for ($index = 0; $index < $count; ++$index) {
            $source .= '<p id="p'.$index.'">Paragraph '.$index.' has ordinary words and <a href="https://example.test/'.$index.'">a link</a>.</p>';
        }
        $session = new HtmlRenderer()->createSession($source.'</div>', $context);
        $metrics->calls = 0;
        $first = $session->render();
        $coldCalls = $metrics->calls;
        $this->assertGreaterThan(0, $coldCalls);
        $session->invalidate();
        $metrics->calls = 0;
        $second = $session->render();
        if ($retained) {
            $this->assertLessThan($coldCalls / 2, $metrics->calls);
        } else {
            $this->assertSame($coldCalls, $metrics->calls);
        }
        $this->assertSame($first->getDisplayList()->getOperations(), $second->getDisplayList()->getOperations());
        $metrics->calls = 0;
        $session->invalidate();
        $third = $session->render();
        if ($retained) {
            $this->assertLessThan($coldCalls / 2, $metrics->calls);
        } else {
            $this->assertSame($coldCalls, $metrics->calls);
        }
        $this->assertSame($second->getDisplayList()->getOperations(), $third->getDisplayList()->getOperations());
        $owner = $session->getDocument()->getElementById('p10');
        $owner->textContent = 'Changed content';
        $metrics->calls = 0;
        $changed = $session->render();
        $this->assertGreaterThan(0, $metrics->calls);
        $this->assertSame($owner, $session->getDocument()->getElementById('p10'));
        $fresh = new HtmlRenderer()->render($session->getDocument()->saveHtml(), new RenderingContext(800, 640));
        $this->assertSame($fresh->getDisplayList()->getOperations(), $changed->getDisplayList()->getOperations());
    }

    #[DataProvider('referenceStyles')]
    public function testSharingDeclinesReferenceBackedStyles(bool $references)
    {
        $color = 'red';
        $style = ['white-space' => 'pre', 'font-family' => str_repeat('m', 240), 'font-size' => '16px', 'line-height' => '16px', 'letter-spacing' => 'calc('.str_repeat('0px + ', 20).'0px)', 'color' => $color];
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $style['--payload-'.$name] = str_repeat($name, 200);
        }
        if ($references) {
            $style['color'] = &$color;
        }
        $children = [];
        for ($index = 0; $index < 4000; ++$index) {
            $children[] = new Box(null, 'block', $style, [], "A\nB\nC\nD\nE\nF");
        }
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), null, [], 'light', null, null, null, true);
        $root = new Box(null, 'block', [], $children);
        $result = $engine->layout($root, 200, 100);
        $this->assertSame(!$references, $engine->hasRetainedFlow());
        $this->assertCount(4000, $result->children);
        $this->assertSame('red', $result->children[0]->style['color']);
        if ($references) {
            $color = 'blue';
            $this->assertSame('blue', $engine->layout($root, 200, 100)->children[0]->style['color']);
        }
    }

    public function testSharingKeepsTheFragmentNodeBudget()
    {
        $style = ['white-space' => 'pre', 'font-family' => str_repeat('m', 150), 'font-size' => '16px', 'line-height' => '16px', 'letter-spacing' => 'calc('.str_repeat('0px + ', 10).'0px)', 'color' => 'red', '--payload-a' => str_repeat('a', 100), '--payload-b' => str_repeat('b', 100)];
        $children = [];
        for ($index = 0; $index < 4000; ++$index) {
            $children[] = new Box(null, 'block', $style, [], "A\nB\nC\nD\nE\nF\nG\nH\nI\nJ");
        }
        $engine = new LayoutEngine(new MonospaceTextMeasurer(), null, [], 'light', null, null, null, true);
        $result = $engine->layout(new Box(null, 'block', [], $children), 200, 100);
        $this->assertFalse($engine->hasRetainedFlow());
        $this->assertCount(4000, $result->children);
        $fragments = 0;
        $stack = [$result];
        while ($stack) {
            $fragment = array_pop($stack);
            ++$fragments;
            foreach ($fragment->children as $child) {
                $stack[] = $child;
            }
        }
        $this->assertGreaterThan(40000, $fragments);
    }

    public static function paragraphCounts(): iterable
    {
        yield 'existing eligible flow' => [1000, true];
        yield 'repeated fragment styles' => [1200, true];
        yield 'paint order kept out of fragment styles' => [1400, true];
        yield 'long document' => [2400, true];
        yield 'flow witness exceeds its budget' => [3600, false];
    }

    public static function referenceStyles(): iterable
    {
        yield 'immutable values' => [false];
        yield 'reference-backed values' => [true];
    }
}

final class SharedFlowStylesMetrics implements TextMeasurerInterface
{
    public int $calls = 0;

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        ++$this->calls;

        return new MonospaceTextMeasurer()->measure($text, $font);
    }
}
