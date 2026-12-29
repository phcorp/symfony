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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

/**
 * A line may break after hyphens, before what is not punctuation that closes or joins. The expected lines are Chrome's,
 * in a 12 characters wide paragraph.
 */
final class HyphenBreakTest extends TestCase
{
    /**
     * @param list<string> $lines
     */
    #[DataProvider('provideTexts')]
    public function testALineBreaksAfterAHyphen(string $html, array $lines)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>body, p { margin: 0 }</style><body style="width: 96px"><p>'.$html.'</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''));

        $text = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                $row = (int) ($operation['y'] / 20);
                $text[$row] = ($text[$row] ?? '').$operation['text'];
            }
        }
        $this->assertSame($lines, \array_map(trim(...), array_values($text)));
    }

    public static function provideTexts(): iterable
    {
        yield 'words' => ['aaa-bbb-ccc-ddd-eee', ['aaa-bbb-ccc-', 'ddd-eee']];
        yield 'before a digit' => ['aaaaaaaaaaaa-5', ['aaaaaaaaaaaa-', '5']];
        yield 'two hyphens' => ['aaaaaaaaa--bbb', ['aaaaaaaaa--', 'bbb']];
        yield 'unicode hyphen' => ["aaaaaaaaaa\u{2010}bbbb", ["aaaaaaaaaa\u{2010}", 'bbbb']];
        yield 'before a bracket' => ['aaaaaaaaaa-(bbbb)', ['aaaaaaaaaa-', '(bbbb)']];
        yield 'not before a period' => ['aaaaaaaaaaa-.bbb', ['aaaaaaaaaaa-.bbb']];
        yield 'accented letters' => ['éééééééééé-ççç', ['éééééééééé-', 'ççç']];
        yield 'not in a negative number' => ['temperature -5', ['temperature', '-5']];
        yield 'not in a negative number in brackets' => ['aaaaaaaaaa (-5)', ['aaaaaaaaaa', '(-5)']];
        yield 'after a space before a letter' => ['aaaaaaaaaa -foo', ['aaaaaaaaaa -', 'foo']];
        yield 'after punctuation' => ['aaaaaaaaaa)-b', ['aaaaaaaaaa)-', 'b']];
        yield 'in a link' => ['x <a href="#">aaa-bbb-ccc-ddd</a>', ['x aaa-bbb-', 'ccc-ddd']];
    }
}
