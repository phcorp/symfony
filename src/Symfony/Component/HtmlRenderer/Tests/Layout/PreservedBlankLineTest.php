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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PreservedBlankLineTest extends TestCase
{
    #[DataProvider('blankLines')]
    public function testEditableBlankLinesRetainTheirSourceCaret(string $text, int $offset, float $y)
    {
        $session = new HtmlRenderer()->createSession('<textarea style="width:100px;height:80px;padding:0;border:0;font-size:16px;line-height:16px">'.htmlspecialchars($text).'</textarea>', new RenderingContext(100, 100, null, null, null, null, [], ''));
        $input = $session->getDocument()->querySelector('textarea');
        $session->focus($input);
        $session->setTextSelection($input, $offset, $offset);
        $result = $session->render();
        $carets = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'caret' === $op['type']));
        $this->assertCount(1, $carets);
        $this->assertSame([0.0, $y], [$carets[0]['x'], $carets[0]['y']]);
        $this->assertSame($offset, $result->getTextPosition($input, 0, $y + 8));
        $this->assertSame($text, $session->getValue($input));
        $session->focus(null);
        $this->assertSame($offset, $session->render()->getTextPosition($input, 0, $y + 8));
    }

    public function testOrdinaryPreservedTextDoesNotAddALineAfterTheFinalBreak()
    {
        foreach (["ab\n" => 16.0, "ab\n\n" => 32.0, "ab\n\nc" => 48.0] as $text => $height) {
            $result = new HtmlRenderer()->render('<pre id="p" style="margin:0;font:16px/16px monospace">'.htmlspecialchars($text).'</pre>', new RenderingContext(100, 100));
            $this->assertSame($height, $result->getBounds($result->getDocument()->getElementById('p'))[0]->height);
        }
    }

    public static function blankLines(): iterable
    {
        yield 'middle' => ["ab\n\nc", 3, 16.0];
        yield 'hidden hyphen' => ["a\u{00AD}b\n\nc", 4, 16.0];
        yield 'tab' => ["a\tb\n\nc", 4, 16.0];
        yield 'last' => ["ab\n", 3, 16.0];
        yield 'last after blank' => ["ab\n\n", 4, 32.0];
    }
}
