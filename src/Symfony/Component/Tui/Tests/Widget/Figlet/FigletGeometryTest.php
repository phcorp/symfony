<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Widget\Figlet;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Exception\InvalidArgumentException;
use Symfony\Component\Tui\Exception\LengthException;
use Symfony\Component\Tui\Widget\Figlet\FigletFont;
use Symfony\Component\Tui\Widget\Figlet\FigletRenderer;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;

final class FigletGeometryTest extends TestCase
{
    public function testNativeFontRetainsItsDeclaredBaseline()
    {
        $font = (new FontRegistry())->get('small');
        self::assertSame(5, $font->getHeight());
        self::assertSame(4, $font->getBaseline());
    }

    public function testNativeRendererKeepsUntrimmedSpaceAdvancesWhenRequested()
    {
        $renderer = new FigletRenderer((new FontRegistry())->get('small'));
        self::assertSame([], $renderer->render(' '));
        self::assertSame(array_fill(0, 5, '  '), $renderer->render(' ', null, 0, 0, false));
        self::assertSame(['  _  _   _', ' | || | (_)', ' | __ | | |', ' |_||_| |_|'], $renderer->render('Hi'));
    }

    public function testPhysicalTrackingUsesSourceGraphemeBoundaries()
    {
        $font = (new FontRegistry())->get('small');
        $renderer = new FigletRenderer($font);
        $plain = $renderer->render('AB', null, 0, 0, false);
        $tracked = $renderer->render('AB', null, 2, 0, false);
        foreach ($plain as $i => $row) {
            self::assertSame(\strlen($row) + 2, \strlen($tracked[$i]));
        }
        self::assertSame($renderer->render('AB', null, 2, 0, false), $renderer->render("A\u{0301}B", null, 2, 0, false));
    }

    public function testBaselineIsReadIndependentlyOfHeightAndGlyphData()
    {
        $path = \dirname((new \ReflectionClass(FontRegistry::class))->getFileName()).'/fonts/small.flf';
        $source = file_get_contents($path);
        $changed = preg_replace('/\A(flf2a\$\s+5)\s+4\s/', '$1 2 ', $source, 1);
        $font = FigletFont::parse($changed);
        self::assertSame(5, $font->getHeight());
        self::assertSame(2, $font->getBaseline());
        self::assertSame((new FigletRenderer(FigletFont::parse($source)))->render('Hi'), (new FigletRenderer($font))->render('Hi'));
    }

    public function testBaselineCannotExceedFontHeight()
    {
        $this->expectException(InvalidArgumentException::class);
        FigletFont::parse("flf2a$ 5 6 13 15 0\n");
    }

    public function testPhysicalSpacingHasABoundedAdditionalCellBudget()
    {
        $renderer = new FigletRenderer((new FontRegistry())->get('small'));
        $this->expectException(LengthException::class);
        $renderer->render(str_repeat('A', 202), null, 1000);
    }

    public function testPhysicalSpacingDoesNotAcceptUnboundedGapValues()
    {
        $renderer = new FigletRenderer((new FontRegistry())->get('small'));
        $this->expectException(InvalidArgumentException::class);
        $renderer->render('A', null, 1001);
    }

    public function testCaretAdvancesFollowSourceGraphemesAndPhysicalGaps()
    {
        $renderer = new FigletRenderer((new FontRegistry())->get('small'));
        $positions = [];
        $rows = $renderer->render("H\u{0301} i", null, 1, 2, false, $positions);
        self::assertSame([0, 8, 13, 17], $positions);
        self::assertSame(17, max(\array_map(\strlen(...), $rows)));
        $positions = [];
        $renderer->render('🙂H', null, 0, 0, false, $positions);
        self::assertSame([0, 0, 7], $positions);
    }
}
