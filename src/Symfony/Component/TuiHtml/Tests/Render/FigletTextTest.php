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
use Symfony\Component\Tui\Widget\Figlet\FigletFont;
use Symfony\Component\Tui\Widget\Figlet\FigletRenderer;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Internal\FigletText;

final class FigletTextTest extends TestCase
{
    #[DataProvider('supportedRuns')]
    public function testSupportedRunsKeepNativeRowsAndCaretAdvances(string $name, string $text, int $letters, int $words, bool $trim)
    {
        $font = new FontRegistry()->get($name);
        $expectedCarets = $actualCarets = [];
        $expected = new FigletRenderer($font)->render($text, null, $letters, $words, $trim, $expectedCarets);
        $this->assertSame($expected, FigletText::render($font, $text, $letters, $words, $trim, $actualCarets));
        $this->assertSame($expectedCarets, $actualCarets);
    }

    public function testSupportedTaggedUnicodeKeepsItsNativeFont()
    {
        $font = FigletFont::parse("flf2a$ 2 1 2 0 0\n".str_repeat("x@\ny@@\n", 95 + 7)."937 Omega\nQ@\nW@@\n");
        $this->assertTrue($font->hasCharacter(937));
        $expectedCarets = $carets = [];
        $expected = new FigletRenderer($font)->render('RΩ', null, 1, 0, true, $expectedCarets);
        $this->assertSame($expected, FigletText::render($font, 'RΩ', 1, 0, true, $carets));
        $this->assertSame($expectedCarets, $carets);
    }

    public function testPartialAsciiFontFallsBackInsteadOfDroppingItsMissingLetter()
    {
        $font = FigletFont::parse("flf2a$ 2 1 2 0 0\na@\nb@@\n");
        $this->assertFalse($font->hasCharacter(82));
        $carets = [];
        $this->assertSame(['R'], FigletText::render($font, 'R', 0, 0, true, $carets));
        $this->assertSame([0, 1], $carets);
    }

    public function testFontCoverageDoesNotRetainReleasedFontObjects()
    {
        $font = clone new FontRegistry()->get('small');
        $reference = \WeakReference::create($font);
        FigletText::render($font, 'R');
        unset($font);
        gc_collect_cycles();
        $this->assertNull($reference->get());
    }

    public function testSpacingBudgetIncludesFallbackBoundaries()
    {
        $this->expectException(\LengthException::class);
        FigletText::render(new FontRegistry()->get('small'), '“'.str_repeat('a', 1000), 1000);
    }

    public function testSpacingAcrossFallbackKeepsTheSourceBoundary()
    {
        $positions = [];
        $rows = FigletText::render(new FontRegistry()->get('small'), '“R', 2, 0, true, $positions);
        $this->assertSame('“    ___', $rows[0]);
        $this->assertSame([0, 3, 9], $positions);
    }

    public static function supportedRuns(): iterable
    {
        $registry = new FontRegistry();
        foreach (['mini', 'small', 'standard', 'big', 'slant'] as $name) {
            foreach (['', 'R', 'Ab1!?', 'A B', 'ÄR'] as $text) {
                if (str_contains($text, 'Ä') && !$registry->get($name)->hasCharacter(0xC4)) {
                    continue;
                }
                foreach ([[0, 0], [1, 2]] as [$letters, $words]) {
                    foreach ([true, false] as $trim) {
                        yield $name.' '.bin2hex($text).' '.$letters.' '.$words.' '.(int) $trim => [$name, $text, $letters, $words, $trim];
                    }
                }
            }
        }
    }

    public function testAuthoredSpacingBeyondTheLimitsStillRenders()
    {
        foreach ([
            'over the cell budget' => '<p style="font-family:small;letter-spacing:100ch">'.str_repeat('ab', 2000).'</p>',
            'over the widest spacing' => '<p style="font-family:small;letter-spacing:1000ch">ab</p>',
        ] as $case => $html) {
            $lines = new HtmlBuilder()->build($html)->getRoot()->render(new RenderContext(40, 4));
            $this->assertNotEmpty($lines, $case);
        }
    }
}
