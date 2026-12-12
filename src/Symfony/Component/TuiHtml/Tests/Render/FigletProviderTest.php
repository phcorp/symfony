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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class FigletProviderTest extends TestCase
{
    public function testMeasurementUsesFontHeightBaselineAndPhysicalSpaceAdvances()
    {
        $metrics = (new TerminalTextMeasurer())->measure('Hi ', new FontStyle('small', 16, 80));
        self::assertSame(104.0, $metrics->width);
        self::assertSame(64.0, $metrics->ascent);
        self::assertSame(16.0, $metrics->descent);
        self::assertSame(80.0, $metrics->normalLineHeight);
        $space = (new TerminalTextMeasurer())->measure(' ', new FontStyle('small', 16, 80));
        self::assertSame(16.0, $space->width);
    }

    public function testOwnedRegistryPreparationChangesProviderIdentityOnlyForUsedFonts()
    {
        $registry = new FontRegistry();
        $metrics = new TerminalTextMeasurer(8, 16, false, $registry);
        $font = new FontStyle('alias, monospace', 16, 16);
        self::assertSame(16.0, $metrics->measure('Hi', $font)->width);
        self::assertSame($metrics, $metrics->prepareFontRegistry($registry));
        $registry->register('alias', \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts/small.flf');
        $changed = $metrics->prepareFontRegistry($registry);
        self::assertNotSame($metrics, $changed);
        self::assertSame(88.0, $changed->measure('Hi', $font)->width);
        self::assertSame($changed, $changed->prepareFontRegistry($registry));
        $registry->register('alias', \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts/mini.flf');
        self::assertNotSame($changed, $changed->prepareFontRegistry($registry));
    }

    public function testEquivalentRegistriesKeepTheOwnedMeasurementProvider()
    {
        $metrics = new TerminalTextMeasurer();
        $font = new FontStyle('small', 16, 80);
        $measured = $metrics->measure('Hi', $font);
        self::assertSame($metrics, $metrics->prepareFontRegistry(new FontRegistry()));
        self::assertEquals($measured, $metrics->measure('Hi', $font));
    }

    public function testTypographyAndBidiKeepLogicalSourceCaretCounts()
    {
        $metrics = new TerminalTextMeasurer();
        $text = "A\u{202e}BC\u{202c}D";
        $measured = $metrics->measure($text, new FontStyle('small', 16, 80));
        $expected = \Symfony\Component\Tui\Ansi\Bidi::isAvailable() ? [0.0, 120.0, 120.0, 64.0, 168.0, 168.0, 224.0] : [0.0, 64.0, 64.0, 112.0, 168.0, 168.0, 224.0];
        self::assertSame($expected, $measured->caretPositions);
        self::assertSame(224.0, $measured->width);
        $combining = $metrics->measure("H\u{0301} i", new FontStyle('small', 16, 80, 400, 'ltr', 'normal', 8, 16));
        self::assertSame([0.0, 16.0, 56.0, 88.0], $combining->caretPositions);
        self::assertSame(88.0, $combining->width);
        $supported = $metrics->measure('H i', new FontStyle('small', 16, 80, 400, 'ltr', 'normal', 8, 16));
        self::assertSame([0.0, 64.0, 104.0, 136.0], $supported->caretPositions);
        self::assertSame(136.0, $supported->width);
    }

    public function testTextSizingKeepsTheRegisteredFontAndPhysicalScale()
    {
        $registry = new FontRegistry();
        $metrics = new TerminalTextMeasurer(8, 16, false, $registry);
        $sized = $metrics->withTextSizing(true);
        self::assertSame($sized, $sized->withTextSizing(true));
        self::assertSame($metrics->getFigletFont('small'), $sized->getFigletFont('small'));
        $measured = $sized->measure('Hi', new FontStyle('small', 32, 160));
        self::assertSame(176.0, $measured->width);
        self::assertSame(160.0, $measured->normalLineHeight);
    }

    public function testMeasuredFontObjectsStayStableUntilRegistryPreparation()
    {
        $registry = new FontRegistry();
        $path = \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts';
        $registry->register('alias', $path.'/small.flf');
        $metrics = new TerminalTextMeasurer(8, 16, false, $registry);
        $font = $metrics->getFigletFont('alias');
        $registry->register('alias', $path.'/mini.flf');
        self::assertSame($font, $metrics->getFigletFont('alias'));
        self::assertNotSame($font, $metrics->prepareFontRegistry($registry)->getFigletFont('alias'));
    }

    public function testUnusedRegistryChangesDoNotInvalidateAnOwnedGenericProvider()
    {
        $registry = new FontRegistry();
        $metrics = clone new TerminalTextMeasurer();
        $metrics->prepareFontRegistry($registry);
        $metrics->measure('Hi', new FontStyle('missing, monospace', 16, 16));
        $directory = \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts';
        $registry->register('unrequested', $directory.'/small.flf');
        self::assertSame($metrics, $metrics->prepareFontRegistry($registry));
        $registry->register('missing', $directory.'/small.flf');
        self::assertNotSame($metrics, $metrics->prepareFontRegistry($registry));
    }

    public function testOverflowedDependencyTrackingStillPinsTheMeasuredFontForPainting()
    {
        $registry = new FontRegistry();
        $directory = \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts';
        $registry->register('alias', $directory.'/small.flf');
        $metrics = new TerminalTextMeasurer(8, 16, false, $registry);
        for ($index = 0; $index < 128; ++$index) {
            $metrics->getFigletFont('missing'.$index.', monospace');
        }
        $before = $metrics->getFigletFont('alias');
        $registry->register('alias', $directory.'/mini.flf');
        self::assertSame($before, $metrics->getFigletFont('alias'));
        self::assertNotSame($before, $metrics->prepareFontRegistry($registry)->getFigletFont('alias'));
    }

    public function testLongFamilyRequestsStayPinnedForTheCurrentFrame()
    {
        $registry = new FontRegistry();
        $directory = \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts';
        $registry->register('alias', $directory.'/small.flf');
        $metrics = new TerminalTextMeasurer(8, 16, false, $registry);
        $family = str_repeat('x', 1025).',alias';
        $font = $metrics->getFigletFont($family);
        self::assertNotNull($font);
        $registry->register('alias', $directory.'/mini.flf');
        self::assertSame($font, $metrics->getFigletFont($family));
        self::assertNotSame($font, $metrics->prepareFontRegistry($registry)->getFigletFont($family));
    }
}
