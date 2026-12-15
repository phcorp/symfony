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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImplicitGridTrackTest extends TestCase
{
    #[DataProvider('provideTracks')]
    public function testExplicitLineCountAndUndeclaredTrackSizesRemainIndependent(string $html, array $expected)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, null, null, [], ''));
        $document = $session->getDocument();
        $items = iterator_to_array($document->querySelectorAll('i'));
        $result = $session->render();
        foreach ($expected as $id => $coordinates) {
            $bounds = $result->getBounds($document->querySelector('#'.$id))[0];
            $this->assertSame($coordinates, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
        $this->assertSame($items, iterator_to_array($document->querySelectorAll('i')));
    }

    #[DataProvider('provideAreaTrackCounts')]
    public function testAreaExtentUsesTheExistingTrackBudget(int $count, bool $rows)
    {
        $metrics = new ImplicitGridMetrics();
        if ($rows) {
            $html = '<style>#g{display:grid;width:320px;grid-template-areas:'.implode(' ', array_fill(0, $count, '"a"')).';grid-template-rows:none;grid-auto-rows:1px}</style><div id="g"><i style="grid-area:a;height:1px"></i></div>';
        } else {
            $html = '<style>#g{display:grid;width:320px;grid-template-areas:"'.implode(' ', array_fill(0, $count, 'a')).'";grid-template-columns:none;grid-auto-columns:1px}</style><div id="g"><i style="grid-area:a;height:1px"></i></div>';
        }
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, $metrics, null, [], ''));
        $source = $session->getDocument()->saveHtml();
        $session->render();
        $this->assertSame($count, $metrics->maximum);
        $this->assertSame($source, $session->getDocument()->saveHtml());
    }

    public static function provideAreaTrackCounts(): iterable
    {
        yield 'columns999' => [999, false];
        yield 'columns1000' => [1000, false];
        yield 'rows999' => [999, true];
        yield 'rows1000' => [1000, true];
    }

    #[DataProvider('provideAxes')]
    public function testOversizedAreaExtentIsRejectedBeforeTrackDistribution(bool $rows)
    {
        $metrics = new ImplicitGridMetrics();
        if ($rows) {
            $html = '<style>#g{display:grid;width:320px;grid-template-areas:'.implode(' ', array_fill(0, 1001, '"a"')).';grid-template-rows:none;grid-auto-rows:1px}</style><div id="g"><i style="grid-area:a;height:1px"></i></div>';
        } else {
            $html = '<style>#g{display:grid;width:320px;grid-template-areas:"'.implode(' ', array_fill(0, 1001, 'a')).'";grid-template-columns:none;grid-auto-columns:1px}</style><div id="g"><i style="grid-area:a;height:1px"></i></div>';
        }
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(400, 200, null, null, $metrics, null, [], ''));
        $source = $session->getDocument()->saveHtml();
        $this->expectException(\LengthException::class);
        $this->expectExceptionMessage('A grid cannot generate more than 1000 tracks along either axis.');
        try {
            $session->render();
        } finally {
            $this->assertSame(0, $metrics->maximum);
            $this->assertSame($source, $session->getDocument()->saveHtml());
        }
    }

    public static function provideAxes(): iterable
    {
        yield 'columns' => [false];
        yield 'rows' => [true];
    }

    public static function provideTracks(): iterable
    {
        yield 'absent-template' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a"></i></div>', ['a' => [0.0, 0.0, 20.0, 10.0]]];
        yield 'none-template' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template-columns:none;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a"></i></div>', ['a' => [0.0, 0.0, 20.0, 10.0]]];
        yield 'reset-template' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template:10px /60px;grid-template:none;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a"></i></div>', ['a' => [0.0, 0.0, 20.0, 10.0]]];
        yield 'areas-none' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template-areas:"a b";grid-template-columns:none;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i></div>', ['a' => [0.0, 0.0, 20.0, 10.0], 'b' => [20.0, 0.0, 20.0, 10.0]]];
        yield 'areas-one-explicit-column' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template-areas:"a b";grid-template-columns:60px;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i></div>', ['a' => [0.0, 0.0, 60.0, 10.0], 'b' => [60.0, 0.0, 20.0, 10.0]]];
        yield 'quoted-template-one-column' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template:"a b" 10px /60px;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i></div>', ['a' => [0.0, 0.0, 60.0, 10.0], 'b' => [60.0, 0.0, 20.0, 10.0]]];
        yield 'default-implicit-auto' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;}i{height:10px}</style><div id="grid"><i id="a"></i></div>', ['a' => [0.0, 0.0, 320.0, 10.0]]];
        yield 'explicit-auto' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template-columns:auto;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a"></i></div>', ['a' => [0.0, 0.0, 320.0, 10.0]]];
        yield 'none-negative-last' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template-columns:none;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-column:-1"></i></div>', ['a' => [0.0, 0.0, 20.0, 10.0]]];
        yield 'none-negative-before' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template-columns:none;grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-column:-2"></i></div>', ['a' => [0.0, 0.0, 20.0, 10.0]]];
        yield 'implicit-column-flow' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:320px;grid-template-columns:none;grid-auto-columns:20px;grid-auto-flow:column}i{height:10px}</style><div id="grid"><i id="a"></i><i id="b"></i></div>', ['a' => [0.0, 0.0, 20.0, 10.0], 'b' => [20.0, 0.0, 20.0, 10.0]]];
        yield 'areas-negative-last' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:320px;grid-template-areas:"a b";grid-template-columns:60px;'
                .'grid-auto-columns:20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-area:a"></i>'
                .'<i id="b" style="grid-area:b"></i><i id="c" style="grid-column:-1"></i></div>',
            ['a' => [0.0, 0.0, 60.0, 10.0], 'b' => [60.0, 0.0, 20.0, 10.0], 'c' => [80.0, 0.0, 20.0, 10.0]],
        ];
        yield 'area-pattern-none' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:320px;grid-template-areas:"a b";grid-template-columns:none;'
                .'grid-auto-columns:10px 20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-area:a"></i>'
                .'<i id="b" style="grid-area:b"></i><i id="c" style="grid-column:-1"></i></div>',
            ['a' => [0.0, 0.0, 10.0, 10.0], 'b' => [10.0, 0.0, 20.0, 10.0], 'c' => [30.0, 0.0, 10.0, 10.0]],
        ];
        yield 'area-pattern-one' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:320px;grid-template-areas:"a b";grid-template-columns:60px;'
                .'grid-auto-columns:10px 20px}i{height:10px}</style><div id="grid"><i id="a" style="grid-area:a"></i>'
                .'<i id="b" style="grid-area:b"></i><i id="c" style="grid-column:-1"></i></div>',
            ['a' => [0.0, 0.0, 60.0, 10.0], 'b' => [60.0, 0.0, 10.0, 10.0], 'c' => [70.0, 0.0, 20.0, 10.0]],
        ];
        yield 'rows-absent' => ['<!doctype html><style>html,body{margin:0}#grid{display:grid;width:100px;height:200px;grid-template-areas:"a" "b";grid-auto-rows:10px 20px;grid-template-columns:40px;grid-auto-columns:20px;}</style><div id="grid"><i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i></div>', ['a' => [0.0, 0.0, 40.0, 10.0], 'b' => [0.0, 10.0, 40.0, 20.0]]];
        yield 'rows-none' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:100px;height:200px;grid-template-areas:"a" "b";grid-auto-rows:10px 20px;'
                .'grid-template-columns:40px;grid-auto-columns:20px;grid-template-rows:none;}</style><div id="grid">'
                .'<i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i></div>',
            ['a' => [0.0, 0.0, 40.0, 10.0], 'b' => [0.0, 10.0, 40.0, 20.0]],
        ];
        yield 'rows-one' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:100px;height:200px;grid-template-areas:"a" "b";grid-auto-rows:10px 20px;'
                .'grid-template-columns:40px;grid-auto-columns:20px;grid-template-rows:60px;}</style><div id="grid">'
                .'<i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i></div>',
            ['a' => [0.0, 0.0, 40.0, 60.0], 'b' => [0.0, 60.0, 40.0, 10.0]],
        ];
        yield 'rows-none-negative' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:100px;height:200px;grid-template-areas:"a" "b";grid-auto-rows:10px 20px;'
                .'grid-template-columns:40px;grid-auto-columns:20px;grid-template-rows:none;}</style><div id="grid">'
                .'<i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i><i id="c" style="grid-row:-1">'
                .'</i></div>',
            ['a' => [0.0, 0.0, 40.0, 10.0], 'b' => [0.0, 10.0, 40.0, 20.0], 'c' => [0.0, 30.0, 40.0, 10.0]],
        ];
        yield 'rows-one-negative' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:100px;height:200px;grid-template-areas:"a" "b";grid-auto-rows:10px 20px;'
                .'grid-template-columns:40px;grid-auto-columns:20px;grid-template-rows:60px;}</style><div id="grid">'
                .'<i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i><i id="c" style="grid-row:-1">'
                .'</i></div>',
            ['a' => [0.0, 0.0, 40.0, 60.0], 'b' => [0.0, 60.0, 40.0, 10.0], 'c' => [0.0, 70.0, 40.0, 20.0]],
        ];
        yield 'rows-none-columnflow' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:100px;height:200px;grid-template-areas:"a" "b";grid-auto-rows:10px 20px;'
                .'grid-template-columns:40px;grid-auto-columns:20px;grid-template-rows:none;grid-auto-flow:column;}'
                .'</style><div id="grid"><i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i>'
                .'<i id="c"></i></div>',
            ['a' => [0.0, 0.0, 40.0, 10.0], 'b' => [0.0, 10.0, 40.0, 20.0], 'c' => [40.0, 0.0, 20.0, 10.0]],
        ];
        yield 'rows-one-columnflow' => [
            '<!doctype html><style>html,body{margin:0}'
                .'#grid{display:grid;width:100px;height:200px;grid-template-areas:"a" "b";grid-auto-rows:10px 20px;'
                .'grid-template-columns:40px;grid-auto-columns:20px;grid-template-rows:60px;grid-auto-flow:column;}'
                .'</style><div id="grid"><i id="a" style="grid-area:a"></i><i id="b" style="grid-area:b"></i>'
                .'<i id="c"></i></div>',
            ['a' => [0.0, 0.0, 40.0, 60.0], 'b' => [0.0, 60.0, 40.0, 10.0], 'c' => [40.0, 0.0, 20.0, 60.0]],
        ];
    }
}

class ImplicitGridMetrics implements LayoutMetricsInterface
{
    public int $maximum = 0;

    public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
    {
        return $resolved;
    }

    public function constrainLength(float $length, string $property, bool $vertical, ?FontStyle $font = null): float
    {
        return $length;
    }

    public function outsideMarkerGutter(float $naturalGroupWidth): float
    {
        return 0.0;
    }

    public function scrollbarThickness(bool $vertical, bool $thin = false): float
    {
        return 0.0;
    }

    public function distribute(array $lengths, bool $vertical): array
    {
        $this->maximum = max($this->maximum, \count($lengths));

        return $lengths;
    }
}
