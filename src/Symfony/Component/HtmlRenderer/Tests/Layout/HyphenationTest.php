<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class HyphenationTest extends TestCase
{
    public function testDiscretionaryHyphenOnlyAppearsAtTheChosenBreak()
    {
        $this->assertSame(['ab-', 'cd'], $this->lines('ab&shy;cd', 'width:24px'));
        $this->assertSame(['abcd'], $this->lines('ab&shy;cd', 'width:32px'));
        $this->assertSame(['abcd'], $this->lines('ab&shy;cd', 'width:24px;hyphens:none'));
        $this->assertSame(['abcd'], $this->lines('ab&shy;cd', 'width:24px;white-space:nowrap'));
    }

    public function testUsesRemainingLineSpaceAndCustomHyphen()
    {
        $this->assertSame(['X ab-', 'cdef'], $this->lines('X ab&shy;cdef', 'width:40px'));
        $this->assertSame(['ab=', 'cd'], $this->lines('ab&shy;cd', 'width:24px;hyphenate-character:"="'));
    }

    /**
     * Like Chrome, hyphenate-limit-chars limits the hyphens a dictionary places, and never soft hyphens.
     */
    public function testHyphenateLimitCharsLimitsDictionaryHyphensOnly()
    {
        $this->assertSame(['ab-', 'cd'], $this->lines('ab&shy;cd', 'width:24px;hyphenate-limit-chars:5'));
        $this->assertSame(['ab-', 'cd'], $this->lines('ab&shy;cd', 'width:24px;hyphens:auto;hyphenate-limit-chars:5 3 3'));
        $dictionary = new class implements HyphenatorInterface {
            public function hyphenate(string $word, string $language): array
            {
                return [2];
            }
        };
        foreach (['5' => ['abcd'], '4 2 2' => ['ab-', 'cd'], '4 3 1' => ['abcd']] as $limits => $lines) {
            $result = (new HtmlRenderer())->render('<p lang="en" style="margin:0;width:24px;font-size:16px;line-height:16px;hyphens:auto;hyphenate-limit-chars:'.$limits.'">abcd</p>', new RenderingContext(100, 100, null, null, null, null, [], '', [], $dictionary));
            $this->assertSame($lines, array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')), $limits);
        }
    }

    public function testInjectedDictionaryUsesInheritedLanguageAndPreservesTheDom()
    {
        $dictionary = new class implements HyphenatorInterface {
            public array $calls = [];

            public function hyphenate(string $word, string $language): array
            {
                $this->calls[] = [$word, $language];

                return [2];
            }
        };
        $context = new RenderingContext(100, 100, null, null, null, null, [], '', [], $dictionary);
        $result = (new HtmlRenderer())->render('<style>p{width:24px;font-size:16px;line-height:16px;hyphens:auto}</style><section lang="FR"><p>abcd</p></section>', $context);
        $this->assertSame(['ab-', 'cd'], array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
        $this->assertSame('abcd', $result->getDocument()->querySelector('p')->textContent);
        $this->assertSame([['abcd', 'fr']], $dictionary->calls);
        $this->assertSame($dictionary, $context->withViewport(120, 80)->hyphenator);
    }

    public function testDictionaryHyphenatedWordsJoinedAcrossInlineBoxesBreakInTheMinContentWidth()
    {
        $dictionary = new class implements HyphenatorInterface {
            public function hyphenate(string $word, string $language): array
            {
                return range(2, mb_strlen($word) - 2, 3);
            }
        };
        foreach (['x<b>hyphenation</b>', '<b>hyphenation</b>x', 'x<b>hyphenation</b>y'] as $html) {
            $result = (new HtmlRenderer())->render('<style>body{margin:0}p{margin:0;font-size:16px;line-height:16px;hyphens:auto;width:min-content}</style><p lang="en">'.$html.'</p>', new RenderingContext(400, 100, null, null, null, null, [], '', [], $dictionary));
            // "phe-", not the unhyphenated joined word
            $this->assertSame(32.0, $result->getBounds($result->getDocument()->querySelector('p'))[0]->width, $html);
        }
    }

    /**
     * Like Chrome, a decorated inline box joined to the text before it starts on the line of that text when its first word
     * may be hyphenated there: the word is no wider than its part before a hyphen.
     */
    public function testDecoratedBoxJoinedToTheTextBeforeItHyphenatesItsFirstWordOnTheLineOfThatText()
    {
        $dictionary = new class implements HyphenatorInterface {
            public function hyphenate(string $word, string $language): array
            {
                return 'internationalization' === $word ? [5, 10, 15] : [];
            }
        };
        foreach (['', 'text-indent:16px;'] as $indent) {
            foreach (['internationalization', '<b>internationalization</b>'] as $word) {
                $result = (new HtmlRenderer())->render('<style>body{margin:0}p{margin:0;width:200px;font:16px/16px monospace}span{padding:0 4px}</style><p lang="en" style="'.$indent.'hyphens:auto">x aaaa<span>'.$word.' cc</span></p>', new RenderingContext(400, 100, null, null, null, null, [], '', [], $dictionary));
                $bounds = $result->getBounds($result->getDocument()->querySelector('span'));
                $this->assertSame(0.0, $bounds[0]->y, $indent.$word);
                $this->assertCount(3, $bounds, $indent.$word);
            }
        }
    }

    public function testFractionalProportionalMeasurementsChooseTheBreak()
    {
        $measurer = new class implements TextMeasurerInterface {
            public function measure(string $text, FontStyle $font): TextMetrics
            {
                $width = 0.0;
                foreach (mb_str_split($text) as $character) {
                    $width += match ($character) {
                        'W' => 10.5, 'i' => 2.25, '-' => 3.5, default => 0.0,
                    };
                }

                return new TextMetrics($width, 12, 4);
            }
        };
        $result = (new HtmlRenderer())->render('<p style="width:16.25px;font-size:16px;line-height:16px">Wi&shy;Wi</p>', new RenderingContext(100, 100, $measurer));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']));
        $this->assertSame(['Wi-', 'Wi'], array_column($text, 'text'));
        $this->assertSame([16.25, 12.75], array_column($text, 'width'));
    }

    public function testHiddenSoftHyphensPreserveEditingCaretSelectionAndHitPositions()
    {
        $session = (new HtmlRenderer())->createSession('<input style="width:100px;padding:0;border:0;font-size:16px" value="ab&shy;cd">', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $input = $session->getDocument()->querySelector('input');
        $session->focus($input);
        $session->handleKey(new KeyboardEvent('End'));
        $result = $session->render();
        $carets = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertSame(32.0, $carets[0]['x']);
        $this->assertSame([5, 5], $session->getTextSelection($input));
        $this->assertSame(5, $result->getTextPosition($input, 32, 8));
        $this->assertSame(3, $result->getTextPosition($input, 16, 8));
        $session->setTextSelection($input, 0, 5);
        $rectangles = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'rectangle' === $op['type']));
        $this->assertContains(32.0, array_column($rectangles, 'width'));
        $this->assertSame("ab\u{00AD}cd", $session->getValue($input));
    }

    public function testChosenManualHyphenRetainsItsBeforeAndAfterSourceBoundaries()
    {
        $session = (new HtmlRenderer())->createSession('<textarea style="width:24px;height:64px;padding:0;border:0;font-size:16px;line-height:16px">ab&shy;cd</textarea>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $input = $session->getDocument()->querySelector('textarea');
        $session->focus($input);
        $session->setTextSelection($input, 2, 2);
        $carets = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertSame([16.0, 0.0], [$carets[0]['x'], $carets[0]['y']]);
        $session->setTextSelection($input, 3, 3);
        $result = $session->render();
        $carets = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertSame([0.0, 16.0], [$carets[0]['x'], $carets[0]['y']]);
        $this->assertSame(2, $result->getTextPosition($input, 16, 8));
        $this->assertSame(3, $result->getTextPosition($input, 23.99, 8));
    }

    public function testHiddenHyphensKeepBlankLineSourcePositions()
    {
        $session = (new HtmlRenderer())->createSession("<textarea style=\"width:100px;height:80px;padding:0;border:0;font-size:16px;line-height:16px\">a&shy;b\n\nc</textarea>", new RenderingContext(100, 100, null, null, null, null, [], ''));
        $input = $session->getDocument()->querySelector('textarea');
        $session->focus($input);
        $session->setTextSelection($input, 4, 4);
        $carets = array_values(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertSame([0.0, 16.0], [$carets[0]['x'], $carets[0]['y']]);
    }

    private function lines(string $text, string $style): array
    {
        $result = (new HtmlRenderer())->render('<p style="margin:0;font-size:16px;line-height:16px;'.htmlspecialchars($style).'">'.$text.'</p>', new RenderingContext(100, 100));

        return array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
    }
}
