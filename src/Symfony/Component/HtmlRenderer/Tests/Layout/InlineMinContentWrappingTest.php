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

final class InlineMinContentWrappingTest extends TestCase
{
    #[DataProvider('provideWrapping')]
    public function testOrdinaryInlineTextWrapsAgainstItsContainingBlock(string $hyphens, float $width, float $fontSize, array $expected)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>body,p{margin:0}p{font-size:'.$fontSize.'px;line-height:'.$fontSize.'px;hyphens:'.$hyphens.'}</style><p>Automatic hyphenation breaks super&shy;califragilistic words.</p>');
        $source = $document->saveHtml();
        $paragraph = $document->querySelector('p');
        $result = (new HtmlRenderer())->render($document, new RenderingContext($width, 200));
        $text = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']));
        $this->assertSame($expected, array_column($text, 'text'));
        $this->assertSame($width, $result->getBounds($paragraph)[0]->width);
        $this->assertGreaterThan($width, max(array_column($text, 'width')));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($paragraph, $document->querySelector('p'));
    }

    public static function provideWrapping(): iterable
    {
        foreach ([16.0, 19.5] as $fontSize) {
            foreach ([12 * $fontSize / 2, 12 * $fontSize / 2 + .5] as $width) {
                yield 'manual '.$fontSize.' '.$width => ['manual', $width, $fontSize, ['Automatic', 'hyphenation', 'breaks', 'super-', 'califragilistic', 'words.']];
                yield 'none '.$fontSize.' '.$width => ['none', $width, $fontSize, ['Automatic', 'hyphenation', 'breaks', 'supercalifragilistic', 'words.']];
            }
        }
    }

    #[DataProvider('provideAtomicInlineBoxes')]
    public function testAtomicInlineBoxesRetainTheirMinimumContentWidth(string $markup, string $selector)
    {
        $result = (new HtmlRenderer())->render('<!doctype html><style>body,p{margin:0}p{font-size:16px;line-height:16px}span{display:inline-block}</style><p>'.$markup.'</p>', new RenderingContext(96, 200));
        $span = $result->getDocument()->querySelector($selector);
        $this->assertSame(120.0, $result->getBounds($span)[0]->width);
    }

    public static function provideAtomicInlineBoxes(): iterable
    {
        yield 'inline block' => ['<span>abcdefghijklmno</span>', 'span'];
        yield 'inline control' => ['<button style="display:inline;font:inherit;width:auto;min-width:0;padding:0;border:0">abcdefghijklmno</button>', 'button'];
    }
}
