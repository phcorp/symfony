<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class CountersTest extends TestCase
{
    public function testSiblingsShareTheCounterAndNestedResetsNest()
    {
        $html = '
            <style>
              ol { counter-reset: n; list-style: none }
              li { counter-increment: n }
              li::before { content: counters(n, ".") " " }
            </style>
            <ol><li>a</li><li><p>b</p><ol><li>c</li><li>d</li></ol></li><li>e</li></ol>';
        $result = self::render($html);
        $this->assertSame(['1 a', '2', 'b', '2.1 c', '2.2 d', '3 e'], $this->texts($result));
        $item = $result->getDocument()->querySelector('ol > li:nth-child(2)');
        $prefix = $result->getBounds($item, 'before')[0];
        $paragraph = $result->getBounds($item->querySelector('p'))[0];
        $this->assertLessThan($paragraph->y, $prefix->y);
    }

    public function testAResetBySiblingsReplacesTheCounter()
    {
        $this->assertSame(['x', '1.1 a', '1.2 b', 'y', '2.1 c'], $this->texts('
            <style>
              h2 { counter-increment: h; counter-reset: s }
              p { counter-increment: s }
              p::before { content: counter(h) "." counter(s) " " }
            </style>
            <main><h2>x</h2><p>a</p><p>b</p><h2>y</h2><p>c</p></main>'));
    }

    public function testAnElementNotDisplayedDoesNotCount()
    {
        $result = self::render('
            <style>
              h2 { counter-increment: h; counter-reset: s }
              .gone { display: none }
              p { counter-increment: s }
              p::before { content: counter(h) "." counter(s) " " }
            </style>
            <main><h2 class="gone">x</h2><p>a</p><p>b</p></main>');
        $hidden = $result->getDocument()->querySelector('h2');
        $this->assertSame(['x', '0.1 a', '0.2 b'], [$hidden->textContent, ...$this->texts($result)]);
        $this->assertSame('none', $result->getComputedStyle($hidden)['display']);
        $this->assertNotContains('x', $this->texts($result));
    }

    public function testACounterOutOfScopeIsZero()
    {
        $this->assertSame(['0 a'], $this->texts('<style>p::before { content: counter(missing) " " }</style><p>a</p>'));
    }

    public function testHugeValuesAreClampedAndStylesFallBackToDecimal()
    {
        $this->assertSame(['2147483647 a', '-5 b', 'MMMCMXCIX c'], $this->texts('
            <style>
              .big { counter-set: n 99999999999999999999 }
              .big::before { content: counter(n, upper-roman) " " }
              .neg { counter-set: n -5 }
              .neg::before { content: counter(n, lower-alpha) " " }
              .max { counter-set: n 3999 }
              .max::before { content: counter(n, upper-roman) " " }
            </style>
            <main style="counter-reset: n"><p class="big">a</p><p class="neg">b</p><p class="max">c</p></main>'));
    }

    public function testListMarkersAreBounded()
    {
        $this->assertSame(['2147483647. a', '2147483647. b'], $this->texts('<ol start="99999999999999999999" style="list-style-type: upper-roman"><li>a</li><li>b</li></ol>'));
    }

    public function testTheMarkersOutsideAlignTheirEndsAndInsideMarkersRemainInTheTextFlow()
    {
        foreach ([
            ['<ol start="9"><li>a</li><li>b</li><li>c</li></ol>', ['9. ', '10. ', '11. ']],
            ['<ol start="2" style="list-style-type: upper-roman"><li>a</li><li>b</li></ol>', ['II. ', 'III. ']],
            ['<ol reversed start="10"><li>a</li><li>b</li></ol>', ['10. ', '9. ']],
        ] as [$html, $expected]) {
            $result = self::render($html);
            $this->assertSame($expected, self::markers($result));
            $ends = [];
            foreach ($result->getDocument()->querySelectorAll('li') as $item) {
                $marker = $result->getBounds($item, 'marker')[0];
                $principal = $result->getBounds($item)[0];
                $this->assertLessThan($principal->x, $marker->x);
                $ends[] = $marker->x + $marker->width;
            }
            $this->assertSame(array_fill(0, \count($ends), $ends[0]), $ends);
        }
        $inside = self::render('<ol start="9" style="list-style-position: inside"><li>a</li><li>b</li></ol>');
        $this->assertSame(['9. ', '10. '], self::markers($inside));
        foreach ($inside->getDocument()->querySelectorAll('li') as $item) {
            $this->assertGreaterThanOrEqual($inside->getBounds($item)[0]->x, $inside->getBounds($item, 'marker')[0]->x);
        }
    }

    public function testQuotesNestDeeperThanTheirPairs()
    {
        $this->assertSame(['"a [b [c] b] a" end'], $this->texts('<style>p { quotes: \'"\' \'"\' "[" "]" }</style><p><q>a <q>b <q>c</q> b</q> a</q> end</p>'), 'The last pair goes on.');
    }

    public function testQuotesAreThoseOfTheLanguageOfTheirElementNotOfItsLastChild()
    {
        $this->assertSame(['“a b fr c”'], $this->texts('<p lang="en"><q>a <span>b <span lang="fr">fr</span></span> c</q></p>'));
    }

    public function testACloseQuoteWithoutAnOpenOneDrawsNothing()
    {
        $this->assertSame(['x'], $this->texts('<style>p::after { content: close-quote }</style><p>x</p>'));
    }

    public function testInvalidQuotesKeepTheDefault()
    {
        $this->assertSame(['“a”'], $this->texts('<style>q { quotes: "only one" }</style><p><q>a</q></p>'));
    }

    private static function render(string $html): RenderingResult
    {
        return new HtmlRenderer()->render($html, new RenderingContext(2000, 4000));
    }

    private static function markers(RenderingResult $result): array
    {
        $texts = new \SplObjectStorage();
        $stack = [$result->getLayout()];
        while ($stack) {
            $fragment = array_pop($stack);
            if ('marker' === $fragment->pseudoElement && $fragment->node instanceof \Dom\Element && null !== $fragment->text) {
                $texts[$fragment->node] = ($texts[$fragment->node] ?? '').$fragment->text;
            }
            array_push($stack, ...array_reverse($fragment->children));
        }

        return \array_map(static fn (\Dom\Element $item): ?string => $texts[$item] ?? null, iterator_to_array($result->getDocument()->querySelectorAll('li'), false));
    }

    private function texts(string|RenderingResult $html): array
    {
        $result = \is_string($html) ? self::render($html) : $html;
        $rows = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                $rows[(string) $operation['baseline']][] = $operation;
            }
        }
        ksort($rows, \SORT_NUMERIC);
        $texts = [];
        foreach ($rows as $row) {
            usort($row, static fn (array $a, array $b): int => $a['x'] <=> $b['x']);
            $text = trim(implode('', array_column($row, 'text')));
            if ('' !== $text) {
                $texts[] = $text;
            }
        }

        return $texts;
    }
}
