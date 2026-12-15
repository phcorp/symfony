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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class FixedInlineControlReferenceTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testExplicitFlexAndPreservedWhitespaceUseCssSpacing(Density $density, int $scale)
    {
        $this->assertReferenceCells(0, $density, $scale);
        $this->assertReferenceCells(1, $density, $scale);
    }

    #[DataProvider('profiles')]
    public function testTallControlsUseTheirCssBoxAndInlineBaseline(Density $density, int $scale)
    {
        $this->assertReferenceCells(2, $density, $scale);
    }

    #[DataProvider('nativeProfiles')]
    public function testStandaloneControlGeometryMatchesChrome(array $scene, int $width, int $height, int $dpr)
    {
        $result = new HtmlRenderer()->render($scene['html'], new RenderingContext($width, $height, null, null, null, null, ['resolution' => $dpr * 96]));
        $paragraph = $result->getBounds($result->getDocument()->getElementById('ref'))[0];
        $control = $result->getBounds($result->getDocument()->getElementById('item'))[0];
        $nativeParagraph = $scene['rects'][0];
        $nativeControl = $scene['rects'][1];
        $advance = $paragraph->width / 40;
        $nativeAdvance = $nativeParagraph[2] / 40;
        self::assertEqualsWithDelta(($nativeControl[0] - $nativeParagraph[0]) / $nativeAdvance, ($control->x - $paragraph->x) / $advance, 0.002);
        self::assertEqualsWithDelta($nativeControl[2] / $nativeAdvance, $control->width / $advance, 0.002);
        self::assertEqualsWithDelta($nativeControl[3], $control->height, 1e-12);
    }

    public static function nativeProfiles(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/InlineControlNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $scene) {
            foreach ($data['viewports'] as [$width, $height]) {
                foreach ($data['devicePixelRatios'] as $dpr) {
                    yield $scene['name'].' '.$width.' '.$dpr => [$scene, $width, $height, $dpr];
                }
            }
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function assertReferenceCells(int $scene, Density $density, int $scale): void
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/InlineControlTerminalReferences.json'), true, 512, \JSON_THROW_ON_ERROR);
        $cases = array_column($data['cases'], null, 'name');
        $case = $cases[$scene.' '.$density->value.' '.$scale];
        self::assertSame($case['expected'], TerminalCellSnapshot::normalize(NativeDocumentScenario::render($case['html'], $case['options']), 40, 10, [229, 229, 229], [0, 0, 0]), $case['html']);
    }
}
