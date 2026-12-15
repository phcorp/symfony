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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class InlinePercentageContainingBlockTest extends TestCase
{
    #[DataProvider('provideInlineConstraints')]
    public function testNormalInlineDescendantsUseTheBlockContainingSize(string $wrapper, string $style, float $width)
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="16"><rect width="64" height="16" fill="red"/></svg>';
        $html = '<!doctype html><style>html,body,p{margin:0;padding:0}p{width:40px;position:relative}img{'.$style.'}</style><p>A '.str_replace('IMAGE', '<img id="image" src="data:image/svg+xml,'.rawurlencode($svg).'" width="64" height="16">', $wrapper).' Z</p>';
        $document = \Dom\HTMLDocument::createFromString($html, \LIBXML_NOERROR);
        $image = $document->getElementById('image');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(320, 160, new MonospaceTextMeasurer(), null, null, new FontStyle('monospace', 16, 16)));
        $this->assertSame($width, $result->getBounds($image)[0]->width);
        $this->assertSame($image, $document->getElementById('image'));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideInlineConstraints(): iterable
    {
        foreach (['<span>IMAGE</span>', '<span><a>IMAGE</a></span>', '<span style="position:relative">IMAGE</span>'] as $index => $wrapper) {
            yield 'max '.$index => [$wrapper, 'max-width:100%', 40.0];
            yield 'width '.$index => [$wrapper, 'width:50%', 20.0];
            yield 'minimum '.$index => [$wrapper, 'width:1px;min-width:50%', 20.0];
            yield 'padding '.$index => [$wrapper, 'width:10px;padding-left:10%;padding-right:10%', 18.0];
        }
        yield 'inline block owns its width' => ['<span style="display:inline-block;width:80px"><span>IMAGE</span></span>', 'width:50%', 40.0];
        yield 'block owns its width' => ['<div style="width:80px"><span>IMAGE</span></div>', 'width:50%', 40.0];
        yield 'float reduces line room, not containing block' => ['<i style="float:left;width:16px;height:16px"></i><span>IMAGE</span>', 'max-width:100%', 40.0];
        yield 'absolute child retains positioned block' => ['<span><span>IMAGE</span></span>', 'position:absolute;left:0;width:50%', 20.0];
    }
}
