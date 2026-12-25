<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmphasisCharacterTest extends TestCase
{
    #[DataProvider('texts')]
    public function testCharacterEligibilityPreservesText(string $text, int $count)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>p{font:16px/32px monospace;white-space:pre;text-emphasis:circle}</style><p id="p"></p>', new RenderingContext(390, 844));
        $paragraph = $session->getDocument()->getElementById('p');
        $paragraph->textContent = $text;
        $marks = array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && '●' === $operation['text']);
        $this->assertCount($count, $marks);
        $this->assertSame($text, $paragraph->textContent);
    }

    public static function texts(): iterable
    {
        yield 'ordinary punctuation' => ['a!b', 2];
        yield 'symbol punctuation' => ['#%&@', 4];
        yield 'compatible symbol punctuation' => ['﹟﹠﹪﹫＃％＆＠', 8];
        yield 'other symbol punctuation' => ['§¶؉؊٪‰‱⁊⁋⁓〽', 11];
        yield 'space with combining accent matches Chrome' => ["a \u{0301}b", 2];
        yield 'ordinary word separator' => ['a b', 2];
        yield 'combining accent alone' => ["\u{0301}", 1];
        yield 'emoji' => ['😀', 1];
        yield 'encoded ligature' => ['ﬁ', 1];
        yield 'separate letters' => ['fifi', 4];
        yield 'private use glyph' => ["\u{E000}", 1];
        yield 'control format' => ["a\u{200D}b", 2];
    }
}
