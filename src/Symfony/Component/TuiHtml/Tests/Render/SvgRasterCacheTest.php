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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\TuiHtml\Internal\BackgroundImageCache;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class SvgRasterCacheTest extends TestCase
{
    public function testVisibleSvgsAreRasterizedOnceAcrossFramesAndHiddenOnesNever()
    {
        if (!\function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD required.');
        }
        $svg = static fn (string $color): string => '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="32" viewBox="0 0 2 2"><rect width="2" height="2" fill="'.$color.'"/></svg>';
        $list = new DisplayList([
            ['type' => 'svg', 'x' => 0.0, 'y' => 0.0, 'width' => 16.0, 'height' => 32.0, 'data' => $svg('red'), 'color' => '#000000'],
            ['type' => 'svg', 'x' => 0.0, 'y' => 160.0, 'width' => 16.0, 'height' => 32.0, 'data' => $svg('blue'), 'color' => '#000000'],
        ]);
        $cache = new BackgroundImageCache();
        $first = (new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(), $cache))->render($list, 4, 4);
        $this->assertCount(1, new \ReflectionProperty($cache, 'entries')->getValue($cache));
        $second = (new DisplayListRenderer(new TerminalTextMeasurer(), new MediaContext(), $cache))->render($list, 4, 4);
        $this->assertCount(1, new \ReflectionProperty($cache, 'entries')->getValue($cache));
        $this->assertSame($first, $second);
        $this->assertSame($first, (new DisplayListRenderer())->render($list, 4, 4));
        $this->assertStringContainsString('38;2;255;0;0', implode('', $first));
    }
}
