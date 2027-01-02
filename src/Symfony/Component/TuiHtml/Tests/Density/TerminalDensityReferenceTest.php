<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Density;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

class TerminalDensityReferenceTest extends TestCase
{
    #[DataProvider('controlledCases')]
    public function testMinimalAdapterWithExplicitRgbMatchesTheGeometryReference(array $case)
    {
        $directory = __DIR__.'/../Fixtures/Density';
        $html = file_get_contents($directory.'/matrix-rgb.html');
        $reference = json_decode(file_get_contents($directory.'/references-rgb.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame($reference['sourceSha256'], hash('sha256', $html));
        $frame = DocumentScenario::render($html, $case['options']);
        $this->assertSame($case['cells'], TerminalCellSnapshot::normalize($frame, $case['options']['columns'], 40, [229, 229, 229]));
    }

    public static function controlledCases(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/Density/references-rgb.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($reference['cases'] as $id => $case) {
            yield $id => [$case];
        }
    }
}
