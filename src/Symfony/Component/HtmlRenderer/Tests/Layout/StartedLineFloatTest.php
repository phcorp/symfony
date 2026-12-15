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

final class StartedLineFloatTest extends TestCase
{
    #[DataProvider('provideFloats')]
    public function testFloatsRespectContentAlreadyOnTheCurrentLine(string $before, string $side, array $expected, int $height = 16)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style>'.$before.'<div id="float" style="float:'.$side.';width:10.5px;height:'.$height.'px">R</div><p>C</p>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 160));
        $positions = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type'] && \in_array($operation['text'], ['B', 'R', 'C'], true)) {
                $positions[$operation['text']] = [$operation['x'], $operation['y']];
            }
        }
        $this->assertSame($expected, array_intersect_key($positions, $expected));
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideFloats(): iterable
    {
        yield 'left on a started line' => ['B', 'left', ['R' => [0.0, 0.0], 'B' => [10.5, 0.0], 'C' => [0.0, 16.0]]];
        yield 'zero height does not exclude earlier text' => ['B', 'left', ['R' => [0.0, 0.0], 'B' => [0.0, 0.0], 'C' => [0.0, 16.0]], 0];
        yield 'short float excludes the whole line' => ['B', 'left', ['R' => [0.0, 0.0], 'B' => [10.5, 0.0], 'C' => [0.0, 16.0]], 8];
        yield 'tall float also excludes the following line' => ['B', 'left', ['R' => [0.0, 0.0], 'B' => [10.5, 0.0], 'C' => [10.5, 16.0]], 32];
        yield 'zero height still respects preceding atomic width' => ['<span style="display:inline-block;width:152px;height:16px">B</span>', 'left', ['R' => [0.0, 16.0], 'B' => [0.0, 0.0], 'C' => [0.0, 16.0]], 0];
        yield 'right on a started line' => ['B', 'right', ['R' => [149.5, 0.0], 'B' => [0.0, 0.0], 'C' => [0.0, 16.0]]];
        yield 'left beside pulled-up text' => ['<p>A0</p><p style="margin-bottom:-16px">A1</p>B', 'left', ['R' => [0.0, 16.0], 'B' => [10.5, 16.0], 'C' => [0.0, 32.0]]];
        yield 'right beside pulled-up text' => ['<p>A0</p><p style="margin-bottom:-16px">A1</p>B', 'right', ['R' => [149.5, 16.0], 'B' => [0.0, 16.0], 'C' => [0.0, 32.0]]];
        yield 'left does not fit after atomic content' => ['<span style="display:inline-block;width:152px;height:16px">B</span>', 'left', ['R' => [0.0, 16.0], 'B' => [0.0, 0.0], 'C' => [10.5, 16.0]]];
        yield 'right does not fit after atomic content' => ['<span style="display:inline-block;width:152px;height:16px">B</span>', 'right', ['R' => [149.5, 16.0], 'B' => [0.0, 0.0], 'C' => [0.0, 16.0]]];
    }
}
