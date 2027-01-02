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
 * With white-space: break-spaces, spaces take room at the end of a line instead of hanging past it, and a line may break
 * after each of them. The expected lines are Chrome's, in a 12 characters wide paragraph.
 */
final class BreakSpacesTest extends TestCase
{
    /**
     * @param list<string> $lines
     */
    #[DataProvider('provideTexts')]
    public function testSpacesWrapLikeOtherCharacters(string $html, array $lines)
    {
        $result = new HtmlRenderer()->render('<!doctype html><style>body, p { margin: 0 }</style><body style="width: 96px"><p style="white-space: break-spaces">'.$html.'</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''));

        $text = [];
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                $row = (int) ($operation['y'] / 20);
                $text[$row] = ($text[$row] ?? '').$operation['text'];
            }
        }
        $this->assertSame($lines, array_values($text));
    }

    #[DataProvider('provideMinimumWidths')]
    public function testSpacesCountInTheNarrowestWidth(string $whiteSpace, string $text, float $width)
    {
        $session = new HtmlRenderer()->createSession('<!doctype html><style>body, p { margin: 0 }</style><p style="width: min-content; white-space: '.$whiteSpace.'">'.$text.'</p>', new RenderingContext(400, 200, null, null, null, new FontStyle('serif', 16, 20), [], ''));

        $this->assertSame($width, $session->render()->getBounds($session->getDocument()->querySelector('p'))[0]->width);
    }

    public static function provideMinimumWidths(): iterable
    {
        yield 'pre-wrap' => ['pre-wrap', 'aaa   bbb', 24.0];
        yield 'break-spaces' => ['break-spaces', 'aaa   bbb', 32.0];
        yield 'break-spaces, one space' => ['break-spaces', 'aaaa b', 40.0];
    }

    public static function provideTexts(): iterable
    {
        yield 'one space at a line end' => ['aaa bbb ccc ddd eee', ['aaa bbb ccc ', 'ddd eee']];
        yield 'spaces past a line end' => ['aaaaaaaaa      bbb', ['aaaaaaaaa   ', '   bbb']];
        yield 'two spaces' => ['aaa  bbb  ccc  ddd', ['aaa  bbb  ', 'ccc  ddd']];
        yield 'a space after a full line' => ['aaaaaaaaaaaa bbb', ['aaaaaaaaaaaa ', 'bbb']];
        yield 'spaces in an element' => ['x <b>aaaaaaa      bbb</b>', ['x aaaaaaa   ', '   bbb']];
        yield 'spaces after an element' => ['x <b>aaaaaaa</b>      bbb', ['x aaaaaaa   ', '   bbb']];
        yield 'a word over elements' => ['aa<b>a</b>aaaaaa      bbb', ['aaaaaaaaa   ', '   bbb']];
    }
}
