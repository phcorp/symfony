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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\Layout\LayoutUnits;

final class SharedStylesTest extends TestCase
{
    public function testLongStylesAreSharedByAHashOfTheirContent()
    {
        $units = new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false);
        // Pages that set many custom properties give every element a long style
        $style = ['display' => 'inline'];
        for ($i = 0; $i < 400; ++$i) {
            $style['--property-'.$i] = str_repeat('x', 20);
        }

        $this->assertSame($style, $units->shared($style));
        $this->assertSame($style, $units->shared($style));
        $this->assertCount(1, $this->styles($units));
        $this->assertSame(32, \strlen(array_key_first($this->styles($units))));
    }

    public function testTheSharedStylesAreBounded()
    {
        $units = new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false);
        for ($i = 0; $i < 3000; ++$i) {
            $units->shared(['margin-left' => $i.'px']);
        }

        $this->assertLessThanOrEqual(1024, \count($this->styles($units)));
    }

    public function testTheSharedStylesAreBoundedInBytes()
    {
        $units = new LayoutUnits(new MonospaceTextMeasurer(), null, [], null, false);
        // Styles of about 64 KiB each: 8 MiB hold fewer than 130 of them, far below the 1024 styles
        for ($i = 0; $i < 300; ++$i) {
            $units->shared(['--index' => (string) $i, '--long' => str_repeat('x', 65536)]);
        }
        $styles = $this->styles($units);

        $this->assertLessThan(130, \count($styles));
        $this->assertLessThanOrEqual(8 * 1024 * 1024, array_sum(\array_map(static fn (array $style): int => \strlen(serialize($style)), $styles)));
        // The last style is kept after the clear
        $this->assertSame('299', end($styles)['--index']);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function styles(LayoutUnits $units): array
    {
        return (new \ReflectionProperty(LayoutUnits::class, 'styles'))->getValue($units);
    }
}
