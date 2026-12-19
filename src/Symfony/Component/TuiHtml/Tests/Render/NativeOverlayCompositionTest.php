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
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiCodeTracker;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\TuiHtml\Content\CellDisplayList;
use Symfony\Component\TuiHtml\Internal\TextMarkers;
use Symfony\Component\TuiHtml\Render\CellBuffer;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Compatibility\TerminalCellSnapshot;

final class NativeOverlayCompositionTest extends TestCase
{
    private const OTHERS = ["\x1b]5113;r1\x07", "\x1b[2 q"];
    private const STYLES = ["\x1b[0m", "\x1b[44m", "\x1b[49m", "\x1b[48:2::255:0:0m", "\x1b[7m", "\x1b[27m", "\x1b[4m", "\x1b[21m", "\x1b[4:3m", "\x1b[4:0m", "\x1b[24m", "\x1b[9m", "\x1b[29m", "\x1b[53m", "\x1b[55m", "\x1b[1m", "\x1b[2m", "\x1b[3m", "\x1b[22m", "\x1b[23m", "\x1b[5m", "\x1b[8m", "\x1b[28m", "\x1b[31m", "\x1b[38;5;44m", "\x1b[38:2::1:2:3m", "\x1b[38:2:1:2m"];
    private const MARKED = '\x1b_pi:[cs];\d+\x07|\x1b_Ga=[Ttpd],[iN]=\d+(?:,c=\d+,r=\d+)?(?:;AAAA)?\x1b\\\\|\x1b\]1337;File=inline=1;name=\d+(?:;width=\d+;height=\d+)?:AAAA\x07';

    private static \Random\Randomizer $random;
    private const LINKS = ["\x1b]8;;https://example.com\x07", "\x1b]8;;\x07"];

    #[DataProvider('profiles')]
    public function testPortableLayersKeepTheOriginalSeededCellCompositionOracle(Density $density, int $scale)
    {
        $cases = (int) (getenv('TUI_FLOAT_FUZZ') ?: 2000);
        self::$random = new \Random\Randomizer(new \Random\Engine\Mt19937(68146));
        for ($case = 0; $case < $cases; ++$case) {
            $columns = self::$random->getInt(12, 30);
            $row = self::randomLine($columns, true);
            $width = self::$random->getInt(1, 8);
            $float = self::randomLine($width, false);
            $x = self::$random->getInt(-3, $columns + 1);
            $opaque = 0 === self::$random->getInt(0, 4);
            [$row] = self::sequences($row);
            [$float] = self::sequences($float);
            $expected = new CellBuffer($columns, 1);
            $expected->writeAnsiLines([self::withoutLinks($row)]);
            $visible = max(0, min($width, $columns - max(0, $x)) - max(0, -$x));
            if ($visible > 0) {
                $expected->writeAnsiLines([AnsiUtils::sliceToWidth(self::withoutLinks($float), max(0, -$x), $visible)], 0, max(0, $x), !$opaque);
            }
            $actual = self::compose($row, $float, $x, $width, $columns, $opaque, $density, $scale);
            self::assertSame($columns, AnsiUtils::visibleWidth($actual));
            // The oracle composes the cells without their underline styles, as the portable layers do
            self::assertSame(self::cells((string) preg_replace('/;4:[0-9:]+(?=[;m])/', '', $expected->toLines()[0]), $columns), self::cells($actual, $columns), \sprintf('case %d: %s', $case, json_encode([$row, $float, $x, $columns, $opaque])));
        }
    }

    #[DataProvider('profiles')]
    public function testConcealedInverseRetainsItsVisibleBackground(Density $density, int $scale)
    {
        foreach (['7;8' => [229, 229, 229], '31;44;7;8' => [205, 0, 0], '38;2;12;34;56;7;8' => [12, 34, 56]] as $parameters => $background) {
            $line = self::compose('abcdefghij', "\x1b[".$parameters.'mX'."\x1b[0m", 2, 1, 10, false, $density, $scale);
            self::assertSame('ab defghij', AnsiUtils::stripAnsiCodes($line));
            self::assertSame([' ', null, $background, ''], self::cells($line, 10)[0][2]);
        }
    }

    #[DataProvider('profiles')]
    public function testClippedWideInverseCellsKeepTheirVisibleBackground(Density $density, int $scale)
    {
        foreach ([[-1, 0, ' bcdefghij'], [9, 9, 'abcdefghi ']] as [$x, $column, $expected]) {
            $line = self::compose('abcdefghij', "\x1b[7m日\x1b[0m", $x, 2, 10, false, $density, $scale);
            self::assertSame($expected, AnsiUtils::stripAnsiCodes($line));
            self::assertSame([' ', null, [229, 229, 229], ''], self::cells($line, 10)[0][$column]);
        }
    }

    #[DataProvider('profiles')]
    public function testConcealedRunsContainOnlyPortableWhitespaceDrawingData(Density $density, int $scale)
    {
        $metrics = new TerminalTextMeasurer(8 * $scale, 16 * $scale);
        $list = new CellDisplayList($metrics)->convert(["\x1b[7;8msensitive-value\x1b[0m"], 20, 1, Color::hex('#e5e5e5'), Color::hex('#000000'));
        $operations = new ContentLayout($metrics->cellHeight, $list)->displayList->getOperations();
        self::assertNotEmpty($operations);
        foreach ($operations as $operation) {
            self::assertSame('text', $operation['type']);
            self::assertSame(' ', $operation['text']);
            self::assertTrue($operation['concealed']);
        }
        array_walk_recursive($operations, static function ($value): void {
            if (\is_string($value)) {
                self::assertStringNotContainsString("\x1b", $value);
                self::assertStringNotContainsString('sensitive-value', $value);
            }
        });
        $serialized = json_encode($operations, \JSON_PRESERVE_ZERO_FRACTION | \JSON_THROW_ON_ERROR);
        self::assertSame($operations, json_decode($serialized, true, 512, \JSON_THROW_ON_ERROR));
    }

    #[DataProvider('profiles')]
    public function testScaledConcealedRunsKeepTheirInverseBackgroundPayload(Density $density, int $scale)
    {
        $metrics = new TerminalTextMeasurer(8 * $scale, 16 * $scale, true);
        $marker = TextMarkers::scaled("\x1b[7;8mX\x1b[0m", 2);
        $list = new CellDisplayList($metrics)->convert([$marker.'  ', '  '], 2, 2, Color::hex('#e5e5e5'), Color::hex('#000000'));
        $media = new MediaContext(2, 2)->withDensity($density)->withTextSizing()->withCellSize(new CellSize(8 * $scale, 16 * $scale));
        $lines = new DisplayListRenderer($metrics, $media)->render($list, 2, 2);
        $payloads = [];
        foreach ($lines as $line) {
            array_push($payloads, ...iterator_to_array(TextMarkers::scaledPayloads($line)));
        }
        self::assertCount(1, $payloads);
        self::assertSame(2, $payloads[0][2]);
        self::assertStringContainsString("\x1b[7m", $payloads[0][1]);
        self::assertStringContainsString("\x1b[8m", $payloads[0][1]);
        self::assertStringNotContainsString('X', TextMarkers::unscaledPayload($payloads[0][1]));
    }

    #[DataProvider('originalCases')]
    public function testOriginalFixedCasesHaveAnExplicitPortableDisposition(array $case, Density $density, int $scale)
    {
        if (null !== $case['unportableLine']) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessageMatches('/^Native visual protocols require a portable content representation\.$/');
            new CellDisplayList(new TerminalTextMeasurer(8 * $scale, 16 * $scale))->convert([$case['unportableLine']], $case['columns'], 1, Color::hex('#e5e5e5'), Color::hex('#000000'));

            return;
        }
        $line = self::compose($case['row'], $case['float'], $case['x'], $case['width'], $case['columns'], $case['opaque'], $density, $scale);
        self::assertSame($case['columns'], AnsiUtils::visibleWidth($line));
        if ('contains-wide-grapheme' === $case['originalOracle']) {
            self::assertStringContainsString('中', AnsiUtils::stripAnsiCodes($line));
            self::assertSame("a\u{0301}中cde", AnsiUtils::stripAnsiCodes($line));

            return;
        }
        self::assertSame(self::cells($case['expected'], $case['columns']), self::cells($line, $case['columns']));
    }

    #[DataProvider('profiles')]
    public function testNativeCaretIsTranslatedAndClippedAsDrawingData(Density $density, int $scale)
    {
        $visible = self::compose('abcdefghij', 'X'.AnsiUtils::cursorMarker().'Y', 2, 2, 10, false, $density, $scale);
        $at = strpos($visible, AnsiUtils::CURSOR_MARKER_PREFIX);
        self::assertNotFalse($at);
        self::assertSame(3, AnsiUtils::visibleWidth(substr($visible, 0, $at)));
        $clipped = self::compose('abcdefghij', 'X'.AnsiUtils::cursorMarker().'Y', 9, 2, 10, false, $density, $scale);
        self::assertStringNotContainsString(AnsiUtils::CURSOR_MARKER_PREFIX, $clipped);
    }

    #[DataProvider('nonDrawingCommands')]
    public function testNonDrawingCommandsRemainOwnedByTheApplication(string $command)
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^Native visual protocols require a portable content representation\.$/');
        new CellDisplayList()->convert([$command.'X'], 4, 1, Color::hex('#e5e5e5'), Color::hex('#000000'));
    }

    public static function originalCases(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/../Fixtures/NativeOverlayOriginalCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $index => $case) {
            foreach (self::profiles() as $label => [$density, $scale]) {
                yield $case['method'].' '.$index.' '.$label => [$case, $density, $scale];
            }
        }
    }

    public static function nonDrawingCommands(): iterable
    {
        foreach (self::OTHERS as $index => $command) {
            yield 'original non-cell sequence '.$index => [$command];
        }
    }

    public function testActualNativeImageEncodersRequirePortableContent()
    {
        $kitty = 'Symfony\\Component\\Console\\Terminal\\Image\\KittyGraphicsProtocol';
        $iterm = 'Symfony\\Component\\Console\\Terminal\\Image\\ITerm2Protocol';
        if (!class_exists($kitty) || !class_exists($iterm)) {
            self::markTestSkipped('The Console component is not installed.');
        }
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        foreach ([new $kitty()->encode($png, 4), new $kitty()->encode(str_repeat($png, 400), 4), new $iterm()->encode($png, 4)] as $image) {
            self::assertNotSame('', $image);
            try {
                new CellDisplayList()->convert(['ab'.$image.'cdefghij'], 10, 1, Color::hex('#e5e5e5'), Color::hex('#000000'));
                self::fail('Encoded graphics require a portable content provider.');
            } catch (\InvalidArgumentException $e) {
                self::assertSame('Native visual protocols require a portable content representation.', $e->getMessage());
            }
        }
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('profiles')]
    public function testPortableImageDataRemainsSupported(Density $density, int $scale)
    {
        $image = imagecreatetruecolor(1, 1);
        imagesetpixel($image, 0, 0, imagecolorallocate($image, 255, 0, 0));
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        $metrics = new TerminalTextMeasurer(8 * $scale, 16 * $scale);
        $operation = ['type' => 'image', 'x' => 0.0, 'y' => 0.0, 'width' => 2 * $metrics->cellWidth, 'height' => $metrics->cellHeight, 'data' => $png, 'mime-type' => 'image/png'];
        $layout = new ContentLayout($metrics->cellHeight, new DisplayList([$operation]));
        $line = new DisplayListRenderer($metrics, new MediaContext(2, 1)->withDensity($density))->render($layout->displayList, 2, 1)[0];
        self::assertSame('▀▀', AnsiUtils::stripAnsiCodes($line));
        self::assertSame([255, 0, 0], self::cells($line, 2)[0][0][1]);
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private static function compose(string $row, string $float, int $x, int $width, int $columns, bool $opaque, Density $density, int $scale): string
    {
        $metrics = new TerminalTextMeasurer(8 * $scale, 16 * $scale);
        $converter = new CellDisplayList($metrics);
        $foreground = Color::hex('#e5e5e5');
        $background = Color::hex('#000000');
        $operations = [['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => $columns * $metrics->cellWidth, 'height' => $metrics->cellHeight, 'color' => '#000000'], ...$converter->convert([$row], $columns, 1, $foreground, $background)->getOperations()];
        if ($width > 0 && $x < $columns && $x + $width > 0) {
            $operations[] = ['type' => 'push-transform', 'matrix' => [1.0, 0.0, 0.0, 1.0, $x * $metrics->cellWidth, 0.0]];
            $operations[] = ['type' => 'push-clip', 'x' => 0.0, 'y' => 0.0, 'width' => $width * $metrics->cellWidth, 'height' => $metrics->cellHeight];
            if ($opaque) {
                $operations[] = ['type' => 'rectangle', 'x' => 0.0, 'y' => 0.0, 'width' => $width * $metrics->cellWidth, 'height' => $metrics->cellHeight, 'color' => '#000000'];
            }
            array_push($operations, ...$converter->convert([$float], $width, 1, $foreground, $background)->getOperations());
            $operations[] = ['type' => 'pop-clip'];
            $operations[] = ['type' => 'pop-transform'];
        }
        $media = new MediaContext($columns, 1)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale));

        return new DisplayListRenderer($metrics, $media)->render(new DisplayList($operations), $columns, 1)[0];
    }

    private static function cells(string $line, int $columns): array
    {
        $line = (string) preg_replace(['/(?<=[\[;])4:2(?=[;m])/', '/(?<=[\[;])4:[1345](?=[;m])/'], ['21', '4'], $line);
        $screen = new ScreenBuffer($columns, 1);
        $screen->write($line);
        $cells = TerminalCellSnapshot::normalize($line, $columns, 1, [229, 229, 229], [0, 0, 0]);
        foreach ($cells[0] ?? [] as $column => $cell) {
            $attributes = explode(';', $cell[3]);
            if (\in_array('21', $attributes, true)) {
                $attributes = array_values(array_filter($attributes, static fn (string $attribute): bool => '4' !== $attribute));
            }
            $cells[0][$column][3] = implode(';', $attributes);
        }
        foreach ($screen->getCells()[0] as $column => $cell) {
            $tracker = new AnsiCodeTracker();
            $tracker->processText($cell['style']);
            if (!$tracker->isHidden() || !isset($cells[0][$column])) {
                continue;
            }
            $cells[0][$column][0] = ' ';
            if (!preg_match('/(?:^|;)(?:4|9|21|53)(?:;|$)/', $cells[0][$column][3])) {
                if ([0, 0, 0] === $cells[0][$column][2]) {
                    unset($cells[0][$column]);
                } else {
                    $cells[0][$column][1] = null;
                    $cells[0][$column][3] = '';
                }
            }
        }
        if ([] === ($cells[0] ?? [])) {
            unset($cells[0]);
        }

        return $cells;
    }

    private static function marker(): string
    {
        static $count = 0;
        ++$count;
        $cells = self::$random->getInt(1, 5);
        $rows = self::$random->getInt(1, 2);
        $sized = 0 !== self::$random->getInt(0, 2);

        return match (self::$random->getInt(0, 5)) {
            0 => "\x1b_pi:c;$count\x07",
            1 => "\x1b_pi:s;$count\x07",
            2 => "\x1b_Ga=T,".(self::$random->getInt(0, 1) ? 'i' : 'N')."=$count".($sized ? ",c=$cells,r=$rows" : '').";AAAA\x1b\\",
            3 => "\x1b_Ga=p,i=$count".($sized ? ",c=$cells,r=$rows" : '')."\x1b\\",
            4 => "\x1b_Ga=d,i=$count\x1b\\",
            default => "\x1b]1337;File=inline=1;name=$count".($sized ? ";width=$cells;height=$rows" : '').":AAAA\x07",
        };
    }

    private static function randomLine(int $columns, bool $row): string
    {
        $line = '';
        $width = 0;
        while ($width < $columns) {
            $kind = self::$random->getInt(0, 9);
            $room = $columns - $width;
            if ($kind <= 3) {
                $letter = $row || 0 === self::$random->getInt(0, 1);
                $line .= $letter ? \chr(self::$random->getInt($row ? 97 : 65, $row ? 122 : 90)) : ' ';
                ++$width;
            } elseif (4 === $kind && $room >= 2) {
                $line .= ['中', '😀', '日'][self::$random->getInt(0, 2)];
                $width += 2;
            } elseif (5 === $kind && $room >= AnsiUtils::TAB_WIDTH) {
                $line .= "\t";
                $width += AnsiUtils::TAB_WIDTH;
            } elseif (6 === $kind) {
                $line .= self::STYLES[self::$random->getInt(0, \count(self::STYLES) - 1)];
            } elseif (7 === $kind && $row) {
                $line .= self::LINKS[self::$random->getInt(0, 1)];
            } elseif (8 === $kind) {
                $line .= self::marker();
            } elseif (9 === $kind) {
                $line .= self::OTHERS[self::$random->getInt(0, \count(self::OTHERS) - 1)];
            }
        }

        return $line;
    }

    private static function sequences(string $line): array
    {
        $plain = '';
        $sequences = [];
        $column = 0;
        $pattern = '/('.self::MARKED.'|'.implode('|', array_map(static fn (string $sequence): string => preg_quote($sequence, '/'), self::OTHERS)).')/';
        foreach (preg_split($pattern, $line, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (preg_match('/^(?:'.self::MARKED.')$/', $part) || \in_array($part, self::OTHERS, true)) {
                $sequences[] = [$column, $part];
                continue;
            }
            $plain .= $part;
            $column += AnsiUtils::visibleWidth(str_replace("\t", str_repeat(' ', AnsiUtils::TAB_WIDTH), $part));
        }

        return [$plain, $sequences];
    }

    private static function withoutLinks(string $line): string
    {
        return (string) preg_replace('/\x1b\]8;[^\x07\x1b]*\x07/', '', str_replace("\t", str_repeat(' ', AnsiUtils::TAB_WIDTH), $line));
    }
}
