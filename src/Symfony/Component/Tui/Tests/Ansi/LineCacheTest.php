<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Ansi;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\LineCache;

class LineCacheTest extends TestCase
{
    public function testTheOldestHalfIsForgottenWhenThereAreTooManyEntries()
    {
        $cache = [];
        $bytes = 0;
        for ($i = 0; $i < LineCache::MAX_ENTRIES; ++$i) {
            LineCache::store($cache, $bytes, "line $i", $i);
        }
        $this->assertCount(LineCache::MAX_ENTRIES, $cache);
        $this->assertSame(1, LineCache::store($cache, $bytes, 'last', 1));
        $this->assertCount(LineCache::MAX_ENTRIES / 2 + 1, $cache);
        $this->assertArrayNotHasKey('line 0', $cache);
        $this->assertArrayHasKey('line '.(LineCache::MAX_ENTRIES - 1), $cache);
        $this->assertSame(array_sum(\array_map('strlen', array_keys($cache))), $bytes);
    }

    public function testTheBytesOfTheValuesCountToo()
    {
        $cache = [];
        $bytes = 0;
        $long = str_repeat('x', intdiv(LineCache::MAX_BYTES, 2));
        LineCache::store($cache, $bytes, 'a', $long);
        LineCache::store($cache, $bytes, 'b', $long);
        $this->assertSame(2 + 2 * \strlen($long), $bytes);
        LineCache::store($cache, $bytes, 'c', 'y');
        $this->assertSame(['b', 'c'], array_keys($cache));
        $this->assertSame(1 + \strlen($long) + 2, $bytes);
    }
}
