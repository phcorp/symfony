<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\ColorValue;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeOutlineReferenceTest extends TestCase
{
    #[DataProvider('cases')]
    public function testOutlinePatternsOffsetsAndColorsKeepTheirTerminalCells(array $case)
    {
        $this->assertSame($case['expected'], TerminalCellSnapshot::normalize(NativeDocumentScenario::render($case['html'], $case['options']), 20, 10, [229, 229, 229], [0, 0, 0]), $case['html']);
    }

    #[DataProvider('nativeScenes')]
    public function testStandaloneOutlineColorsAndStylesMatchChrome(array $scene, array $reference)
    {
        [$width, $height, $dpr] = $reference['viewport'];
        $result = new HtmlRenderer()->render($scene['html'], new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr * 96]));
        $style = $result->getComputedStyle($result->getDocument()->querySelector($scene['selector']));
        $this->assertSame(ColorValue::parse($reference['styles']['outline-color']), ColorValue::parse($style['outline-color']));
        $this->assertSame($reference['styles']['outline-style'], $style['outline-style']);
        $this->assertSame($reference['styles']['outline-offset'], $style['outline-offset']);
    }

    public static function nativeScenes(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/OutlineNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        $scenes = array_column($data['scenes'], null, 'name');
        foreach ($data['records'] as $index => $reference) {
            yield $reference['name'].' '.$index => [$scenes[$reference['name']], $reference];
        }
    }

    public static function cases(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/OutlineTerminalReferences.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            yield $case['name'] => [$case];
        }
    }
}
