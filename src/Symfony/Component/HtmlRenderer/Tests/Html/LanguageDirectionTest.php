<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\LanguageDirection;

final class LanguageDirectionTest extends TestCase
{
    public function testFirstStrongUsesBidiClassesRatherThanScriptOrDigits()
    {
        foreach ([['...', null], ['١٢٣ abc', 'ltr'], ['123 אבג', 'rtl'], ['\u{200E}א', 'ltr'], ['\u{200F}a', 'rtl'], ['\u{061C}a', 'rtl'], ['😀́abc', 'ltr']] as [$text, $direction]) {
            $text = str_replace(['\\u{200E}', '\\u{200F}', '\\u{061C}'], ["\u{200E}", "\u{200F}", "\u{061C}"], $text);
            $this->assertSame($direction, LanguageDirection::firstStrong([$text]));
        }
    }

    public function testIsolatesAreSkippedAcrossChunksWithoutConcatenation()
    {
        $this->assertSame('ltr', LanguageDirection::firstStrong(["\u{2067}אבג", "\u{2066}abc\u{2069}", "\u{2069}...", 'Latin']));
        $this->assertNull(LanguageDirection::firstStrong(["\u{2068}abc", 'אבג']));
        $this->assertSame('rtl', LanguageDirection::firstStrong(["\u{2069}...", 'אבג']));
    }

    public function testParagraphSeparatorsEndTheFirstStrongSearch()
    {
        $this->assertNull(LanguageDirection::firstStrong(['...', "\u{2029}", 'אבג']));
        $this->assertNull(LanguageDirection::firstStrong(["\u{2067}אבג", "\u{2029}", "\u{2069}abc"]));
        $this->assertSame('rtl', LanguageDirection::firstStrong(["אבג\u{2029}abc"]));
        $this->assertSame('ltr', LanguageDirection::firstStrong(["abc\u{2029}אבג"]));
        $this->assertSame('rtl', LanguageDirection::firstStrong(['...', 'אבג']));
    }

    public function testInvalidUtf8IsRejected()
    {
        $this->expectException(\InvalidArgumentException::class);
        LanguageDirection::firstStrong(["\xFF"]);
    }

    public function testFirstStrongStopsReadingTheStreamAfterADecision()
    {
        $chunks = static function (): iterable {
            yield 'Latin';
            throw new \LogicException('Later source chunks were read.');
        };
        $this->assertSame('ltr', LanguageDirection::firstStrong($chunks()));
    }
}
