<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\UrlValue;

final class UrlValueTest extends TestCase
{
    public function testQuotedTextIsNotAResource()
    {
        $this->assertSame('"url(fake.svg)" url("/css/real.svg")', UrlValue::resolve('"url(fake.svg)" url(real.svg)', '/css/app.css'));
        $this->assertSame('url("#local") url("data:image/svg+xml,a")', UrlValue::resolve('url("#local") url("data:image/svg+xml,a")', '/css/app.css'));
    }

    public function testImageSetStringsAndEscapedUrls()
    {
        $this->assertSame('image-set("/css/one.svg" 1x, url("/css/two.svg") 2x)', UrlValue::resolve('image-set("one.svg" 1x, url(two.svg) 2x)', '/css/app.css'));
        $this->assertSame('url("/css/icon.svg")', UrlValue::resolve('url("ic\\6f n.svg")', '/css/app.css'));
    }

    public function testUnquotedHexEscapeWhitespaceBelongsToTheEscape()
    {
        $this->assertSame('icon.svg', \Symfony\Component\HtmlRenderer\Css\ImageSource::url('url(ic\\6f n.svg)'));
        $this->assertSame('url("/css/icon.svg")', UrlValue::resolve('url(ic\\6f n.svg)', '/css/app.css'));
    }

    public function testManyResourcesAndQuotedDecoys()
    {
        $value = implode(', ', array_fill(0, 1000, '"url(fake.svg)" url(real.svg)'));
        $this->assertSame(implode(', ', array_fill(0, 1000, '"url(fake.svg)" url("/css/real.svg")')), UrlValue::resolve($value, '/css/app.css'));
    }
}
