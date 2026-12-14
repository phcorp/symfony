<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Gui\Html\DisplayListEncoder;
use Symfony\Component\Gui\Html\DocumentStyle;
use Symfony\Component\Gui\Tests\Fixtures\HostStub;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderSession;

#[RequiresPhpExtension('dom')]
class DisplayListEncoderTest extends TestCase
{
    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        if (!class_exists(RenderSession::class)) {
            $this->markTestSkipped('The HtmlRenderer component is not installed.');
        }
    }

    /**
     * @param list<array<string, mixed>> $expected
     */
    #[DataProvider('provideStyles')]
    public function testEncode(string $style, array $expected)
    {
        $this->assertEquals($expected, $this->encode('<div style="position: absolute; left: 10px; top: 20px; width: 40px; height: 30px; '.$style.'"></div>'));
    }

    public static function provideStyles(): iterable
    {
        $red = [255, 0, 0, 1];
        yield 'color' => ['background: rgb(255 0 0 / 50%)', [['o' => 'fill', 'rect' => [10, 20, 40, 30], 'color' => [255, 0, 0, 0.5]]]];
        yield 'transparent' => ['background: transparent', []];
        yield 'out of the surface' => ['background: red; left: 500px', []];
        yield 'whole pixels' => ['background: red; left: 10.4px; width: 40.3px', [['o' => 'fill', 'rect' => [10, 20, 41, 30], 'color' => $red]]];
        yield 'radius fitted to the box' => ['background: red; border-radius: 100px', [['o' => 'fill', 'rect' => [10, 20, 40, 30], 'radii' => [15, 15, 15, 15, 15, 15, 15, 15], 'color' => $red]]];
        yield 'border' => ['border: 2px solid red', [['o' => 'ring', 'rect' => [10, 20, 44, 34], 'inner' => [12, 22, 40, 30], 'color' => $red]]];
        yield 'one side' => ['border-bottom: 2px solid red', [['o' => 'ring', 'rect' => [10, 20, 40, 32], 'inner' => [10, 20, 40, 30], 'color' => $red]]];
        yield 'double border' => ['border: 3px double red', [
            ['o' => 'ring', 'rect' => [10, 20, 46, 36], 'inner' => [11, 21, 44, 34], 'color' => $red],
            ['o' => 'ring', 'rect' => [12, 22, 42, 32], 'inner' => [13, 23, 40, 30], 'color' => $red],
        ]];
        yield 'sides of two colors' => ['border-top: 2px solid red; border-left: 2px solid blue', [
            ['o' => 'poly', 'points' => [10, 20, 52, 20, 52, 22, 12, 22], 'color' => $red],
            ['o' => 'poly', 'points' => [10, 52, 10, 20, 12, 22, 12, 52], 'color' => [0, 0, 255, 1]],
        ]];
        yield 'opacity' => ['background: red; opacity: .5', [['o' => 'opacity', 'opacity' => 0.5], ['o' => 'fill', 'rect' => [10, 20, 40, 30], 'color' => $red], ['o' => 'pop']]];
        yield 'invisible' => ['background: red; opacity: 0', []];
        yield 'clip without content' => ['overflow: hidden', []];
        yield 'shadow' => ['box-shadow: 1px 2px 3px red', [['o' => 'shadow', 'rect' => [11, 22, 40, 30], 'hole' => [10, 20, 40, 30], 'blur' => 3, 'color' => $red]]];
        yield 'shadow as an outline' => ['box-shadow: 0 0 0 2px red', [['o' => 'ring', 'rect' => [8, 18, 44, 34], 'inner' => [10, 20, 40, 30], 'color' => $red]]];
        yield 'gradient' => ['background: linear-gradient(to right, red, blue)', [['o' => 'gradient', 'rect' => [10, 20, 40, 30], 'line' => [10, 35, 50, 35], 'stops' => [[0, $red], [1, [0, 0, 255, 1]]]]]];
        yield 'repeating gradient' => ['background: repeating-linear-gradient(to right, red 0 10px, blue 10px 20px)', [['o' => 'gradient', 'rect' => [10, 20, 40, 30], 'line' => [10, 35, 50, 35], 'stops' => [[0, $red], [0.25, $red], [0.25, [0, 0, 255, 1]], [0.5, [0, 0, 255, 1]], [0.5, $red], [0.75, $red], [0.75, [0, 0, 255, 1]], [1, [0, 0, 255, 1]]]]]];
    }

    public function testTransformsAreKeptAndWhatTheyMoveOutIsNotSent()
    {
        $box = '<div style="width: 10px; height: 10px; background: red; transform: %s"></div>';

        $this->assertSame(['transform', 'fill', 'pop'], array_column($this->encode(\sprintf($box, 'rotate(45deg)')), 'o'));
        $this->assertSame([], $this->encode(\sprintf($box, 'translateX(1000px)')));
        $this->assertContains('fill', array_column($this->encode('<div style="position: absolute; left: 1000px; width: 10px; height: 10px; background: red; transform: translateX(-900px)"></div>'), 'o'));
    }

    public function testText()
    {
        $ops = $this->encode('<p style="font: italic bold 20px/1 Foo, serif; letter-spacing: 1px; text-decoration: underline">Some text</p>');

        $this->assertSame(['fill', 'text'], array_column($ops, 'o'), 'An underline is under the text');
        $this->assertSame(['family' => ['Foo', 'serif'], 'size' => 20, 'weight' => 700, 'italic' => true], array_replace($ops[1]['font'], ['size' => (int) $ops[1]['font']['size'], 'weight' => (int) $ops[1]['font']['weight']]));
        $this->assertSame(['Some text', 1], [$ops[1]['text'], $ops[1]['letterSpacing']]);
        $this->assertSame($ops[1]['x'], $ops[0]['rect'][0]);
        $this->assertGreaterThan($ops[1]['y'], $ops[0]['rect'][1]);
    }

    public function testABackgroundRepeatsInItsBox()
    {
        $encoder = new DisplayListEncoder();
        $ops = $this->encode('<div style="position: absolute; left: 0; top: 0; width: 25px; height: 10px; background: url('.self::PNG.') 5px 0 / 10px 10px repeat-x"></div>', $encoder);

        $this->assertCount(1, $ops);
        $this->assertSame([[0, 0, 25, 10], [-5, 0, 10, 10], [3, 1]], [$ops[0]['rect'], $ops[0]['tile'], $ops[0]['count']]);
        $this->assertSame([$ops[0]['image']], array_keys($encoder->getImages()));
    }

    public function testSvgImagesAreForHostsThatDrawThem()
    {
        $html = '<img width="10" height="10" src="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%2210%22 height=%2210%22/%3E">';

        $this->assertSame([], $this->encode($html));
        $this->assertContains('image', array_column($this->encode($html, new DisplayListEncoder(svg: true)), 'o'));
    }

    public function testEveryOperationFollowsTheProtocol()
    {
        $html = '';
        foreach (['dotted', 'dashed', 'double', 'groove', 'ridge', 'inset', 'outset'] as $style) {
            $html .= '<p style="border: 5px '.$style.' #369; border-radius: 8px">'.$style.'</p>';
        }
        $html .= '<div style="height: 20px; background: conic-gradient(red, blue)"></div>'
            .'<div style="height: 20px; background: radial-gradient(in oklch, red, rgb(0 0 255 / .2))"></div>'
            .'<div style="height: 20px; background: url('.self::PNG.') 0 0 / 4px 4px"></div>'
            .'<div style="height: 20px; overflow: auto; border-radius: 4px"><div style="height: 99px">a<br>b</div></div>'
            .'<p style="text-shadow: 1px 1px red; text-decoration: wavy overline line-through">Text</p>'
            .'<table border style="border-collapse: collapse"><tr><td style="border: 3px double red">1<td>2</table>'
            .'<p style="background: linear-gradient(red, blue); background-clip: text; color: transparent">Clipped</p><p dir="rtl">שלום</p>';
        $ops = $this->encode($html, new DisplayListEncoder(), 2000);

        HostStub::validate(json_decode(json_encode(['type' => 'patch', 'ops' => [['op' => 'splice', 'id' => 1, 'from' => 0, 'remove' => 0, 'insert' => $ops]]])));
        $this->assertEqualsCanonicalizing(['fill', 'ring', 'poly', 'stroke', 'text', 'tiles', 'gradient', 'clip', 'transform', 'pop'], array_values(array_unique(array_column($ops, 'o'))));
        $depth = 0;
        foreach ($ops as $op) {
            $depth += match ($op['o']) {
                'clip', 'transform', 'opacity' => 1,
                'pop' => -1,
                default => 0,
            };
            $this->assertGreaterThanOrEqual(0, $depth);
        }
        $this->assertSame(0, $depth, 'What is pushed is popped');
    }

    public function testWavesAreDrawnInSightOnly()
    {
        $wave = static fn (float $from, float $to, array $push = []): array => (new DisplayListEncoder())->encode(new DisplayList([
            ...$push,
            ['type' => 'line', 'x1' => $from, 'y1' => 10, 'x2' => $to, 'y2' => 10, 'width' => 1, 'style' => 'wavy', 'color' => 'red'],
        ]), 400, 300);

        $points = $wave(-1e9, 1e9)[0]['points'];
        $this->assertLessThan(900, \count($points));
        $this->assertLessThanOrEqual(0, $points[0]);
        $this->assertGreaterThanOrEqual(400, $points[\count($points) - 2]);
        $this->assertSame($wave(0, 400)[0]['points'][3], $wave(-4e6, 400)[0]['points'][3], 'The wave is where the whole one is');
    }

    public function testAConicGradientIsOneWedgeByColor()
    {
        $ops = $this->encode('<div style="position: absolute; width: 400px; height: 300px; background: conic-gradient(red 0 25%, blue 0 50%, red 0 75%, blue 0) 0 0 / 20px 20px"></div>');

        $this->assertCount(300 * 4, array_filter($ops, static fn (array $op): bool => 'poly' === $op['o']));
    }

    public function testTheOperationsFitInAMessage()
    {
        $ops = $this->encode(str_repeat('<div style="position: absolute; width: 400px; height: 300px; background: conic-gradient(red, blue) 0 0 / 10px 10px"></div>', 8).'<p>after');

        $this->assertLessThan(12 * 1024 * 1024, \strlen(json_encode($ops)));
        $count = array_count_values(array_column($ops, 'o'));
        $this->assertSame($count['clip'] ?? 0, $count['pop'] ?? 0, 'What is pushed is popped');
    }

    #[DataProvider('provideOperationsOfManyParts')]
    public function testThePartsOfAnOperationFitInAMessageToo(string $html, string $kind)
    {
        $ops = $this->encode($html.'<p>after');

        $this->assertLessThan(8 * 1024 * 1024, \strlen(json_encode($ops)));
        $count = array_count_values(array_column($ops, 'o'));
        $this->assertGreaterThan(0, $count[$kind]);
        $this->assertSame(($count['clip'] ?? 0) + ($count['transform'] ?? 0), $count['pop'] ?? 0, 'What is pushed is popped');
    }

    public static function provideOperationsOfManyParts(): iterable
    {
        $many = static fn (int $count, string $part): string => implode(', ', array_fill(0, $count, $part));

        yield 'text shadows' => ['<p style="white-space: nowrap; text-shadow: '.$many(128, '1px 1px red').'">'.str_repeat('x', 100000), 'text'];
        yield 'box shadows' => [str_repeat('<div style="position: absolute; width: 9px; height: 9px; box-shadow: '.$many(128, '1px 1px 1px red').'"></div>', 300), 'shadow'];
        yield 'stops' => [str_repeat('<div style="position: absolute; width: 400px; height: 9px; background-image: repeating-linear-gradient(90deg, '.$many(10, 'red, rgb(0 0 255 / .5)').' 2px)"></div>', 30), 'gradient'];
    }

    public function testTheShadowOfAHugeBoxIsThatOfItsPartInSight()
    {
        $shadow = fn (float $top): array => array_find($this->encode('<div style="position: absolute; top: '.$top.'px; left: 10px; width: 100px; height: 1000000px; box-shadow: 0 0 8px red"></div>'), static fn (array $op): bool => 'shadow' === $op['o']);
        $op = $shadow(-5000);

        $this->assertLessThan(3000, $op['rect'][3]);
        $this->assertLessThan(0, $op['rect'][1]);
        $this->assertGreaterThan(300, $op['rect'][1] + $op['rect'][3]);
        $this->assertSame($op['rect'][3], $shadow(-5010)['rect'][3], 'Scrolling a little does not change its size');
    }

    public function testOnlyTheTilesInSightAreSent()
    {
        $tiles = fn (string $background): array => array_values(array_filter($this->encode('<div style="position: absolute; left: 0; top: -500000px; width: 1000000px; height: 1000000px; background: url('.self::PNG.') '.$background.'"></div>'), static fn (array $op): bool => 'tiles' === $op['o']));

        $this->assertLessThanOrEqual([42, 32], $tiles('0 0 / 10px 10px')[0]['count']);
        $row = $tiles('0 500000px / 10px 10px repeat-x')[0];
        $this->assertSame([0, 10], [$row['rect'][1], $row['rect'][3]], 'A row of tiles is a row high, also when a host fills it with a pattern');
    }

    public function testTheBlurOfAShadowIsBounded()
    {
        $ops = $this->encode('<div style="width: 100px; height: 100px; box-shadow: inset 0 0 100000px red"></div>');

        $this->assertEquals(1000, array_find($ops, static fn (array $op): bool => 'shadow' === $op['o'])['blur']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function encode(string $html, DisplayListEncoder $encoder = new DisplayListEncoder(), float $height = 300): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$html, \LIBXML_NOERROR);
        $session = new RenderSession($document, new RenderingContext(400, $height, userAgentStylesheet: DocumentStyle::getStyleSheet('light')));

        return $encoder->encode($session->render()->getDisplayList(), 400, $height);
    }
}
