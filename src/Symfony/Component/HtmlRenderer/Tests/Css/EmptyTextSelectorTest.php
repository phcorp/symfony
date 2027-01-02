<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class EmptyTextSelectorTest extends TestCase
{
    #[DataProvider('provideChildren')]
    public function testEmptySelectorsIgnoreOnlyZeroLengthTextWithoutMutatingSource(string $kind, bool $empty)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p:empty{color:red}p:not(:empty){color:blue}p:empty::before{content:"empty"}p:not(:empty)::before{content:"occupied"}</style><p></p>');
        $paragraph = $document->querySelector('p');
        $child = match ($kind) {
            'space' => $document->createTextNode(' '),
            'text' => $document->createTextNode('x'),
            'comment' => $document->createComment('comment'),
            'element' => $document->createElement('i'),
            default => $document->createTextNode(''),
        };
        $paragraph->appendChild($child);
        if ('two-empty-text' === $kind) {
            $paragraph->appendChild($document->createTextNode(''));
        }
        if ('empty-text-comment' === $kind) {
            $paragraph->appendChild($document->createComment('comment'));
        }
        $source = $document->saveHtml();
        $count = $paragraph->childNodes->length;
        $result = new HtmlRenderer()->render($document, new RenderingContext(400, 300));
        $this->assertSame($empty ? 'red' : 'blue', $result->getComputedStyle($paragraph)['color']);
        $this->assertContains($empty ? 'empty' : 'occupied', array_column($result->getDisplayList()->getOperations(), 'text'));
        $this->assertSame($source, $document->saveHtml());
        $this->assertSame($child, $paragraph->firstChild);
        $this->assertSame($count, $paragraph->childNodes->length);
    }

    public static function provideChildren(): iterable
    {
        yield 'zero-length text' => ['empty-text', true];
        yield 'adjacent zero-length text' => ['two-empty-text', true];
        yield 'whitespace text' => ['space', false];
        yield 'nonempty text' => ['text', false];
        yield 'comment' => ['comment', true];
        yield 'element' => ['element', false];
        yield 'zero-length text with comment' => ['empty-text-comment', true];
    }
}
