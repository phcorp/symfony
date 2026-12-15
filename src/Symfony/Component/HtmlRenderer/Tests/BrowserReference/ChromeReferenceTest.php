<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ChromeReferenceTest extends TestCase
{
    #[DataProvider('cases')]
    public function testMatchesRecordedChrome(array $case)
    {
        $comparison = ChromeFixture::compare($case, __DIR__.'/../Fixtures/BrowserReference');
        $this->assertSame([], $comparison['differences'], json_encode($comparison['differences'], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    public static function cases(): iterable
    {
        $manifest = json_decode(file_get_contents(__DIR__.'/../Fixtures/BrowserReference/manifest.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($manifest['cases'] as $case) {
            yield $case['id'] => [$case];
        }
    }
}
