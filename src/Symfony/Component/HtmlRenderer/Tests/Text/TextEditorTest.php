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
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Text\TextEditor;

final class TextEditorTest extends TestCase
{
    public function testGraphemeNavigationSelectionAndReplacement()
    {
        $editor = new TextEditor("Ae\u{0301}中");
        $editor->key(new KeyboardEvent('ArrowLeft'));
        $editor->key(new KeyboardEvent('ArrowLeft', null, true));
        $this->assertSame([2, 1], $editor->getSelection());
        $editor->key(new KeyboardEvent('Text', 'B'));
        $this->assertSame('AB中', $editor->getText());
        $editor->key(new KeyboardEvent('Delete'));
        $this->assertSame('AB', $editor->getText());
    }

    public function testMultilineNavigationAndSelectAll()
    {
        $editor = new TextEditor("first\nsecond");
        $editor->key(new KeyboardEvent('Home'));
        $editor->key(new KeyboardEvent('ArrowUp'));
        $this->assertSame([0, 0], $editor->getSelection());
        $editor->key(new KeyboardEvent('a', null, false, true));
        $editor->key(new KeyboardEvent('Text', 'Replaced'));
        $this->assertSame('Replaced', $editor->getText());
    }

    #[DataProvider('provideLengthLimits')]
    public function testLengthLimitUsesUtf16CodeUnits(string $initial, int $anchor, int $focus, string $insert, int $maximum, string $expected)
    {
        $editor = new TextEditor($initial);
        $editor->setSelection($anchor, $focus);
        $editor->key(new KeyboardEvent('Text', $insert), true, false, $maximum);

        $this->assertSame($expected, $editor->getText());
    }

    public static function provideLengthLimits(): iterable
    {
        yield 'surrogate pair cannot fit one unit' => ['', 0, 0, '😀', 1, ''];
        yield 'surrogate pair fits two units' => ['', 0, 0, '😀', 2, '😀'];
        yield 'paste stops before an incomplete pair' => ['', 0, 0, '😀😀a', 3, '😀'];
        yield 'mixed text keeps its prefix' => ['', 0, 0, 'a😀b', 3, 'a😀'];
        yield 'existing pair consumes two units' => ['😀', 1, 1, 'ab', 3, '😀a'];
        yield 'replacement frees both units' => ['😀a', 0, 1, 'bc', 3, 'bca'];
        yield 'combining sequence uses two units' => ['', 0, 0, "e\u{0301}", 1, 'e'];
    }
}
