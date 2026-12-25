<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Layout\LayoutMetricsInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class MediaMathDomainTest extends TestCase
{
    #[DataProvider('mathQueries')]
    public function testDeviceMathKeepsScalarFactorsAndTheMeasurementDomain(string $query, float $width, float $height)
    {
        $this->assertTrue(self::queryMatches($query, new RenderingContext($width, $height, null, null, self::metrics(8))));
    }

    public static function mathQueries(): iterable
    {
        yield 'unitful factor' => ['(width:calc(2 * 30ch))', 480, 160];
        yield 'pixel factor' => ['(width:calc(2 * 30px))', 60, 160];
        yield 'unitless precedence' => ['(width:calc(1 + 2 * 3))', 56, 160];
        yield 'mixed profile domain' => ['(width:calc(2ch + 4))', 48, 160];
        yield 'vertical factor' => ['(height:calc(2 * 3lh))', 160, 96];
        yield 'default round step' => ['(width:round(down,15px))', 8, 160];
        yield 'scalar round step' => ['(width:round(up,7.1,2))', 64, 160];
        yield 'trigonometric factor' => ['(width:calc(sin(90deg) * 2ch))', 16, 160];
        yield 'scalar power' => ['(width:calc(pow(2,3) * 1ch))', 64, 160];
        yield 'homogeneous hypotenuse' => ['(width:hypot(3ch,4ch))', 40, 160];
    }

    public function testTheDefaultCssDomainKeepsItsFractionalLengths()
    {
        $this->assertTrue(self::queryMatches('(width:calc(2 * 30.125px))', new RenderingContext(60.25, 160)));
    }

    public function testNonlinearLiteralMappingDoesNotTurnNumericFactorsIntoLengths()
    {
        $context = new RenderingContext(60, 160, null, null, self::metrics(8, true));
        $this->assertTrue(self::queryMatches('(width:calc(2 * 30px))', $context));
        $this->assertTrue(self::queryMatches('(width:2)', new RenderingContext(32, 160, null, null, self::metrics(8, true))));
    }

    #[DataProvider('invalidScales')]
    public function testNoPositiveUnitlessDomainFallsBackToTheCssDomain(float $scale)
    {
        $this->assertTrue(self::queryMatches('(width:calc(2 * 30px))', new RenderingContext(60, 160, null, null, self::metrics($scale))));
    }

    public static function invalidScales(): iterable
    {
        yield 'zero' => [0.0];
        yield 'negative' => [-1.0];
        yield 'infinite' => [\INF];
        yield 'nan' => [\NAN];
    }

    private static function queryMatches(string $query, RenderingContext $context): bool
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>#probe{--matches:no}@media '.$query.'{#probe{--matches:yes}}</style><p id="probe">X</p>', $context);

        return 'yes' === $result->getComputedStyle($result->getDocument()->getElementById('probe'))['--matches'];
    }

    private static function metrics(float $scale, bool $nonlinear = false): LayoutMetricsInterface
    {
        return new class($scale, $nonlinear) implements LayoutMetricsInterface {
            public function __construct(private float $scale, private bool $nonlinear)
            {
            }

            public function resolveUnit(float $number, string $unit, bool $vertical, float $resolved): float
            {
                return match ($unit) {
                    '' => ($this->nonlinear ? $number * $number : $number) * ($vertical ? 2 * $this->scale : $this->scale),
                    'ch' => $number * 8,
                    'lh' => $number * 16,
                    default => $resolved,
                };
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
                return $lengths;
            }
        };
    }
}
