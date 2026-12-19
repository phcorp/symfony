<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Style;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\CursorShape;

class CursorShapeTest extends TestCase
{
    public function testSteady()
    {
        $this->assertSame(CursorShape::SteadyBlock, CursorShape::Block->steady());
        $this->assertSame(CursorShape::SteadyUnderline, CursorShape::Underline->steady());
        $this->assertSame(CursorShape::SteadyBar, CursorShape::Bar->steady());
        $this->assertSame(CursorShape::SteadyBar, CursorShape::SteadyBar->steady());
    }

    public function testTheCursorMarkerCarriesItsColor()
    {
        $this->assertSame(AnsiUtils::CURSOR_MARKER_PREFIX."1\x07", AnsiUtils::cursorMarker());
        $this->assertSame(AnsiUtils::CURSOR_MARKER_PREFIX."6;#ff8800\x07", AnsiUtils::cursorMarker(CursorShape::SteadyBar, Color::hex('#FF8800')));
    }
}
