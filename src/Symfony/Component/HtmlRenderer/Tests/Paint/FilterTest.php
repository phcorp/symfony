<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Paint;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Paint\Filter;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class FilterTest extends TestCase
{
    public function testCssColorFunctionsKeepOrderUnitsAndClamping()
    {
        $filter = Filter::parse('invert(100%) grayscale() brightness(50%)');
        $this->assertSame([['invert', 1.0], ['grayscale', 1.0], ['brightness', 0.5]], $filter->functions);
        $this->assertSame([['invert', 1.0], ['hue-rotate', 180.0]], Filter::parse('INVERT(100%) HUE-ROTATE(.5TURN)')->functions);
        $this->assertSame([100, 100, 100], $filter->apply([255, 0, 0]));
        $this->assertSame([0, 109, 109], Filter::parse('hue-rotate(.5turn)')->apply([255, 0, 0]));
        $this->assertSame([255, 0, 0], Filter::parse('saturate(2)')->apply([255, 0, 0]));
        $this->assertSame([128, 0, 128], Filter::parse('opacity(50%)')->apply([255, 0, 0], [0, 0, 255]));
    }

    public function testInvalidColorFunctionsAreRejectedAsAWhole()
    {
        foreach (['', 'none', 'invert(-1)', 'invert(1px)', 'hue-rotate(infinity)', 'invert(1) nonsense(2)', 'blur(2px)'] as $value) {
            $this->assertNull(Filter::parse($value), $value);
        }
    }

    public function testSpatialFiltersAreSeparatedWithoutLosingTheirArguments()
    {
        $this->assertSame(['grayscale(50%) brightness(1.2)', '1px 2px rgb(0 0 0 / .5), 0 3px red'], Filter::split('grayscale(50%) drop-shadow(1px 2px rgb(0 0 0 / .5)) blur(2px) brightness(1.2) drop-shadow(0 3px red)'));
        $this->assertSame([null, ''], Filter::split('grayscale(1) invalid'));
    }

    public function testPaintingGroupsAnElementsContentWithoutInheritingTheFilter()
    {
        $renderer = new HtmlRenderer();
        $html = '<div style="filter:invert(1);background:red">A<span>B</span><i style="filter:grayscale(.5)">C</i></div><p>D</p>';
        $result = $renderer->render($html, new RenderingContext(200, 200));
        $operations = $result->getDisplayList()->getOperations();
        $filtered = array_values(array_filter($operations, static fn (array $op) => \in_array($op['type'], ['push-filter', 'pop-filter', 'text'], true)));
        $this->assertSame(['text', 'push-filter', 'text', 'text', 'push-filter', 'text', 'pop-filter', 'pop-filter'], array_column($filtered, 'type'));
        $this->assertSame([['invert', 1.0]], $filtered[1]['functions']);
        $this->assertSame([['grayscale', 0.5]], $filtered[4]['functions']);
        $this->assertSame('D', $filtered[0]['text']);
        $this->assertSame($operations, $renderer->render($html, new RenderingContext(200, 200))->getDisplayList()->getOperations());
        $this->assertSame($operations, json_decode(json_encode($operations, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR), true, 512, \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('provideFilters')]
    public function testApply(array $functions, array $expected)
    {
        $this->assertSame($expected, (new Filter($functions))->apply([255, 0, 0], [0, 0, 255]));
    }

    public static function provideFilters(): iterable
    {
        // The values browsers draw for red, from the matrices of the Filter Effects spec
        yield 'grayscale' => [[['grayscale', 1.0]], [54, 54, 54]];
        yield 'grayscale half' => [[['grayscale', 0.5]], [155, 27, 27]];
        yield 'grayscale over 1 is 1' => [[['grayscale', 3.0]], [54, 54, 54]];
        yield 'sepia' => [[['sepia', 1.0]], [100, 89, 69]];
        yield 'saturate 0' => [[['saturate', 0.0]], [54, 54, 54]];
        yield 'saturate over 1, clamped' => [[['saturate', 2.0]], [255, 0, 0]];
        yield 'hue-rotate' => [[['hue-rotate', 180.0]], [0, 109, 109]];
        yield 'hue-rotate a turn' => [[['hue-rotate', 360.0]], [255, 0, 0]];
        yield 'brightness' => [[['brightness', 0.5]], [128, 0, 0]];
        yield 'contrast' => [[['contrast', 0.5]], [191, 64, 64]];
        yield 'invert' => [[['invert', 1.0]], [0, 255, 255]];
        yield 'invert half' => [[['invert', 0.5]], [128, 128, 128]];
        yield 'opacity, over what is behind' => [[['opacity', 0.5]], [128, 0, 128]];
        yield 'in order' => [[['invert', 1.0], ['grayscale', 1.0]], [201, 201, 201]];
    }

    public function testUnknownFunction()
    {
        $this->expectException(InvalidArgumentException::class);
        new Filter([['blur', 2.0]]);
    }

    public function testNegativeAmount()
    {
        $this->expectException(InvalidArgumentException::class);
        new Filter([['sepia', -1.0]]);
    }
}
