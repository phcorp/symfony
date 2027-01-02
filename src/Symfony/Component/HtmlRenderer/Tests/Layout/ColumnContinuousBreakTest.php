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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ColumnContinuousBreakTest extends TestCase
{
    #[DataProvider('provideFragments')]
    public function testBlankFragmentableAreasCanBalanceBetweenLineBoundaries(string $content, int $count, float $height, int $textCount)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="columns" style="columns:'.$count.';column-gap:0">'.$content.'</div>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertEqualsWithDelta($height, $result->getBounds($document->getElementById('columns'))[0]->height, 1e-9);
        $this->assertCount($textCount, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideFragments(): iterable
    {
        yield 'empty block' => ['<div style="height:64px"></div>', 2, 32.0, 0];
        // Chrome: the columns are 64 / 3 rounded up to a layout unit tall
        yield 'empty block three columns' => ['<div style="height:64px"></div>', 3, 21.34375, 0];
        yield 'float with one line' => ['<div style="float:left;width:10.5px;height:64px">F</div>', 2, 32.0, 1];
        yield 'float three columns' => ['<div style="float:left;width:10.5px;height:64px">F</div>', 3, 21.34375, 1];
        yield 'text line boxes cannot fragment' => ['<div style="float:left;width:10.5px;height:64px;line-height:32px">F</div>', 3, 32.0, 1];
        yield 'relative empty block uses logical breaks' => ['<div style="height:64px;position:relative;top:80px"></div>', 2, 32.0, 0];
        yield 'zero height empty block' => ['<div style="height:0"></div>', 2, 0.0, 0];
        yield 'zero height empty float' => ['<div style="float:left;width:10.5px;height:0"></div>', 2, 0.0, 0];
        yield 'inline block remains monolithic' => ['<div style="display:inline-block;width:10.5px;height:64px">F</div>', 2, 64.0, 1];
        yield 'scroll container remains monolithic' => ['<div style="overflow:hidden;height:64px">F</div>', 2, 64.0, 1];
    }

    public function testBlockImagesRemainMonolithic()
    {
        $url = 'data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg" width="10" height="64"/>');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body{margin:0;padding:0}</style><div id="columns" style="columns:2;column-gap:0"><img style="display:block;width:10.5px;height:64px" src="'.$url.'"></div>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $this->assertSame(64.0, $result->getBounds($document->getElementById('columns'))[0]->height);
        $this->assertCount(1, array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'svg' === $operation['type']));
    }
}
