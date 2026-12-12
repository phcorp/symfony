<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Form;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Form\SelectOptions;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class SelectOptionsTest extends TestCase
{
    #[DataProvider('provideOptionText')]
    public function testOptionText(string $html, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><select><option></option></select>');
        $option = $document->querySelector('option');
        $option->innerHTML = $html;

        self::assertSame($expected, SelectOptions::value($option));
        self::assertSame($expected, SelectOptions::label($option));
    }

    public static function provideOptionText(): iterable
    {
        yield 'ASCII whitespace' => [" \tA\r\n\f B \t", 'A B'];
        yield 'vertical tabs' => ["\vA\v", "\vA\v"];
        yield 'script contents' => ['A<script>ignored</script>B', 'AB'];
        yield 'nested script contents' => ['<span>A<script>ignored</script>B</span>C', 'ABC'];
        yield 'SVG script contents' => ['A<svg><script>ignored</script><text>B</text></svg>C', 'ABC'];
        yield 'template contents' => ['A<template>ignored</template>B', 'AB'];
        yield 'comments' => ['A<!-- ignored -->B', 'AB'];
        yield 'whitespace around script' => [" A \t<script>ignored</script>\n B ", 'A B'];
    }

    public function testExplicitAttributesPreserveTheirWhitespace()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><option value=" A " label=" B ">C<script>ignored</script></option>');
        $option = $document->querySelector('option');

        self::assertSame(' A ', SelectOptions::value($option));
        self::assertSame(' B ', SelectOptions::label($option));
    }

    public function testSubmittedOptionValueExcludesScriptContents()
    {
        $session = new HtmlRenderer()->createSession('<form><select name="choice"><option selected>A<script>ignored</script>B</option></select></form>', new RenderingContext(320, 160));
        $document = $session->getDocument();

        self::assertSame('AB', $session->getValue($document->querySelector('select')));
        self::assertSame(['choice' => 'AB'], $session->submit($document->querySelector('form'))?->values);
    }

    #[DataProvider('provideOptionLabels')]
    public function testOptionLabel(string $label, string $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><select><option value=""> A <script>ignored</script> B </option></select>');
        $option = $document->querySelector('option');
        $option->setAttribute('label', $label);

        self::assertSame($expected, SelectOptions::label($option));
        self::assertSame('', SelectOptions::value($option));
    }

    public static function provideOptionLabels(): iterable
    {
        yield 'empty label falls back to text' => ['', 'A B'];
        yield 'zero label' => ['0', '0'];
        yield 'whitespace label' => [' ', ' '];
    }

    #[DataProvider('provideDisplaySizes')]
    public function testSelectSizeControlsSelectionAndRowHeight(string $attributes, string $reference)
    {
        $session = new HtmlRenderer()->createSession('<form><select name="a" '.$attributes.'><option>A</option></select><select name="b" '.$reference.'><option>A</option></select></form>', new RenderingContext(320, 160));
        $document = $session->getDocument();
        [$a, $b] = $document->querySelectorAll('select');
        $result = $session->render();

        self::assertSame($session->getValue($b), $session->getValue($a));
        self::assertSame($result->getBounds($b)[0]->height, $result->getBounds($a)[0]->height);
    }

    public static function provideDisplaySizes(): iterable
    {
        yield 'single row' => ['size="1e2"', 'size="1"'];
        yield 'three rows' => ['size="3e2"', 'size="3"'];
        yield 'zero multiple size' => ['size="0" multiple', 'multiple'];
        yield 'invalid multiple size' => ['size="invalid" multiple', 'multiple'];
        yield 'overflow' => ['size="4294967296"', ''];
    }

    #[DataProvider('provideSelectSizes')]
    public function testEmptyOptionLabelRendersText(string $attributes)
    {
        $session = new HtmlRenderer()->createSession('<form><select name="choice" '.$attributes.'><option selected label="" value="">Fallback</option></select></form>', new RenderingContext(320, 160));
        $document = $session->getDocument();

        self::assertContains('Fallback', array_column($session->render()->getDisplayList()->getOperations(), 'text'));
        self::assertSame(['choice' => ''], $session->submit($document->querySelector('form'))?->values);
    }

    public static function provideSelectSizes(): iterable
    {
        yield 'dropdown' => [''];
        yield 'list box' => ['size="2"'];
    }
}
