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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class SharedCascadeTest extends TestCase
{
    public function testElementsMatchingTheSameRulesKeepTheirOwnPresentationalHints()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>p{color:red}</style><p id="a">a</p><p id="b" align="center">b</p><p id="c">c</p><p id="d" align="right">d</p>');
        $result = (new HtmlRenderer())->render($document, new RenderingContext(200, 100));

        $alignments = \array_map(static fn (string $id): ?string => $result->getComputedStyle($document->getElementById($id))['text-align'] ?? null, ['a', 'b', 'c', 'd']);

        $this->assertSame([null, '-webkit-center', null, '-webkit-right'], $alignments);
        $this->assertSame(['red', 'red', 'red', 'red'], \array_map(static fn (string $id): string => $result->getComputedStyle($document->getElementById($id))['color'], ['a', 'b', 'c', 'd']));
    }

    public function testAnEditedRuleIsAppliedAgainInTheNextFrame()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style id="sheet">p{color:red}</style><p id="a">a</p><p id="b">b</p>');
        $session = (new HtmlRenderer())->createSession($document, new RenderingContext(200, 100));
        $this->assertSame('red', $session->render()->getComputedStyle($document->getElementById('a'))['color']);

        $document->getElementById('sheet')->textContent = 'p{color:blue}';
        $session->invalidate();
        $result = $session->render();

        $this->assertSame(['blue', 'blue'], [$result->getComputedStyle($document->getElementById('a'))['color'], $result->getComputedStyle($document->getElementById('b'))['color']]);
    }
}
