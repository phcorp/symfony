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

final class ColumnFlowExtentTest extends TestCase
{
    #[DataProvider('provideLastMargins')]
    public function testNegativeLastMarginsDoNotDiscardTheLastColumnContent(string $margin, bool $nested)
    {
        $content = '<p id="p1">p1</p><p id="p2">p2</p><p id="p3">p3</p><p id="p4" style="margin-bottom:'.$margin.'">p4</p>';
        if ($nested) {
            $content = '<section>'.$content.'</section>';
        }
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}#columns{width:160px;border:1px solid;columns:2}</style><div id="columns">'.$content.'</div>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame(['p1', 'p2', 'p3', 'p4'], array_column($text, 'text'));
        $this->assertSame([[1.0, 1.0], [1.0, 17.0], [89.0, 1.0], [89.0, 17.0]], \array_map(static fn (array $operation): array => [$operation['x'], $operation['y']], $text));
        $this->assertSame(34.0, $result->getBounds($document->getElementById('columns'))[0]->height);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideLastMargins(): iterable
    {
        yield 'normal' => ['0', false];
        yield 'negative last margin' => ['-16px', false];
        yield 'larger negative margin' => ['-32px', false];
        yield 'fractional negative margin' => ['-7.25px', false];
        yield 'nested negative last margin' => ['-16px', true];
    }

    public function testRelativeAndPositionedPaintingDoNotIncreaseTheFlowExtent()
    {
        foreach (['position:relative;top:80px', 'transform:translateY(80px)'] as $effect) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="columns" style="columns:2;width:160px"><p>p1</p><p>p2</p><p>p3</p><p style="margin-bottom:-16px;'.$effect.'">p4</p><span style="position:absolute;top:500px">outside</span></div>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
            $this->assertSame(32.0, $result->getBounds($document->getElementById('columns'))[0]->height);
        }
    }

    public function testClippedOverflowDoesNotIncreaseTheColumnFlowExtent()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style><div id="columns" style="columns:2;width:160px"><div style="height:0;overflow:hidden"><p>p1</p><p>p2</p><p>p3</p><p>p4</p></div></div><p id="after">C</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 200));
        $this->assertSame(0.0, $result->getBounds($document->getElementById('columns'))[0]->height);
        $this->assertSame(0.0, $result->getBounds($document->getElementById('after'))[0]->y);
    }
}
