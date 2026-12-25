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
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;

final class NormalLineHeightDeviceTest extends TestCase
{
    #[DataProvider('provideCells')]
    public function testOptInPreferredMetricCanonicalizesOnceAndUsesDocumentHeight(float $cellHeight, float $factor, bool $sizing)
    {
        $native = new TerminalTextMeasurer($cellHeight / 2, $cellHeight, $sizing);
        $provider = $this->preferred($native, $factor);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="target" style="font-size:16px;line-height:normal;margin:0">A</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 400, $provider, null, new TerminalLayoutMetrics($native), new FontStyle('monospace', 16, $cellHeight)));
        $this->assertSame(round($factor) * $cellHeight, $result->getBounds($document->getElementById('target'))[0]->height);
        $this->assertSame(($factor * 16).'px', $result->getComputedStyle($document->getElementById('target'))['line-height']);
    }

    public static function provideCells(): iterable
    {
        foreach ([8.0, 24.0, 32.0, 64.0] as $cell) {
            yield 'one cell '.$cell => [$cell, 1.0, false];
            yield 'preferred line gap '.$cell => [$cell, 1.5, false];
        }
        yield 'sizing true cell32' => [32.0, 1.0, true];
    }

    public function testSameCanonicalValueDoesNotTurnLiteralOrUnitlessIntoNormal()
    {
        $native = new TerminalTextMeasurer(12, 24);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>*{margin:0;padding:0}</style><p id="normal" style="font-size:16px;line-height:normal">N</p><p id="literal" style="font-size:16px;line-height:24px">L</p><p id="unit" style="font-size:16px;line-height:1.5">U</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 400, $this->preferred($native, 1.5), null, new TerminalLayoutMetrics($native), new FontStyle('monospace', 16, 24)));
        foreach (['normal' => 48.0, 'literal' => 24.0, 'unit' => 24.0] as $id => $height) {
            $this->assertSame('24px', $result->getComputedStyle($document->getElementById($id))['line-height']);
            $this->assertSame($height, $result->getBounds($document->getElementById($id))[0]->height, $id);
        }
    }

    #[DataProvider('provideNativeModes')]
    public function testOrdinaryNativeProviderCanonicalizesItsPreferredCellHeight(bool $sizing)
    {
        $native = new TerminalTextMeasurer(16, 32, $sizing);
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="target" style="font-size:16px;line-height:normal;margin:0">A</p>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 400, $native, null, new TerminalLayoutMetrics($native), new FontStyle('monospace', 16, 32)));
        $this->assertSame('16px', $result->getComputedStyle($document->getElementById('target'))['line-height']);
        $this->assertSame(32.0, $result->getBounds($document->getElementById('target'))[0]->height);
        $m = $native->measure('A', new FontStyle('monospace', 16, 32));
        $this->assertSame(32.0, $m->normalLineHeight);
        $this->assertSame(32.0, $m->ascent + $m->descent);
    }

    public static function provideNativeModes(): iterable
    {
        yield [false];
        yield [true];
    }

    private function preferred(TerminalTextMeasurer $native, float $factor): TextMeasurerInterface
    {
        return new class($native, $factor) implements TextMeasurerInterface {
            public function __construct(private TerminalTextMeasurer $native, private float $factor)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $m = $this->native->measure($text, $font);

                return new TextMetrics($m->width, $m->ascent, $m->descent, $m->caretPositions, $m->atomicClusterBoundaries, ($m->ascent + $m->descent) * $this->factor);
            }
        };
    }
}
