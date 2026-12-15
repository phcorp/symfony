<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Session;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TextTargetStateTest extends TestCase
{
    #[DataProvider('targets')]
    public function testMatchedTextOwnsTheTargetStateWithoutStealingFocus(string $fragment, string $expected, string $highlighted, int $width, int $height, int $resolution)
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><style>body,button,input{color:blue}::target-text{color:black;background-color:yellow}:target{--target-state:yes;color:red}</style><button id="go">Go</button><p id="p">before <em id="em">two</em> after</p><input id="field">', new RenderingContext($width, $height, null, null, null, null, ['resolution' => $resolution]));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $target = $document->getElementById($expected);
        $field = $document->getElementById('field');
        $session->focus($field);
        $this->assertTrue($session->navigate($fragment));
        $this->assertSame($target, $session->getTarget());
        $this->assertSame($field, $session->getFocusedElement());
        $this->assertSame('yes', $session->render()->getComputedStyle($target)['--target-state']);
        $this->assertArrayNotHasKey('--target-state', $session->render()->getComputedStyle($field));
        $operations = $session->render()->getDisplayList()->getOperations();
        $this->assertSame($highlighted, implode('', array_column(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type'] && \in_array($operation['color'], ['black', '#000000'], true)), 'text')));
        $this->assertNotEmpty(array_filter($operations, static fn (array $operation): bool => 'rectangle' === $operation['type'] && \in_array($operation['color'], ['yellow', '#ffff00'], true)));
        $this->assertFalse($session->navigate('#:~:text=absent'));
        $this->assertNull($session->getTarget());
        $this->assertArrayNotHasKey('--target-state', $session->render()->getComputedStyle($target));
        $this->assertSame($field, $session->getFocusedElement());
        $this->assertSame($source, $document->saveHtml());
    }

    public function testAnUnmatchedTextDirectiveFallsBackToTheIdAndItsFocus()
    {
        $session = (new HtmlRenderer())->createSession('<!doctype html><button id="go">Go</button><p>target</p>', new RenderingContext(390, 844));
        $go = $session->getDocument()->getElementById('go');
        $this->assertTrue($session->navigate('#go:~:text=absent'));
        $this->assertSame($go, $session->getTarget());
        $this->assertSame($go, $session->getFocusedElement());
    }

    public static function targets(): iterable
    {
        foreach (['inline text' => ['#:~:text=two', 'em', 'two'], 'text over id' => ['#go:~:text=two', 'em', 'two'], 'cross-inline range' => ['#go:~:text=two,after', 'p', 'two after'], 'text over missing id' => ['#missing:~:text=two,after', 'p', 'two after'], 'focusable text' => ['#field:~:text=Go', 'go', 'Go']] as $name => [$fragment, $expected, $highlighted]) {
            foreach (['mobile' => [390, 844], 'tablet' => [768, 1024], 'desktop' => [1440, 900]] as $viewport => [$width, $height]) {
                foreach ([1, 2] as $resolution) {
                    yield $name.' '.$viewport.' @'.$resolution => [$fragment, $expected, $highlighted, $width, $height, $resolution];
                }
            }
        }
    }
}
