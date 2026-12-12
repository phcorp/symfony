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

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\TuiHtml\Render\ColorRewriter;
use Symfony\Component\TuiHtml\Style\ColorScheme;

final class ColorRewriterContextTest extends TestCase
{
    public function testExplicitContextsKeepAlternatingPaintAndUnderlineResultsSeparate()
    {
        $paint = Color::hex('#ff0000');
        $percent = 50;
        $rewriter = new ColorRewriter(static function (array $rgb, array $background) use (&$paint, &$percent): array {
            return array_values(Color::rgb(...$rgb)->mix($paint, $percent)->toRgb());
        }, ColorScheme::Dark);
        $line = "\x1b[1;4;38;2;255;255;255;58;2;0;255;0mX";
        $first = $rewriter->line($line, '#ff0000:50');
        self::assertStringContainsString('38;2;255;128;128', $first);
        self::assertStringContainsString('58;2;128;128;0', $first);
        $paint = Color::hex('#0000ff');
        $second = $rewriter->line($line, '#0000ff:50');
        self::assertStringContainsString('38;2;128;128;255', $second);
        self::assertStringContainsString('58;2;0;128;128', $second);
        $paint = Color::hex('#ff0000');
        self::assertSame($first, $rewriter->line($line, '#ff0000:50'));
        $percent = 25;
        self::assertStringContainsString('38;2;255;191;191', $rewriter->line($line, '#ff0000:25'));
    }

    public function testEmptyContextRetainsTheExistingCacheAndOutput()
    {
        $calls = 0;
        $rewriter = new ColorRewriter(static function (array $rgb, array $background) use (&$calls): array {
            ++$calls;

            return $rgb;
        }, ColorScheme::Dark);
        $line = "\x1b[4;38;2;1;2;3;48;2;4;5;6mText";
        $first = $rewriter->line($line);
        $count = $calls;
        self::assertSame($first, $rewriter->line($line, ''));
        self::assertSame($count, $calls);
    }

    public function testContextsUseTheExistingAggregateCacheBounds()
    {
        $rewriter = new ColorRewriter(static fn (array $rgb, array $background): array => $rgb, ColorScheme::Dark);
        for ($index = 0; $index < 5000; ++$index) {
            $rewriter->line('X', (string) $index);
        }
        self::assertLessThanOrEqual(1024, \count(new \ReflectionProperty(ColorRewriter::class, 'lines')->getValue($rewriter)));
        self::assertLessThanOrEqual(4097, \count(new \ReflectionProperty(ColorRewriter::class, 'cache')->getValue($rewriter)));
    }
}
