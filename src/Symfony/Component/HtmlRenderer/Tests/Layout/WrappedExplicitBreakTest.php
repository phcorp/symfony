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

final class WrappedExplicitBreakTest extends TestCase
{
    #[DataProvider('provideBreaks')]
    public function testAnExplicitBreakDoesNotAddAnotherLineAfterAnAlreadyFullInline(string $before, string $break, bool $float, float $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>html,body,p{margin:0;padding:0}body{font:16px/16px monospace}</style>'.($float ? '<div style="float:left;width:24px;height:32px">F</div>' : '').'<p>'.$before.$break.'<span id="after">C</span></p>');
        $source = $document->saveHtml();
        $result = (new HtmlRenderer())->render($document, new RenderingContext(160, 200));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type'] && 'C' === $op['text']));
        $this->assertCount(1, $text);
        $this->assertSame($expected, $text[0]['y']);
        $this->assertSame($source, $document->saveHtml());
    }

    public static function provideBreaks(): iterable
    {
        $wrapped = 'aa bb cc dd ee ff gg hh ii jj kk ll mm nn oo pp q rr ss tt uu';
        yield 'exactly full text' => [str_repeat('a', 20), '<br>', false, 16.0];
        yield 'wrapped text' => [$wrapped, '<br>', false, 48.0];
        yield 'wrapped text beside a float' => [$wrapped, '<br>', true, 64.0];
        yield 'nested inline ending at the break' => ['<span>'.$wrapped.'</span>', '<br>', false, 48.0];
        yield 'consecutive breaks retain their empty line' => [str_repeat('a', 20), '<br><br>', false, 32.0];
        yield 'clearance still advances below the float' => ['A', '<br style="clear:both">', true, 32.0];
    }
}
