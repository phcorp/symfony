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
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Tests\Compatibility\NativeDocumentScenario;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class FailedImageReferenceTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testNativeFailedImageFallbackPreservesItsSurroundingText(Density $density, int $scale)
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/FailedImageTerminalReferences.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            if ($case['options']['density'] !== $density->value || $case['options']['dppx'] !== $scale) {
                continue;
            }
            self::assertSame($case['expected'], TerminalCellSnapshot::normalize(NativeDocumentScenario::render($case['html'], $case['options']), 40, 6, [229, 229, 229], [0, 0, 0]), $case['html']);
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
}
