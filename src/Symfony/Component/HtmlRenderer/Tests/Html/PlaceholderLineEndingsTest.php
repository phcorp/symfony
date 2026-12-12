<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Html;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class PlaceholderLineEndingsTest extends TestCase
{
    #[DataProvider('provideLineEndings')]
    public function testInputHintStripsOnlyLineEndingsAtThePaintBoundary(string $separator)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><input>', new RenderingContext(400, 200));
        $input = $session->getDocument()->querySelector('input');
        $raw = 'Search'.$separator.'files';
        $input->setAttribute('placeholder', $raw);
        $source = $session->getDocument()->saveHtml();
        self::assertSame([0, 0], $session->getTextSelection($input));
        $texts = array_values(array_map(static fn (array $operation): string => $operation['text'], array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'])));
        self::assertSame(['Searchfiles'], $texts);
        self::assertSame($raw, $input->getAttribute('placeholder'));
        self::assertSame($source, $session->getDocument()->saveHtml());
        self::assertSame('', $session->getValue($input));
        self::assertSame([0, 0], $session->getTextSelection($input));
    }

    public function testTextareaKeepsItsMultilineHint()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><textarea style="width:200px;height:60px" placeholder="Search'."\n".'files"></textarea>', new RenderingContext(400, 200));
        $textarea = $session->getDocument()->querySelector('textarea');
        $texts = array_values(array_map(static fn (array $operation): string => $operation['text'], array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'])));
        self::assertSame(['Search', 'files'], $texts);
        self::assertSame("Search\nfiles", $textarea->getAttribute('placeholder'));
        self::assertSame('', $session->getValue($textarea));
    }

    public function testEmptyAttributeStillMatchesPlaceholderShownUntilItIsRemoved()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>input:placeholder-shown{color:red}input:not(:placeholder-shown){color:blue}</style><input placeholder="">', new RenderingContext(400, 200));
        $input = $session->getDocument()->querySelector('input');
        self::assertSame('red', $session->render()->getComputedStyle($input)['color']);
        $session->setValue($input, 'a');
        self::assertSame('blue', $session->render()->getComputedStyle($input)['color']);
        $session->setValue($input, '');
        self::assertSame('red', $session->render()->getComputedStyle($input)['color']);
        $input->removeAttribute('placeholder');
        self::assertSame('blue', $session->render()->getComputedStyle($input)['color']);
    }

    public function testPaintingDoesNotChangeRawSourceOrAuthoredAttrContent()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>input::after{content:attr(placeholder)}</style><input placeholder="Search'."\n".'files">', new RenderingContext(400, 200));
        $input = $session->getDocument()->querySelector('input');
        $resolver = new StyleResolver();
        $resolver->resolve($session->getDocument(), 400, 200);
        $before = $resolver->getPseudoStyle($input, 'after')['content'];
        $session->render();
        $resolver->resolve($session->getDocument(), 400, 200);
        self::assertSame($before, $resolver->getPseudoStyle($input, 'after')['content']);
        self::assertSame("Search\nfiles", $input->getAttribute('placeholder'));
    }

    #[DataProvider('provideTextFallbackTypes')]
    public function testUnknownInputTypesUseTextPlaceholders(string $type)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>input:placeholder-shown{color:red}</style><input type="'.$type.'" placeholder="Name">', new RenderingContext(400, 200));
        $input = $session->getDocument()->querySelector('input');
        $result = $session->render();
        self::assertSame('red', $result->getComputedStyle($input)['color']);
        $texts = array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text');
        self::assertContains('Name', $texts);
        $session->setValue($input, 'Alice');
        self::assertSame('#000000', $session->render()->getComputedStyle($input)['color']);
        $session->setValue($input, '');
        self::assertSame('red', $session->render()->getComputedStyle($input)['color']);
    }

    public static function provideTextFallbackTypes(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown' => ['unknown'];
        yield 'whitespace' => [' text '];
    }

    public static function provideLineEndings(): iterable
    {
        yield 'LF' => ["\n"];
        yield 'CR' => ["\r"];
        yield 'CRLF' => ["\r\n"];
    }
}
