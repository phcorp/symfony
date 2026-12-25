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

final class FlexAutomaticMinimumTest extends TestCase
{
    #[DataProvider('automaticMinimums')]
    public function testAutomaticMinimumUsesContentRatherThanTheFlexBasis(string $extra, int $a, int $b, int $width, array $expected)
    {
        $html = '<style>*{box-sizing:border-box}html,body{margin:0;font:16px/16px monospace}.row{display:flex;width:'.$width.'ch}.row>div{flex:1}'.$extra.'</style><div class="row"><div id="a">'.str_repeat('a', $a).'</div><div id="b">'.str_repeat('b', $b).'</div></div>';
        $result = new HtmlRenderer()->render($html, new RenderingContext(400, 200, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        foreach (['a', 'b'] as $index => $id) {
            $this->assertSame($expected[$index] * 8.0, $result->getBounds($result->getDocument()->getElementById($id))[0]->width);
        }
    }

    public static function automaticMinimums(): iterable
    {
        yield 'zero basis' => ['', 22, 1, 40, [22, 18]];
        yield 'minimums may overflow' => ['', 25, 25, 40, [25, 25]];
        yield 'hidden is scrollable' => ['#a{overflow:hidden}', 25, 1, 40, [20, 20]];
        yield 'auto is scrollable' => ['#a{overflow:auto}', 22, 1, 40, [20, 20]];
        yield 'clip is not scrollable' => ['#a{overflow:clip}', 22, 1, 40, [22, 18]];
        yield 'explicit zero' => ['#a{min-width:0}', 25, 1, 40, [20, 20]];
        yield 'maximum caps the automatic minimum' => ['#a{max-width:20ch}', 22, 1, 40, [20, 20]];
        yield 'preferred size caps the automatic minimum' => ['#a{width:5ch}', 25, 1, 10, [5, 5]];
    }
}
