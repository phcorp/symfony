<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Widget\Figlet\FigletRenderer;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;

final class DocumentScenarioPolicyTest extends TestCase
{
    #[DataProvider('densities')]
    public function testScenarioKeepsTheFontsDeclaredNormalHeight(string $density)
    {
        $font = (new FontRegistry())->get('small');
        $expected = array_pad(\array_map('rtrim', (new FigletRenderer($font))->render('Hi')), $font->getHeight(), '');
        $snapshot = DocumentScenario::snapshot('<div style="font-family:small">Hi</div><div>After</div>', ['columns' => 40, 'rows' => 12, 'density' => $density]);
        $lines = \array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes(str_replace('⟨', "\x1b[", $line))), explode("\n", $snapshot));

        $this->assertSame($expected, \array_slice($lines, 0, $font->getHeight()));
        $this->assertSame('After', $lines[$font->getHeight()]);
    }

    public static function densities(): iterable
    {
        yield 'regular' => ['regular'];
        yield 'condensed' => ['condensed'];
    }
}
