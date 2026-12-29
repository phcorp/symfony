<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Style;

use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Exception\InvalidArgumentException;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class MediaContextTest extends TestCase
{
    public function testDefaults()
    {
        $media = new MediaContext();
        $this->assertSame(ColorScheme::Dark, $media->colorScheme);
        $this->assertSame(Density::Regular, $media->density);
        $this->assertFalse($media->highContrast);
        $this->assertFalse($media->forcedColors);
        $this->assertFalse($media->reducedMotion);
        $this->assertNull($media->cellSize);
    }

    public function testFromEnvironment()
    {
        $this->assertTrue(MediaContext::fromEnvironment(['NO_COLOR' => '1'])->forcedColors);
        $this->assertFalse(MediaContext::fromEnvironment(['NO_COLOR' => '', 'COLORFGBG' => ''])->forcedColors);
        $this->assertSame(ColorScheme::Light, MediaContext::fromEnvironment(['COLORFGBG' => '0;15', 'NO_COLOR' => ''])->colorScheme);
        $this->assertSame(ColorScheme::Light, MediaContext::fromEnvironment(['COLORFGBG' => '0;default;7', 'NO_COLOR' => ''])->colorScheme);
        $this->assertSame(ColorScheme::Dark, MediaContext::fromEnvironment(['COLORFGBG' => '15;0', 'NO_COLOR' => ''])->colorScheme);
        $this->assertSame(ColorScheme::Dark, MediaContext::fromEnvironment(['COLORFGBG' => '', 'NO_COLOR' => ''])->colorScheme);
        $env = ['NO_COLOR' => '', 'COLORFGBG' => ''];
        $this->assertSame(MediaContext::TRUE_COLORS, MediaContext::fromEnvironment($env + ['COLORTERM' => 'truecolor', 'TERM' => 'xterm'])->colors);
        $this->assertSame(256, MediaContext::fromEnvironment($env + ['COLORTERM' => '', 'TERM' => 'xterm-256color'])->colors);
        $this->assertSame(16, MediaContext::fromEnvironment($env + ['COLORTERM' => '', 'TERM' => 'linux'])->colors);
        $this->assertSame(MediaContext::TRUE_COLORS, MediaContext::fromEnvironment($env + ['COLORTERM' => '', 'TERM' => 'xterm-kitty'])->colors, 'Unknown terminals are assumed modern.');
    }

    public function testExplicitEnvironmentDoesNotInheritProcessVariables()
    {
        $environment = ['NO_COLOR' => '1', 'COLORFGBG' => '0;15', 'COLORTERM' => 'truecolor', 'TERM' => 'xterm-256color'];
        $previous = [];
        foreach ($environment as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name.'='.$value);
        }
        try {
            $process = MediaContext::fromEnvironment();
            $this->assertSame([true, ColorScheme::Light, MediaContext::TRUE_COLORS], [$process->forcedColors, $process->colorScheme, $process->colors]);

            $provided = MediaContext::fromEnvironment(['TERM' => 'linux']);
            $this->assertSame([false, ColorScheme::Dark, 16], [$provided->forcedColors, $provided->colorScheme, $provided->colors]);

            foreach ([[], array_fill_keys(array_keys($environment), false)] as $providedEnvironment) {
                $provided = MediaContext::fromEnvironment($providedEnvironment);
                $this->assertSame([false, ColorScheme::Dark, MediaContext::TRUE_COLORS], [$provided->forcedColors, $provided->colorScheme, $provided->colors]);
            }
        } finally {
            foreach ($previous as $name => $value) {
                putenv(false === $value ? $name : $name.'='.$value);
            }
        }
    }

    public function testWithers()
    {
        $media = new MediaContext();
        $all = $media->withColorScheme(ColorScheme::Light)->withDensity(Density::Condensed)->withHighContrast()->withForcedColors()->withReducedMotion()->withCellSize(new CellSize(16, 32));
        $this->assertSame(ColorScheme::Light, $all->colorScheme);
        $this->assertSame(Density::Condensed, $all->density);
        $this->assertTrue($all->highContrast);
        $this->assertTrue($all->forcedColors);
        $this->assertTrue($all->reducedMotion);
        $this->assertEquals(new CellSize(16, 32), $all->cellSize);
        $this->assertSame(ColorScheme::Dark, $media->colorScheme, 'The original context is unchanged.');
        $this->assertNull($all->withCellSize(null)->cellSize);
        $this->assertFalse($all->withHighContrast(false)->highContrast);
        $pointer = $all->withPointer()->withColors(256);
        $this->assertTrue($pointer->pointer);
        $this->assertSame(256, $pointer->colors);
        $this->assertTrue($pointer->withCellSize(null)->pointer, 'Changing the cell size keeps the other properties.');
        $this->assertSame(256, $pointer->withCellSize(null)->colors);
    }

    public function testCellSize()
    {
        $this->assertSame(2.0, (new CellSize(16, 32))->dppx());
        $this->assertSame(1.5, (new CellSize(12, 24))->dppx());
        $this->expectException(InvalidArgumentException::class);
        new CellSize(0, 16);
    }
}
