<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\CellBuffer;
use Symfony\Component\Tui\Render\SgrCodec;

class SgrCodecTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int, string, string}>
     */
    public static function provideStyles(): iterable
    {
        yield 'no style' => ['', '', 0, '', "\x1b[0m"];
        yield 'colors' => ['38;2;255;0;0', '48;5;21', 0, '', "\x1b[0;38;2;255;0;0;48;5;21m"];
        yield 'attributes' => ['', '', SgrCodec::ATTR_BOLD | SgrCodec::ATTR_ITALIC | SgrCodec::ATTR_HIDDEN | SgrCodec::ATTR_OVERLINE, '', "\x1b[0;1;3;8;53m"];
        yield 'a curly underline in a color' => ['31', '', SgrCodec::ATTR_UNDERLINE, '4:3;58;5;1', "\x1b[0;4;31;4:3;58;5;1m"];
    }

    #[DataProvider('provideStyles')]
    public function testBuild(string $fg, string $bg, int $attrs, string $underline, string $expected)
    {
        $this->assertSame($expected, SgrCodec::build($fg, $bg, $attrs, $underline));
    }

    #[DataProvider('provideStyles')]
    public function testBuiltStylesAreReadBackByACellBuffer(string $fg, string $bg, int $attrs, string $underline, string $sequence)
    {
        $buffer = new CellBuffer(1, 1);
        $buffer->writeAnsiLines([$sequence.'x']);

        $cell = $buffer->getCell(0, 0);
        $this->assertSame([$fg, $bg, $attrs, $underline], [$cell['foreground'], $cell['background'], $cell['attributes'], $cell['underline']]);
    }
}
