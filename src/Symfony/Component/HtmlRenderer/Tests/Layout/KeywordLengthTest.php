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
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\Box;
use Symfony\Component\HtmlRenderer\Layout\LayoutEngine;

class KeywordLengthTest extends TestCase
{
    #[DataProvider('keywords')]
    public function testNonNumericBoxLengthsKeepTheirFallbacks(string $value)
    {
        $box = new Box(null, 'block', ['width' => $value, 'min-width' => $value, 'max-width' => $value, 'font-size' => $value, 'line-height' => $value, 'height' => '16px'], [new Box(null, 'inline', [], [], 'X')]);
        $layout = new LayoutEngine(new MonospaceTextMeasurer());
        $first = $layout->layout($box, 200, 100);
        $this->assertSame([200.0, 16.0, 8.0], [$first->bounds->width, $first->bounds->height, $first->children[0]->bounds->width]);
        $second = $layout->layout($box, 400, 100);
        $this->assertSame([400.0, 16.0, 8.0], [$second->bounds->width, $second->bounds->height, $second->children[0]->bounds->width]);
    }

    public static function keywords(): iterable
    {
        yield ['auto'];
        yield ['none'];
        yield ['normal'];
        yield ['AUTO'];
        yield [' auto '];
        yield ['none '];
        yield ['NORMAL'];
        yield ["normal\t"];
    }
}
