<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeInlineControlFlowTest extends TestCase
{
    #[DataProvider('provideGeneratedInlineRows')]
    public function testGeneratedInlineRowsPreserveGlueAndPunctuation(string $html, int $columns, string $expected)
    {
        $this->assertSame(TerminalCellSnapshot::normalize($expected, $columns, 10, [229, 229, 229], [0, 0, 0]), TerminalCellSnapshot::normalize(NativeDocumentScenario::render($html, ['columns' => $columns, 'rows' => 10]), $columns, 10, [229, 229, 229], [0, 0, 0]));
    }

    public static function provideGeneratedInlineRows(): iterable
    {
        yield 'inline-glue-0' => ['<p style="margin:0">Hello <button>world</button>!</p>', 40, "Hello [ world ]!\n"];
        yield 'inline-glue-1' => ['<p style="margin:0"><button>A</button><button>B</button></p>', 40, "[ A ][ B ]\n"];
        yield 'inline-glue-2' => ['<p style="margin:0"><button>A</button> <button>B</button></p>', 40, "[ A ] [ B ]\n"];
        yield 'inline-glue-3' => ['<p style="margin:0">A <span style="color:red">red label</span> <button>go</button>!</p>', 40, "A ⟨38;2;255;0;0mred label⟨0m [ go ]!\n"];
    }

    #[DataProvider('provideWrappedInlineRows')]
    public function testGlueDropsWhenTheInlineControlMovesToTheNextLine(string $html, int $columns, string $expected)
    {
        $this->assertSame(TerminalCellSnapshot::normalize($expected, $columns, 10, [229, 229, 229], [0, 0, 0]), TerminalCellSnapshot::normalize(NativeDocumentScenario::render($html, ['columns' => $columns, 'rows' => 10]), $columns, 10, [229, 229, 229], [0, 0, 0]));
    }

    public static function provideWrappedInlineRows(): iterable
    {
        yield 'inline-wrap-0-10' => ['<p style="margin:0">Hello <button>world</button>!</p>', 10, "Hello\n[ world ]!\n"];
        yield 'inline-wrap-0-12' => ['<p style="margin:0">Hello <button>world</button>!</p>', 12, "Hello\n[ world ]!\n"];
        yield 'inline-wrap-1-10' => ['<p style="margin:0"><button>A</button> <button>B</button></p>', 10, "[ A ]\n[ B ]\n"];
        yield 'inline-wrap-1-12' => ['<p style="margin:0"><button>A</button> <button>B</button></p>', 12, "[ A ] [ B ]\n"];
        yield 'inline-wrap-2-10' => ['<p style="margin:0">A <button>B</button> C</p>', 10, "A [ B ] C\n"];
        yield 'inline-wrap-2-12' => ['<p style="margin:0">A <button>B</button> C</p>', 12, "A [ B ] C\n"];
    }
}
