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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

/**
 * An inline element that wraps goes on from where the text before it ends, with one box per line.
 * The expected lines and boxes are Chrome's, in a 15 characters wide paragraph, the boxes merged per line and cut at its
 * end: Chrome gives a space that hangs past the line a box of its own there.
 */
final class PreWrapInlineSplitTest extends TestCase
{
    /**
     * @param list<string>               $lines
     * @param list<array{int, int, int}> $rects Character column, line and width in characters, one per line
     */
    #[DataProvider('provideInlines')]
    public function testAWrappedInlineContinuesTheLineItStartsOn(string $whiteSpace, string $html, array $lines, array $rects)
    {
        $session = new HtmlRenderer()->createSession(\Dom\HTMLDocument::createFromString('<!doctype html><style>body, p { margin: 0 }</style><body style="width: 120px"><p style="white-space: '.$whiteSpace.'">'.$html.'</p>'), new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''));
        $result = $session->render();

        $text = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                $row = (int) ($operation['y'] / 20);
                $text[$row] = ($text[$row] ?? '').$operation['text'];
            }
        }
        $this->assertSame($lines, \array_map(trim(...), array_values($text)));
        $extents = [];
        foreach ($result->getBounds($session->getDocument()->querySelector('span')) as $rect) {
            $row = (int) ($rect->y / 20);
            $extents[$row] = [min($extents[$row][0] ?? \INF, $rect->x), max($extents[$row][1] ?? -\INF, min(120.0, $rect->x + $rect->width))];
        }
        $this->assertSame($rects, \array_map(static fn (int $row, array $extent): array => [(int) ($extent[0] / 8), $row, (int) (($extent[1] - $extent[0]) / 8)], array_keys($extents), $extents));
    }

    public function testALineThatStartsWithASmallImageIsOneBox()
    {
        $session = new HtmlRenderer()->createSession(\Dom\HTMLDocument::createFromString('<!doctype html><style>body, p { margin: 0 }</style><body style="width: 120px"><p style="line-height: 30px"><span><img style="width: 2ch; height: 10px">aaa bbb ccc ddd eee fff</span></p>'), new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''));

        $this->assertCount(2, $session->render()->getBounds($session->getDocument()->querySelector('span')));
    }

    public static function provideInlines(): iterable
    {
        yield 'pre-wrap after text' => ['pre-wrap', 'x <span>aaa bbb ccc ddd eee fff ggg</span> y', ['x aaa bbb ccc', 'ddd eee fff ggg', 'y'], [[2, 0, 12], [0, 1, 15]]];
        yield 'pre-wrap with two spaces' => ['pre-wrap', 'x <span>aaa  bbb ccc ddd eee fff</span> y', ['x aaa  bbb ccc', 'ddd eee fff y'], [[2, 0, 13], [0, 1, 11]]];
        yield 'pre-wrap alone' => ['pre-wrap', '<span style="background: yellow">aaa bbb ccc ddd eee fff ggg</span>', ['aaa bbb ccc ddd', 'eee fff ggg'], [[0, 0, 15], [0, 1, 11]]];
        yield 'normal alone' => ['normal', '<span style="outline: 1px solid">aaa bbb ccc ddd eee fff ggg</span>', ['aaa bbb ccc ddd', 'eee fff ggg'], [[0, 0, 15], [0, 1, 11]]];
        yield 'pre-wrap inline-block' => ['pre-wrap', 'aaa bbb ccc d<span style="display: inline-block">dd </span>', ['aaa bbb ccc d', 'dd'], [[0, 1, 3]]];
        yield 'normal, unpainted, with an inline-block' => ['normal', '<span>aaa bbb <i style="display: inline-block">ccc</i> ddd eee fff ggg</span>', ['aaa bbb ccc ddd', 'eee fff ggg'], [[0, 0, 15], [0, 1, 11]]];
        yield 'normal, unpainted, with an element out of flow' => ['normal', '<span>aaa bbb ccc ddd eee<b style="position: absolute; top: 100px; left: 0">zz</b> fff ggg</span>', ['aaa bbb ccc ddd', 'eee fff ggg', 'zz'], [[0, 0, 15], [0, 1, 11]]];
        yield 'normal, unpainted, with nested elements' => ['normal', '<span>aaa <a href="#">bbb ccc <b>ddd eee</b> fff</a> ggg</span>', ['aaa bbb ccc ddd', 'eee fff ggg'], [[0, 0, 15], [0, 1, 11]]];
        yield 'normal, unpainted, with an image' => ['normal', '<span>aaa bbb ccc ddd <img style="width: 8ch; height: 40px; vertical-align: top"> eee</span>', ['aaa bbb ccc ddd', 'eee'], [[0, 0, 15], [0, 1, 12]]];
        yield 'normal, unpainted, with an element without a box' => ['normal', '<span>aaa <em style="display: contents">bbb ccc ddd eee</em> fff</span>', ['aaa bbb ccc ddd', 'eee fff'], [[0, 0, 15], [0, 1, 7]]];
        yield 'pre-wrap alone, unpainted' => ['pre-wrap', '<span>aaa bbb ccc ddd eee fff ggg</span>', ['aaa bbb ccc ddd', 'eee fff ggg'], [[0, 0, 15], [0, 1, 11]]];
        yield 'normal alone, unpainted, with nested text' => ['normal', '<span>aaa bbb <b>ccc ddd eee</b> fff ggg</span>', ['aaa bbb ccc ddd', 'eee fff ggg'], [[0, 0, 15], [0, 1, 11]]];
        yield 'normal after text' => ['normal', 'x <span>aaa bbb ccc ddd eee fff ggg</span> y', ['x aaa bbb ccc', 'ddd eee fff ggg', 'y'], [[2, 0, 11], [0, 1, 15]]];
    }
}
