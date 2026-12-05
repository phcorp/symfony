<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Compatibility\SupportLevel;
use Symfony\Component\TuiHtml\Style\Density;

/**
 * Provides historical document fixtures and checks their feature-coverage metadata.
 *
 * Each fixture starts with comments:
 *
 *     <!-- covers: css.properties.color css.types.color.rgb -->
 *     <!-- variant: dark-40 columns=40 scheme=dark -->
 *     <!-- requires: GdImage IntlChar -->
 *
 * and is rendered in the regular and condensed densities, plus each variant, unless a class it requires is missing
 * (options: columns, rows, scheme, density, contrast, forced-colors,
 * reduced-motion, dppx, pointer, colors, text-sizing, focus=#id, hover=#id, target=#id, visited=href,..., highlight=name:text_with_spaces,..., scroll=#id:rows, scroll-x=#id:columns,
 * click=row:col, keys=enter,down,f6...). OriginalCorpusSmokeTest renders every variant with its requirements.
 * Dedicated native tests check actions and resources; BootstrapTerminalReferenceTest supplies whole-page visual references.
 */
final class ConformanceTest extends TestCase
{
    private const DIR = __DIR__.'/../Fixtures/Compat';

    public static function provideFixtures(): iterable
    {
        foreach (glob(self::DIR.'/*.html') as $file) {
            $fixture = basename($file, '.html');
            $html = file_get_contents($file);
            foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                yield $fixture.' '.$variant => [$fixture, $variant, $options];
            }
        }
    }

    public function testEveryHistoricallySupportedFeatureHasACorpusFixture()
    {
        $covered = [];
        foreach (glob(self::DIR.'/*.html') as $file) {
            if (preg_match('/<!--\s*covers:(.*?)-->/s', file_get_contents($file), $m)) {
                $covered += array_fill_keys(preg_split('/\s+/', trim($m[1])), true);
            }
        }
        $features = json_decode(file_get_contents(__DIR__.'/../../Resources/compatibility.json'), true, 512, \JSON_THROW_ON_ERROR);
        $missing = [];
        foreach ($features as $key => $support) {
            if (SupportLevel::Ignored->value !== $support['level'] && !isset($covered[$key])) {
                $missing[] = $key;
            }
        }
        $this->assertSame([], $missing, 'Every historically supported or partially supported feature needs a corpus fixture.');
        $this->assertSame([], array_diff(array_keys($covered), array_keys($features)), 'Historical corpus fixtures only cover recorded feature keys.');
    }

    private function render(string $html, array $options): string
    {
        return DocumentScenario::snapshot($html, $options);
    }
}
