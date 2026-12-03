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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class RetainedNamedGradientPolicyTest extends TestCase
{
    #[DataProvider('colors')]
    public function testCssColorStopsKeepTheirMeaningBeforeTerminalCapabilityAdaptation(Density $density, string $color, int $capability, string $code)
    {
        $view = (new HtmlBuilder())->build('<div style="width:4ch;height:1;background:linear-gradient('.$color.','.$color.')"></div>');
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $widget = $view->getRoot();
        $widget->setMediaContext((new MediaContext(10, 3))->withDensity($density)->withColors($capability))->setDensity($density);
        $lines = $widget->render(new RenderContext(10, 3));
        self::assertSame(["\x1b[0;".$code."m    \x1b[0m      "], $lines);
        $result = $view->getSession()->render();
        $operations = $result->getDisplayList()->getOperations();
        $gradients = array_values(array_filter($operations, static fn (array $operation): bool => 'gradient' === $operation['type']));
        self::assertCount(1, $gradients);
        $gradient = $gradients[0];
        self::assertSame([[1.0, 0.0, 0.0], 1.0], $gradient['gradient']['stops'][0][0]);
        self::assertSame([[1.0, 0.0, 0.0], 1.0], $gradient['gradient']['stops'][1][0]);
        self::assertSame([0.0, 0.0, 32.0, 16.0], [$gradient['x'], $gradient['y'], $gradient['width'], $gradient['height']]);
        $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 10, 3);
        self::assertSame([array_fill(0, 4, [' ', null, [255, 0, 0], ''])], $cells);
        self::assertSame($lines, $widget->render(new RenderContext(10, 3)));
        self::assertSame($result, $view->getSession()->render());
        self::assertSame($source, $document->saveHtml());
    }

    public static function colors(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (['red', 'rgb(255,0,0)', '#ff0000'] as $color) {
                foreach ([16 => '101', 256 => '48;5;196', MediaContext::TRUE_COLORS => '48;2;255;0;0'] as $capability => $code) {
                    yield $density->value.' '.$color.' '.$capability => [$density, $color, $capability, $code];
                }
            }
        }
    }
}
