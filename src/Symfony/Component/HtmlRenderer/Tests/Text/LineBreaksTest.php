<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Text;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\HtmlRenderer\Text\LineBreaks;

/**
 * The soft wrap opportunities Chrome 159 takes in a box of no width, read from the line of each character.
 */
class LineBreaksTest extends TestCase
{
    #[DataProvider('chromeBreaks')]
    public function testBreaksAsChrome(array $tokens, string $wordBreak = 'normal', string $lineBreak = 'auto')
    {
        $this->assertSame($tokens, LineBreaks::tokens(implode('', $tokens), $wordBreak, $lineBreak));
    }

    public static function chromeBreaks(): iterable
    {
        yield [['他', '说：', '“你', '好！”', '然', '后', '走', '了。']];
        yield [['「こ', 'ん', 'に', 'ち', 'は」', 'と', '彼', 'は', '言', 'っ', 'た。']];
        yield [['中', '文', '（括', '号）', '和', '“引', '号”', '以', '及', '《书', '名》。']];
        yield [['价', '格：', '¥100，', '约', '$15。']];
        yield [['ァ', 'ィ', 'ゥ', 'ェ', 'ォ', 'ッ', 'ャ', 'ュ', 'ョ', 'ヮ']];
        yield [['C’est ', 'l’été ', '; ', 'il ', 'fait ', '« ', 'beau ', '» ', '!']];
        yield [['Ça ', 'coûte ', '15 ', '€ ', '(environ).']];
        yield [['Привет, ', 'мир! ', 'Как ', 'дела?']];
        yield [['https://example.com/path/to/page?', 'query=1&b=2#frag']];
        yield [['foo.bar(baz, ', '[1, ', '2]).qux{x}']];
        yield [['array_map(fn($x) ', '=> ', '$x ', '* ', '2, ', '$list);']];
        yield [['50% ', 'off ', '— ', '3/4 ', 'cup, ', '1.5kg, ', '-20°C, ', '+33 ', '6 ', '12 ', '34 ', '56 ', '78']];
        yield [['a', '—', 'b–', 'c-', 'd‐', 'e']];
        yield [['v1.2.3-', 'beta+build']];
        yield [['😀 ', 'emoji ', '👍🏽 ', 'and ', '👨‍👩‍👧 ', 'family ', '🇫🇷', '🇩🇪 ', 'flags']];
        yield [["a\u{200b}", "b\u{200b}", 'c']];
        yield [['mixed', '中', '文', 'English', '混', '合', 'text']];
        yield [['«中', '文»']];
        yield [['ｆ', 'ｕ', 'ｌ', 'ｌ', 'ｗ', 'ｉ', 'ｄ', 'ｔ', 'ｈ　', 'ｔ', 'ｅ', 'ｘ', 'ｔ']];
        yield [['中', '文', '（括', '号）', '和', '“引', '号”', '以', '及', '《书', '名》。'], 'break-all'];
        yield [['ァ', 'ィ', 'ゥ', 'ェ', 'ォ', 'ッ', 'ャ', 'ュ', 'ョ', 'ヮ'], 'break-all'];
        yield [['f', 'o', 'o.', 'b', 'a', 'r', '(b', 'a', 'z, ', '[1, ', '2]).', 'q', 'u', 'x', '{x}'], 'break-all'];
        yield [['m', 'i', 'x', 'e', 'd', '中', '文', 'E', 'n', 'g', 'l', 'i', 's', 'h', '混', '合', 't', 'e', 'x', 't'], 'break-all'];
        yield [['中文', '（括号）', '和', '“引号”', '以及', '《书名》。'], 'keep-all'];
        yield [['ァィゥェォッャュョヮ'], 'keep-all'];
        yield [['foo.bar(baz, ', '[1, ', '2]).qux{x}'], 'keep-all'];
        yield [['mixed中文English混合text'], 'keep-all'];
        yield [['中', '文', '（括', '号）', '和', '“引', '号”', '以', '及', '《书', '名》。'], 'normal', 'strict'];
        yield [['ァィゥェォッャュョヮ'], 'normal', 'strict'];
        yield [['foo.bar(baz, ', '[1, ', '2]).qux{x}'], 'normal', 'strict'];
        yield [['mixed', '中', '文', 'English', '混', '合', 'text'], 'normal', 'strict'];
        yield [['index.php?', 'article_id=57']];
        yield [["x?\u{301}", 'a']];
        yield [["x,\u{308}\u{301}", '(a)']];
        yield [["-\u{301}a"]];
        yield [['a!b/c$d@e']];
        yield [['call(x),', '(next)']];
        yield [['ABCD-', '1234 ', 'x ', '-5678']];
        yield [['va?', 'Très!', 'Ça']];
        yield [['a-', 'é ', '-é']];
        yield [['こ', 'と', 'ばァー'], 'normal', 'strict'];
        yield [['々', 'ゝ…', '…'], 'normal', 'loose'];
        yield [['a', 'b', '(', 'c', ')', 'd', '.', 'e'], 'normal', 'anywhere'];
        yield [['a', 'a', 'a', '(b', 'b', 'b)', 'c', 'c', 'c.', 'd', 'd', 'd'], 'break-all'];
    }

    /**
     * A text with characters past the simple ones is cut word by word: its breaks are those of its graphemes taken one
     * by one over the whole text.
     */
    public function testWordsBreakAsTheGraphemesOfTheWholeText()
    {
        $characters = ['a', 'Z', '0', ' ', '  ', "\t", "\n", "\r\n", '-', '?', '!', '/', '(', ')', '[', '{', '"', "'", '.', ',', '%', '$', '+', '<', '|', '\\', 'é', 'ß', '’', '“', '”', '«', '»', '—', '–', '‐', '¶', '…', '€', '中', '。', '（', '）', 'ァ', 'ー', '々', '😀', '👍🏽', '🇫🇷', "\u{200B}", "\u{200D}", "\u{2060}", "\u{301}", "\u{FE0F}", 'א', '١', 'Ж', '½', '°'];
        $graphemes = new \ReflectionMethod(LineBreaks::class, 'classTokens');
        $random = new Randomizer(new Mt19937(1));
        for ($i = 0; $i < 2000; ++$i) {
            $text = '';
            for ($length = $random->getInt(1, 12); $length > 0; --$length) {
                $text .= $characters[$random->getInt(0, \count($characters) - 1)];
            }
            foreach ([['normal', 'auto'], ['keep-all', 'auto'], ['normal', 'strict'], ['normal', 'loose']] as [$wordBreak, $lineBreak]) {
                $this->assertSame($graphemes->invoke(null, $text, $wordBreak, $lineBreak), LineBreaks::tokens($text, $wordBreak, $lineBreak), json_encode([$text, $wordBreak, $lineBreak], \JSON_UNESCAPED_UNICODE));
            }
        }
    }

    public function testJoinsAtTheBoundaryOfTwoTexts()
    {
        $this->assertFalse(LineBreaks::joins('a?', 'b'));
        $this->assertTrue(LineBreaks::joins('a', '?b'));
        $this->assertFalse(LineBreaks::joins('A-', '1'));
        $this->assertTrue(LineBreaks::joins(' -', '1'));
        $this->assertTrue(LineBreaks::joins('a(', 'b', 'break-all'));
        $this->assertFalse(LineBreaks::joins('a', 'b', 'break-all'));
    }
}
