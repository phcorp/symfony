<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Internal;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Internal\TextMarkers;

class TextMarkersTest extends TestCase
{
    public function testUnscaledPayloadPreservesTheOriginalOnRegexFailure()
    {
        $payload = "\x1b]66;s=2;hello\x07";
        $limit = ini_set('pcre.backtrack_limit', '0');
        try {
            $this->assertSame($payload, TextMarkers::unscaledPayload($payload));
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
        }
    }

    public function testUnscaledPayloadKeepsTextAndStyleWithoutTheSizingEnvelope()
    {
        $this->assertSame("\x1b[31mhello\x1b[0m", TextMarkers::unscaledPayload("\x1b[31m\x1b]66;s=2;hello\x07\x1b[0m"));
    }

    public function testSplitAroundCutsTheColumnsBeforeAndAfterARangeInOnePass()
    {
        $this->assertSame(['ab', 'ef'], TextMarkers::splitAround('abcdef', 2, 2));
        $this->assertSame(['ab  ', ''], TextMarkers::splitAround('ab', 4, 1), 'Padded to the start of the range.');
        // The codes before the part after it come with it, like sliceToWidth()
        $this->assertSame(["\e[1ma", "\e[1m\e[22md"], TextMarkers::splitAround("\e[1mab\e[22mcd", 1, 2));
        // A wide character across an edge: its columns on each side as spaces
        $this->assertSame(['a ', ' b'], TextMarkers::splitAround('a日本b', 2, 2));
        $this->assertSame(['a日', 'b'], TextMarkers::splitAround('a日本b', 3, 2));
        // Only the codes that still count: those after the last reset, before the part after
        $this->assertSame("\e[0;4m\e[39mb", TextMarkers::splitAround("a\e[1m\e[31mx\e[0;4m\e[39mb", 1, 1)[1]);
    }

    public function testDrawingOverARowAgainAndAgainDoesNotPileUpCodes()
    {
        $line = str_repeat("\e[1mab\e[22m\e[31mcd\e[39m", 10);
        for ($i = 0; $i < 50; ++$i) {
            [$left, $right] = TextMarkers::splitAround($line, $i % 30, 4);
            $line = $left."\e[0m\e[7mover\e[0m".$right;
        }
        $this->assertSame(40, AnsiUtils::visibleWidth($line));
        $this->assertLessThan(1000, \strlen($line));
    }
}
