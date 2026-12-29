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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class OverflowContentAlignmentTest extends TestCase
{
    public static function provideAlignments(): iterable
    {
        // Chrome: four items of 16px in a box of 32px; two of 96px in a row of 160px
        $column = static fn (string $style): string => '<div id="c" style="height:32px;'.$style.'"><div id="a" style="height:16px;flex:none"></div><div style="height:16px;flex:none"></div><div style="height:16px;flex:none"></div><div style="height:16px;flex:none"></div></div>';
        yield 'a flex column at its end' => [$column('display:flex;flex-direction:column;justify-content:flex-end'), 'y', -32.0];
        yield 'a flex column at its center' => [$column('display:flex;flex-direction:column;justify-content:center'), 'y', -16.0];
        yield 'a flex column spaced between' => [$column('display:flex;flex-direction:column;justify-content:space-between'), 'y', 0.0];
        yield 'a flex column safely centered' => [$column('display:flex;flex-direction:column;justify-content:safe center'), 'y', 0.0];
        yield 'a grid at its end' => [$column('display:grid;align-content:end'), 'y', -32.0];
        yield 'a flex row at its center' => ['<div id="c" style="display:flex;width:160px;justify-content:center"><div id="a" style="width:96px;flex:none"></div><div style="width:96px;flex:none"></div></div>', 'x', -16.0];
    }

    #[DataProvider('provideAlignments')]
    public function testContentLargerThanItsBoxOverflowsItsStartLikeItsAlignmentSays(string $html, string $axis, float $expected)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body{margin:0}</style>'.$html, new RenderingContext(320, 240));
        $result = $session->render();
        $document = $session->getDocument();
        $box = $result->getBounds($document->getElementById('c'))[0];
        $item = $result->getBounds($document->getElementById('a'))[0];

        $this->assertSame($expected, $item->{$axis} - $box->{$axis});
    }
}
