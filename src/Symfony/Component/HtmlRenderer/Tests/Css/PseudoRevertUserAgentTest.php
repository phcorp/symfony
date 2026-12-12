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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\MonospaceTextMeasurer;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

class PseudoRevertUserAgentTest extends TestCase
{
    public function testAuthorRevertRetainsTheLosingUserAgentValueAndPseudo()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:revert;padding-left:revert}p::before{content:revert;color:revert}</style><p id="one">A</p><p id="two">B</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], 'p{color:blue;padding-left:3px}p::before{content:"UA";color:green}');
        $styles = $resolver->resolve($document, 320, 240);
        foreach (['one', 'two'] as $id) {
            $element = $document->getElementById($id);
            self::assertSame('blue', $styles[$element]['color']);
            self::assertSame('3px', $styles[$element]['padding-left']);
            self::assertSame('"UA"', $resolver->getPseudoStyle($element, 'before')['content']);
            self::assertSame('green', $resolver->getPseudoStyle($element, 'before')['color']);
        }
    }

    #[DataProvider('keywords')]
    public function testPseudoKeywordsResolveAgainstTheirOwnOriginAndParent(string $keyword, ?string $content, string $color, ?string $padding)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:blue;padding-left:7px}p::before{content:'.$keyword.';color:'.$keyword.';padding-left:'.$keyword.';font-style:'.$keyword.'}</style><p id="one">A</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], 'p::before{content:"UA";color:green;padding-left:3px;font-style:italic}');
        $resolver->resolve($document, 320, 240);
        $element = $document->getElementById('one');
        $pseudo = $resolver->getPseudoStyle($element, 'before');
        self::assertSame($content, $pseudo['content'] ?? null);
        self::assertSame($color, $pseudo['color']);
        self::assertSame($padding, $pseudo['padding-left'] ?? null);
        self::assertSame('revert' === $keyword || 'revert-layer' === $keyword ? 'italic' : 'normal', $pseudo['font-style'] ?? 'normal');
        $record = $resolver->getCascadeRecord($element, 'before');
        self::assertSame($keyword, $record['cascaded']['content']);
        self::assertSame($keyword, $record['declarations']['content']['value']);
    }

    public function testRevertingShorthandKeepsIndividualUserAgentLonghands()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p::before{content:"X";border:revert;margin:revert}</style><p id="one">A</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], 'p::before{border:2px solid green;margin:1px 3px 5px 7px}');
        $resolver->resolve($document, 320, 240);
        $pseudo = $resolver->getPseudoStyle($document->getElementById('one'), 'before');
        self::assertSame('2px', $pseudo['border-left-width']);
        self::assertSame('solid', $pseudo['border-left-style']);
        self::assertSame('green', $pseudo['border-left-color']);
        self::assertSame('7px', $pseudo['margin-left']);
        self::assertSame('5px', $pseudo['margin-bottom']);
    }

    public function testAllRevertUsesTheSameOriginResetForPrincipalAndPseudo()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:red;padding-left:9px;all:revert}p::before{content:"AUTHOR";color:red;all:revert}</style><p id="one">A</p>');
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], 'p{color:blue;padding-left:3px}p::before{content:"UA";color:green}');
        $styles = $resolver->resolve($document, 320, 240);
        $element = $document->getElementById('one');
        self::assertSame('blue', $styles[$element]['color']);
        self::assertSame('3px', $styles[$element]['padding-left']);
        $pseudo = $resolver->getPseudoStyle($element, 'before');
        self::assertSame('"UA"', $pseudo['content']);
        self::assertSame('green', $pseudo['color']);
        $record = $resolver->getCascadeRecord($element, 'before');
        self::assertSame('revert', $record['cascaded']['all']);
        self::assertSame('revert', $record['declarations']['all']['value']);
    }

    #[DataProvider('quoteResets')]
    public function testExplicitContentResetDoesNotRestoreTheImplicitQuote(string $keyword, string $text)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>q{quotes:"[" "]"}q::before{content:'.$keyword.'}q::after{content:none}</style><q>X</q>');
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext(320, 240));
        $painted = '';
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                $painted .= $operation['text'];
            }
        }
        self::assertSame($text, $painted);
        self::assertSame($source, $document->saveHtml());
    }

    public function testEmptyCustomProfileRetainsTheFallbackWithoutAddingDocumentQuotes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>q{quotes:"[" "]"}</style><q>X</q>');
        $result = new HtmlRenderer()->render($document, new RenderingContext(320, 240, null, null, null, null, [], ''));
        $text = '';
        foreach ($result->getDisplayList()->getOperations() as $operation) {
            if ('text' === $operation['type']) {
                $text .= $operation['text'];
            }
        }
        self::assertSame('[X]', $text);
        $resolver = new StyleResolver(new ResourceLoader(), new FontStyle(), new MonospaceTextMeasurer(), [], '');
        $resolver->resolve($document, 320, 240);
        self::assertArrayNotHasKey('content', $resolver->getPseudoStyle($document->querySelector('q'), 'before'));
    }

    public static function quoteResets(): iterable
    {
        yield ['initial', 'X'];
        yield ['unset', 'X'];
        yield ['inherit', 'X'];
        yield ['revert', '[X'];
    }

    public static function keywords(): iterable
    {
        yield 'revert' => ['revert', '"UA"', 'green', '3px'];
        yield 'revert-layer without earlier author layer' => ['revert-layer', '"UA"', 'green', '3px'];
        yield 'initial' => ['initial', 'normal', '#000000', null];
        yield 'unset' => ['unset', 'normal', 'blue', null];
        yield 'inherit' => ['inherit', 'normal', 'blue', '7px'];
    }
}
