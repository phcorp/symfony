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

class JoinedInlinePartsTest extends TestCase
{
    /** @param list<array{float, float, float}> $expected */
    #[DataProvider('provideParagraphs')]
    public function testAnInlineBoxHasOneOutlineAndClientRectPerLine(string $html, array $expected)
    {
        $session = (new HtmlRenderer())->createSession(\Dom\HTMLDocument::createFromString('<!doctype html><style>body, p { margin: 0 } span { outline: 2px solid red }</style><body style="width: 120px">'.$html), new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''));
        $result = $session->render();
        $outlines = [];
        foreach ($result->getDisplayList() as $operation) {
            if ('border' === $operation['type']) {
                $outlines[] = [$operation['x'] + 2, $operation['y'] + 2, $operation['width'] - 4];
            }
        }
        $rects = \array_map(static fn ($rect): array => [$rect->x, $rect->y, $rect->width], $result->getBounds($session->getDocument()->querySelector('span')));

        // The client rects go around the 16px content area of the font on the lines, and like Chrome's, the outlines too
        $this->assertSame(\array_map(static fn (array $line): array => [$line[0], $line[1] + 2.0, $line[2]], $expected), $rects);
        $this->assertSame($rects, $outlines);
    }

    public static function provideParagraphs(): iterable
    {
        yield 'beside a float' => ['<div style="float: left; width: 50px; height: 50px"></div><p>x <span>aaa bbb ccc ddd eee fff</span> y</p>', [
            [66.0, 0.0, 24.0], [50.0, 20.0, 56.0], [50.0, 40.0, 56.0], [0.0, 60.0, 24.0],
        ]];
        yield 'right to left' => ['<p dir="rtl">x <span>aaa bbb ccc ddd eee fff ggg hhh</span> y</p>', [
            [32.0, 0.0, 88.0], [0.0, 20.0, 120.0], [80.0, 40.0, 24.0],
        ]];
        yield 'last word of a merged line' => ['<p>x <span>aaa bbb ccc ddd eee fff ggg hhh</span> y</p>', [
            [16.0, 0.0, 88.0], [0.0, 20.0, 120.0], [0.0, 40.0, 24.0],
        ]];
        yield 'nested inline box' => ['<div style="float: left; width: 50px; height: 50px"></div><p>x <span>aaa <b>bbb ccc</b> ddd</span></p>', [
            [66.0, 0.0, 24.0], [50.0, 20.0, 56.0], [50.0, 40.0, 24.0],
        ]];
    }
}
