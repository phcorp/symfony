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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

#[RequiresPhpExtension('gd')]
final class ImageShapeOutsideTest extends TestCase
{
    #[DataProvider('provideChromeImageShapes')]
    public function testChromeImageShapes(string $tag, string $style, array $edges, bool $forced)
    {
        $url = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/shape-triangle.png'));
        $html = '<!doctype html><style>body{margin:0;width:240px;font:16px/16px monospace}p{margin:0}</style><'.$tag.' id="float" '.('img' === $tag ? 'src="'.$url.'" ' : '').'style="float:left;shape-outside:url('.$url.');'.$style.'">'.('img' === $tag ? '' : '</'.$tag.'>').'<p id="text">'.str_repeat('ab cd ef gh ij kl mn op qr st uv wx yz ', 8).'</p>';
        $document = \Dom\HTMLDocument::createFromString($html);
        $source = $document->saveHtml();
        $owner = $document->getElementById('float');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(240, 300, null, null, null, null, ['forced-colors' => $forced ? 'active' : 'none']));
        $lines = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        foreach ($edges as $row => $edge) {
            $this->assertSame((float) $edge, $lines[$row]['x']);
            $this->assertSame($row * 16.0, $lines[$row]['y']);
        }
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($owner, $document->getElementById('float'));
        $this->assertSame($document->getElementById('text'), $result->getElementAt($lines[0]['x'] + 1, 8));
    }

    public function testNonfiniteParsedThresholdsClampAtTheUsedValue()
    {
        $url = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__.'/../Fixtures/shape-quarters.png'));
        foreach (['1e309' => [0.0, 0.0], '-1e309' => [32.0, 16.0], 'calc(infinity)' => [0.0, 0.0], 'calc(-infinity)' => [32.0, 16.0], 'calc(NaN)' => [32.0, 16.0]] as $value => $expected) {
            $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body{margin:0;font:16px/16px monospace}p{margin:0}</style><div style="float:left;width:32px;height:32px;shape-outside:url('.$url.');shape-image-threshold:'.$value.'"></div><p>'.str_repeat('ab cd ef gh ij ', 8).'</p>');
            $result = (new HtmlRenderer())->render($document, new RenderingContext(240, 300));
            $positions = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'x');
            $this->assertSame($expected, \array_slice($positions, 0, 2), $value);
        }
    }

    public static function provideChromeImageShapes(): iterable
    {
        yield 'natural div' => ['div', 'width:128px;height:64px', [16, 32, 48, 64, 0], false];
        yield 'natural taller div' => ['div', 'width:128px;height:128px', [16, 32, 48, 64, 0], false];
        yield 'margin box clip' => ['div', 'width:32px;height:64px', [16, 32, 32, 32, 0], false];
        yield 'natural extends into margin' => ['div', 'width:32px;height:64px;margin-right:96px', [16, 32, 48, 64, 0], false];
        yield 'image fill' => ['img', 'width:128px;height:64px;object-fit:fill', [32, 64, 96, 128, 0], false];
        yield 'image cover' => ['img', 'width:128px;height:64px;object-fit:cover;object-position:100% 100%', [80, 96, 112, 128, 0], false];
        yield 'image cover top margin' => ['img', 'width:128px;height:64px;margin-top:32px;object-fit:cover;object-position:100% 100%', [0, 0, 80, 96, 112, 128, 0], false];
        yield 'generic forced keeps alpha' => ['div', 'width:128px;height:64px', [16, 32, 48, 64, 0], true];
        yield 'top margin' => ['div', 'width:64px;height:64px;margin-top:32px', [0, 0, 16, 32, 48, 64, 0], false];
    }
}
