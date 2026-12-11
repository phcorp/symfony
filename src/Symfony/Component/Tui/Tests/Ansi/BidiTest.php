<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Ansi;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\Bidi;

#[RequiresPhpExtension('intl')]
final class BidiTest extends TestCase
{
    private const CLASSES = ['L', 'R', 'EN', 'ES', 'ET', 'AN', 'CS', 'B', 'S', 'WS', 'ON', 'LRE', 'LRO', 'AL', 'RLE', 'RLO', 'PDF', 'NSM', 'BN', 'FSI', 'LRI', 'RLI', 'PDI'];

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function provideConformance(): iterable
    {
        foreach (file(__DIR__.'/../Fixtures/Bidi/BidiCharacterTest.txt', \FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
            if ('' === $line || '#' === $line[0]) {
                continue;
            }
            [$codePoints, $direction, $level, $levels, $order] = explode(';', $line);
            yield 'line '.($number + 1) => [$codePoints, (int) $direction, $levels, $order];
        }
    }

    /**
     * The cases of BidiCharacterTest.txt: the levels resolved and the visual order.
     */
    #[DataProvider('provideConformance')]
    public function testConformance(string $codePoints, int $direction, string $levels, string $order)
    {
        if (version_compare(implode('.', \array_slice(\IntlChar::getUnicodeVersion(), 0, 2)), '17.0', '<')) {
            $this->markTestSkipped('The cases are of Unicode 17.');
        }
        $characters = \array_map(static fn (string $hex) => mb_chr((int) hexdec($hex)), explode(' ', $codePoints));
        $types = \array_map(static fn (string $character) => self::CLASSES[\IntlChar::charDirection($character)], $characters);
        $paragraph = 2 === $direction ? Bidi::direction(implode('', $characters)) ?? 0 : $direction;

        $resolved = Bidi::resolveLevels($types, $paragraph, $characters);

        $this->assertSame($levels, implode(' ', \array_map(static fn (?int $level) => $level ?? 'x', $resolved)));
        $this->assertSame($order, implode(' ', Bidi::visualOrder($resolved)));
    }

    public function testFirstStrongIsolateStillOpensTheDeepestLevelLeft()
    {
        // At level 124, an FSI that turns out right-to-left opens level 125, the deepest; one left-to-right overflows
        $levels = Bidi::resolveLevels([...array_fill(0, 62, 'LRI'), 'FSI', 'R', 'L'], 0);

        $this->assertSame([124, 125, 126], \array_slice($levels, 62, 3));
    }

    public function testLevelsAndVisualOrderPlaceEachGraphemeOfALine()
    {
        $this->assertSame([], Bidi::levels('', 0));
        $this->assertSame([0, 0, 0], Bidi::levels('abc', 0));
        $this->assertSame([2, 2, 1, 1, 1], Bidi::levels('ab אב', 1), 'Left-to-right letters in a right-to-left paragraph.');
        $this->assertSame([0, 1, 1, 0, 0], Bidi::levels("a\u{05D0}\u{05B8}\u{05D1} b", 0), 'One level for a grapheme, its marks included.');
        $this->assertSame([0, 0, null, 1, 1, null], Bidi::levels("a \u{202B}אב\u{202C}", 0), 'The embedding controls are not drawn.');
        $this->assertSame([0, null, 1, 1, null], Bidi::levels("a\u{202E}bc\u{202C}", 0), 'An override without right-to-left letters.');

        $this->assertSame([4, 3, 2, 0, 1], Bidi::visualOrder(Bidi::levels('ab אב', 1)));
        $this->assertSame([0, 1, 4, 3], Bidi::visualOrder(Bidi::levels("a \u{202B}אב\u{202C}", 0)), 'The controls left out.');
    }

    public function testNeedsReorderingIsAQuickCheckForLinesDrawnAsStored()
    {
        $this->assertFalse(Bidi::needsReordering('abc 123', 0));
        $this->assertFalse(Bidi::needsReordering('café 中文', 0));
        $this->assertTrue(Bidi::needsReordering('abc', 1), 'In a right-to-left paragraph.');
        $this->assertTrue(Bidi::needsReordering('abc אב', 0));
        $this->assertTrue(Bidi::needsReordering("a\u{202E}bc", 0), 'With an override.');
    }

    public function testReorderLineKeepsStylesAndLinks()
    {
        $this->assertSame('abc', Bidi::reorderLine('abc', 0));
        $this->assertSame('גבא abc', Bidi::reorderLine('abc אבג', 1), 'In a right-to-left paragraph, the runs from the right.');
        $this->assertSame("abc ג\e[1mבא\e[0m", Bidi::reorderLine("abc \e[1mאב\e[22mג", 0), 'Each character in its style.');
        $this->assertSame("\e]8;id=1;https://example.com\x07בא\e]8;;\x07 x", Bidi::reorderLine("\e]8;id=1;https://example.com\x07אב\e]8;;\x07 x", 0), 'And its link.');
        $this->assertSame('(גב)א', Bidi::reorderLine('א(בג)', 0), 'Brackets mirrored in a right-to-left run.');
        $this->assertSame('a cba d', Bidi::reorderLine("a \u{202E}abc\u{202C} d", 0), 'Overridden, the controls not drawn.');
        $this->assertSame("x \e]5113;open=0\x07בא\e]5113;close=0\x07 y", Bidi::reorderLine("x \e]5113;open=0\x07אב\e]5113;close=0\x07 y", 0), 'A marked span around where its characters went.');
    }

    public function testReorderLineKeepsPairedMarkersAroundTheirSpan()
    {
        $this->assertSame("x א\e]777;open=a\x07גב\e]777;close=a\e\\ y", Bidi::reorderLine("x \e]777;open=a\x07בג\e]777;close=a\e\\א y", 0), 'Any number, either terminator.');
        $this->assertSame("\e]9;open=1\x07גבא\e]9;close=1\x07", Bidi::reorderLine("\e]9;open=1\x07אבג\e]9;close=1\x07", 0), 'Closed after the last character.');
        $this->assertSame("\e]9;open=1\x07ב\e]9;close=1\x07\e]9;open=1\x07א\e]9;close=1\x07", Bidi::reorderLine("\e]9;open=1\x07א\e]9;close=1\x07\e]9;open=1\x07ב\e]9;close=1\x07", 0), 'One pair after the other.');
        $this->assertSame("\e]9;open=1\x07\e]10;open=1\x07ג\e]10;close=1\x07בא\e]9;close=1\x07", Bidi::reorderLine("\e]9;open=1\x07אב\e]10;open=1\x07ג\e]10;close=1\x07\e]9;close=1\x07", 0), 'Nested pairs of other numbers.');
        $this->assertSame("ב\e]9;open=x\x07א", Bidi::reorderLine("\e]9;open=x\x07אב", 0), 'Without its pair, before the character it came before.');
        $this->assertSame("ב\e]9;open=x\x07\e]9;close=x\x07א", Bidi::reorderLine("\e]9;open=x\x07\e]9;close=x\x07אב", 0), 'Around no character, where they were.');
        $this->assertSame("בא\e]9;open=x\x07\e]9;close=x\x07", Bidi::reorderLine("אב\e]9;open=x\x07\u{2066}\e]9;close=x\x07", 0), 'After the last character, where they were.');
    }

    public function testReorderLinePairsSpanMarkersByTheirId()
    {
        $this->assertSame("\e]9;open=a\x07ג\e]9;open=b\x07ב\e]9;close=b\x07א\e]9;close=a\x07", Bidi::reorderLine("\e]9;open=a\x07א\e]9;open=b\x07ב\e]9;close=b\x07ג\e]9;close=a\x07", 0), 'Nested spans of the same number.');
        $this->assertSame("\e]9;open=x\x07ג\e]9;open=x\x07ב\e]9;close=x\x07א\e]9;close=x\x07", Bidi::reorderLine("\e]9;open=x\x07א\e]9;open=x\x07ב\e]9;close=x\x07ג\e]9;close=x\x07", 0), 'Nested spans of the same id: the last one opened closed first.');
        $this->assertSame("\e]9;open=b\x07ג\e]9;close=b\x07\e]9;open=a\x07בא\e]9;close=a\x07", Bidi::reorderLine("\e]9;open=a\x07אב\e]9;open=b\x07\e]9;close=a\x07ג\e]9;close=b\x07", 0), 'Overlapping spans, each closed by its id.');
    }

    public function testReorderLineLeavesOtherOscSequencesBeforeTheirCharacter()
    {
        $this->assertSame("ב\e]133;A\x07א\e]133;B\x07", Bidi::reorderLine("\e]133;A\x07אב\e]133;B\x07", 0), 'Shell marks.');
        $this->assertSame("\e]0;two\x07ב\e]0;one\x07א", Bidi::reorderLine("\e]0;one\x07א\e]0;two\x07ב", 0), 'Titles.');
        $this->assertSame("ב\e]9;open\x07א\e]9;close\x07", Bidi::reorderLine("\e]9;open\x07אב\e]9;close\x07", 0), 'Without an id.');
    }

    public function testReorderLineDropsAnEscapeThatStartsNoSequence()
    {
        // An escape no sequence follows, like the end of one cut off: reading stopped at it before, and moved, it would
        // open a sequence with another byte
        $this->assertSame("\u{05DD}\u{05D5}\u{05DC}\u{05E9} a", Bidi::reorderLine("\u{05E9}\u{05DC}\u{05D5}\u{05DD} a\x1b", 0));
        $this->assertSame("\u{05DD}\u{05D5}\u{05DC}\u{05E9}", Bidi::reorderLine("\u{05E9}\u{05DC}\x1b\u{05D5}\u{05DD}", 0));
        $this->assertStringNotContainsString("\x1b", Bidi::reorderLine("\u{05E9}\u{05DC} \x1b]8;;http://x", 0), 'An unterminated sequence.');
    }

    public function testTerminalsThatReorderTextThemselvesGetItAsStored()
    {
        $before = ['TERM_PROGRAM' => getenv('TERM_PROGRAM'), 'KONSOLE_VERSION' => getenv('KONSOLE_VERSION'), 'TERM' => getenv('TERM')];
        try {
            putenv('KONSOLE_VERSION');
            putenv('TERM=xterm-256color');
            putenv('TERM_PROGRAM=Apple_Terminal');
            $this->assertTrue(Bidi::terminalReorders());
            $this->assertFalse(Bidi::isEnabled(), 'Terminal.app reorders the lines itself.');
            Bidi::setEnabled(true);
            $this->assertTrue(Bidi::isEnabled(), 'Unless the application says otherwise.');
            Bidi::setEnabled(null);
            putenv('TERM_PROGRAM=');
            $this->assertTrue(Bidi::isEnabled());
            Bidi::setEnabled(false);
            $this->assertFalse(Bidi::isEnabled());
            $this->assertFalse(Bidi::terminalReorders(), 'Whatever the application says.');
        } finally {
            Bidi::setEnabled(null);
            foreach ($before as $name => $value) {
                putenv(false === $value ? $name : $name.'='.$value);
            }
        }
    }

    public function testArabicLettersAreShapedInTheirWords()
    {
        // مرحبا: initial meem, final reh, initial hah, medial beh, final alef, drawn from the right
        $this->assertSame("\u{FE8E}\u{FE92}\u{FEA3}\u{FEAE}\u{FEE3}", Bidi::reorderLine('مرحبا', 1));
        $this->assertSame("\u{FEE1} \u{FE8F}", Bidi::reorderLine('ب م', 1), 'Letters alone are isolated.');
        $this->assertSame("\u{FEAA}\u{FE91}", Bidi::reorderLine('بد', 1), 'A letter that joins the previous one only.');
    }

    public function testArabicNonJoinerBreaksOnlyTheAdjacentJoin()
    {
        $this->assertSame("\u{FE90}\u{FE91}\u{FE90}\u{200C}\u{FE91}", Bidi::reorderLine("بب\u{200C}بب", 1));
    }

    public function testParagraphDirectionIgnoresUnmatchedPopDirectionalIsolates()
    {
        $this->assertSame(1, Bidi::direction("\u{2069}אב abc"));
        $this->assertSame(0, Bidi::direction("\u{2067}אב\u{2069}\u{2069}abc"));
    }
}
