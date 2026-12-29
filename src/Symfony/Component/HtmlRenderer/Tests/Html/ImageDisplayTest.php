<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImageDisplayTest extends TestCase
{
    #[DataProvider('displays')]
    public function testComputedDisplayRemainsSeparateFromReplacedImageGeometry(bool $valid, string $declaration, string $expected)
    {
        $source = $valid ? 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20"><rect width="20" height="20"/></svg>') : 'data:image/png;base64,aW52YWxpZA==';
        $result = (new HtmlRenderer())->render('<!doctype html><style>html,body{margin:0}img{width:20px;height:20px;border:1px solid;'.$declaration.'}</style><img src="'.$source.'" alt="">', new RenderingContext(200, 100));
        $image = $result->getDocument()->querySelector('img');
        $this->assertSame($expected, $result->getComputedStyle($image)['display']);
        $bounds = $result->getBounds($image)[0];
        $this->assertSame(22.0, $bounds->width);
        $this->assertSame(22.0, $bounds->height);
    }

    public static function displays(): iterable
    {
        yield 'default valid image' => [true, '', 'inline'];
        yield 'default failed empty image' => [false, '', 'inline'];
        yield 'authored inline image' => [true, 'display:inline', 'inline'];
        yield 'authored atomic image' => [true, 'display:inline-block', 'inline-block'];
        yield 'authored block image' => [true, 'display:block', 'block'];
        yield 'failed atomic image' => [false, 'display:inline-block', 'inline-block'];
    }
}
