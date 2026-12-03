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
use Symfony\Component\HtmlRenderer\Paint\DisplayList;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\TuiHtml\Render\DisplayListRenderer;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NeutralMarkerFallbackTest extends TestCase
{
    #[DataProvider('providePolicies')]
    public function testNeutralMarkersKeepTheirGapUnderTheExistingBidiPolicy(?bool $enabled, string $terminal, string $text)
    {
        $vars = ['TERM_PROGRAM' => getenv('TERM_PROGRAM'), 'KONSOLE_VERSION' => getenv('KONSOLE_VERSION'), 'TERM' => getenv('TERM')];
        try {
            putenv('TERM_PROGRAM');
            putenv('KONSOLE_VERSION');
            putenv('TERM=xterm');
            if ('apple' === $terminal) {
                putenv('TERM_PROGRAM=Apple_Terminal');
            }
            if ('konsole' === $terminal) {
                putenv('KONSOLE_VERSION=240100');
            }
            if ('mlterm' === $terminal) {
                putenv('TERM=mlterm');
            }
            Bidi::setEnabled($enabled);
            $software = Bidi::isAvailable();
            $native = 'none' !== $terminal;
            self::assertSame($native, Bidi::terminalReorders());
            $list = new DisplayList([['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'width' => 32.0, 'height' => 16.0, 'text' => $text, 'direction' => 'rtl', 'pseudo-element' => 'marker', 'color' => 'white']]);
            $line = AnsiUtils::stripAnsiCodes((new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), new MediaContext(8, 1)))->render($list, 8, 1)[0]);
            $expected = $software || !$native ? ' '.rtrim($text) : $text;
            self::assertSame($expected, substr($line, 0, \strlen($expected)));
        } finally {
            Bidi::setEnabled(null);
            foreach ($vars as $key => $value) {
                putenv(false === $value ? $key : $key.'='.$value);
            }
        }
    }

    public static function providePolicies(): iterable
    {
        foreach ([null, true, false] as $enabled) {
            foreach (['none', 'apple', 'konsole', 'mlterm'] as $terminal) {
                foreach (['• ', '◉́ ', '🟥 '] as $text) {
                    yield (null === $enabled ? 'default' : ($enabled ? 'enabled' : 'disabled')).'-'.$terminal.'-'.$text => [$enabled, $terminal, $text];
                }
            }
        }
    }

    public function testOrdinaryRtlAndDecimalMarkerTextStayLogicalWhenSoftwareBidiIsDisabled()
    {
        $vars = ['TERM_PROGRAM' => getenv('TERM_PROGRAM'), 'KONSOLE_VERSION' => getenv('KONSOLE_VERSION'), 'TERM' => getenv('TERM')];
        try {
            putenv('TERM_PROGRAM');
            putenv('KONSOLE_VERSION');
            putenv('TERM=xterm');
            Bidi::setEnabled(false);
            foreach ([['• ', false], ['12. ', true], ['1 ', true], ['אב ', true], ['A ', true], ['界 ', true], ['•', true], ['•x ', true], ['  • ', true], ['• ', true, 'ltr']] as $case) {
                [$text, $marker] = $case;
                $direction = $case[2] ?? 'rtl';
                $op = ['type' => 'text', 'x' => 0.0, 'y' => 0.0, 'text' => $text, 'direction' => $direction, 'color' => 'white'];
                if ($marker) {
                    $op['pseudo-element'] = 'marker';
                }
                $line = AnsiUtils::stripAnsiCodes((new DisplayListRenderer(new \Symfony\Component\TuiHtml\Render\TerminalTextMeasurer(), new MediaContext(8, 1)))->render(new DisplayList([$op]), 8, 1)[0]);
                self::assertSame($text, substr($line, 0, \strlen($text)));
            }
        } finally {
            Bidi::setEnabled(null);
            foreach ($vars as $key => $value) {
                putenv(false === $value ? $key : $key.'='.$value);
            }
        }
    }
}
