<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Resource;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Resource\UrlResolver;

final class UrlResolverTest extends TestCase
{
    #[DataProvider('references')]
    public function testReferences(string $reference, string $base, string $expected)
    {
        $this->assertSame($expected, UrlResolver::resolve($reference, $base));
    }

    public static function references(): iterable
    {
        yield ['https://cdn.test/a/%2e%2e/icon.svg?x=%2e#%2e', 'https://example.test/css/app.css', 'https://cdn.test/icon.svg?x=%2e#%2e'];
        yield ['//cdn.test/a/../icon.svg', 'https://example.test/css/app.css', 'https://cdn.test/icon.svg'];
        yield ['file:///assets/css/../icon.svg', 'https://example.test/css/app.css', 'file:///assets/icon.svg'];
        yield ['https://user:pass@cdn.test:8443/a/./icon.svg', 'https://example.test/css/app.css', 'https://user:pass@cdn.test:8443/a/icon.svg'];
        yield ['data:text/plain,a/../b', 'https://example.test/css/app.css', 'data:text/plain,a/../b'];
        yield ['https://cdn.test/a/%252e/%2f.svg', 'https://example.test/css/app.css', 'https://cdn.test/a/%252e/%2f.svg'];
        foreach (['%2e%2e', '%2E%2e', '.%2e', '%2E.'] as $parent) {
            yield [$parent.'/logo.svg?q=%2e%2e#%2e', 'https://example.test/assets/css/app.css', 'https://example.test/assets/logo.svg?q=%2e%2e#%2e'];
            yield [$parent, 'https://example.test/assets/css/app.css', 'https://example.test/assets/'];
        }
        yield ['%2e/logo.svg', '/assets/app.css', '/assets/logo.svg'];
        yield ['a%2eb/%252e/%2f.svg', '/assets/app.css', '/assets/a%2eb/%252e/%2f.svg'];
        yield ['../img.svg', 'https://example.test/a/b.css', 'https://example.test/img.svg'];
        yield ['./img.svg?q=../x#part', '/assets/css/app.css', '/assets/css/img.svg?q=../x#part'];
        yield ['../../img.svg', '/app.css', '/img.svg'];
        yield ['img.svg', 'file:///assets/app.css', 'file:///assets/img.svg'];
        yield ['//cdn.test/img.svg', 'https://example.test/a.css', 'https://cdn.test/img.svg'];
        yield ['?v=2', '/assets/app.css?v=1', '/assets/app.css?v=2'];
        yield ['#local', '/assets/app.css', '#local'];
        yield ['data:image/svg+xml,a', '/assets/app.css', 'data:image/svg+xml,a'];
        yield ['a.svg', 'about:blank', 'a.svg'];
        yield ['a.svg', 'data:text/css,x', 'a.svg'];
        yield ['a.svg', 'css/app.css', 'css/a.svg'];
        yield ['../a.svg', 'css/app.css', 'a.svg'];
        yield ['img.svg', 'https://user:pass@example.test:8443/a/app.css', 'https://user:pass@example.test:8443/a/img.svg'];
    }
}
