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

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Internal\BackgroundImageCache;

#[RequiresPhpExtension('gd')]
final class MaskImageCacheTest extends TestCase
{
    public function testMaskStrokeVariantsDoNotChangeOrdinaryBackgroundImages()
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path fill="none" stroke="black" stroke-width="1" d="m6 9 6 6 6-6"/></svg>';
        $cache = new BackgroundImageCache();
        $plain = $cache->get($svg, 'image/svg+xml', true, false, 4, 2);
        $mask = $cache->get($svg, 'image/svg+xml', true, false, 4, 2, true);
        $this->assertNotNull($plain);
        $this->assertNotNull($mask);
        $this->assertNotSame($plain, $mask);
        $this->assertSame($plain, $cache->get($svg, 'image/svg+xml', true, false, 4, 2));
        $this->assertSame($mask, $cache->get($svg, 'image/svg+xml', true, false, 4, 2, true));
        $this->assertSame([null, null], $plain->cellAt(4, 2, 1, 0));
        $this->assertSame([null, [0, 0, 0]], $mask->cellAt(4, 2, 1, 0));
    }

    public function testMasksReuseExistingClampedSvgRasterizationWithoutANaturalSizeCutoff()
    {
        $cache = new BackgroundImageCache();
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64"><rect width="64" height="64"/></svg>';
        $this->assertNotNull($cache->get($svg, 'image/svg+xml', true, false, 4, 2, true));
        $large = str_replace('width="64"', 'width="65"', $svg);
        $this->assertNotNull($cache->get($large, 'image/svg+xml', true, false, 4, 2, true));
        $ordinary = $cache->get($large, 'image/svg+xml', true, false, 4, 2);
        $this->assertNotNull($ordinary);
        $this->assertSame($ordinary->peekSize(), $cache->get($large, 'image/svg+xml', true, false, 4, 2, true)->peekSize());
        $wide = str_replace('width="64"', 'width="1000"', $svg);
        $this->assertNotNull($cache->get($wide, 'image/svg+xml', true, false, 4, 2, true));
        $this->assertSame($cache->get($wide, 'image/svg+xml', true, false, 4, 2)->peekSize(), $cache->get($wide, 'image/svg+xml', true, false, 4, 2, true)->peekSize());
        $this->assertNull($cache->get('<svg invalid', 'image/svg+xml', true, false, 4, 2, true));
    }
}
