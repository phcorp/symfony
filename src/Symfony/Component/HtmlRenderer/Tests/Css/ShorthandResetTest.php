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
use Symfony\Component\HtmlRenderer\Animation\Animation;
use Symfony\Component\HtmlRenderer\Animation\Transition;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class ShorthandResetTest extends TestCase
{
    public function testTransitionShorthandOverridesAnEarlierLonghandAndALaterOneOverridesIt()
    {
        $styles = $this->styles('#a{transition-duration:5s;transition:opacity 1s}#b{transition:opacity 1s;transition-duration:5s}#c{--t:opacity 1s;transition-duration:5s;transition:var(--t)}');
        $this->assertSame(1.0, Transition::fromDeclarations($styles['a'])?->properties['opacity'][0]);
        $this->assertSame(5.0, Transition::fromDeclarations($styles['b'])?->properties['opacity'][0]);
        $this->assertSame(1.0, Transition::fromDeclarations($styles['c'])?->properties['opacity'][0]);
    }

    public function testAnimationShorthandOverridesAnEarlierLonghand()
    {
        $styles = $this->styles('@keyframes k{to{opacity:0}}#a{animation-duration:5s;animation:k 1s}#b{animation:k 1s;animation-duration:5s}');
        $this->assertSame(1.0, Animation::fromDeclarations($styles['a'])?->duration);
        $this->assertSame(5.0, Animation::fromDeclarations($styles['b'])?->duration);
    }

    public function testAnimationShorthandResetsAnEarlierRange()
    {
        $styles = $this->styles('#a{animation-range:entry 20% exit 80%;animation:k linear view()}#b{animation:k linear view();animation-range:entry 20% exit 80%}');
        $this->assertArrayNotHasKey('animation-range', $styles['a']);
        $this->assertSame('entry 20% exit 80%', $styles['b']['animation-range'] ?? null);
    }

    public function testContainerShorthandOverridesEarlierLonghands()
    {
        $styles = $this->styles('#a{container-type:size;container-name:x;container:y / inline-size}#b{container:y / inline-size;container-type:size}');
        $this->assertArrayNotHasKey('container-type', $styles['a']);
        $this->assertArrayNotHasKey('container-name', $styles['a']);
        $this->assertSame('y / inline-size', $styles['a']['container'] ?? null);
        $this->assertSame('size', $styles['b']['container-type'] ?? null);
    }

    public function testInheritedShorthandInheritsTheLonghands()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>main{transition:opacity 1s}#a{transition-duration:5s;transition:inherit}</style><main><div id="a"></div></main>');
        $styles = (new StyleResolver())->resolve($document, 100, 100);
        $this->assertSame(1.0, Transition::fromDeclarations($styles[$document->getElementById('a')])?->properties['opacity'][0]);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function styles(string $css): array
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><div id="a"></div><div id="b"></div><div id="c"></div>');
        $styles = (new StyleResolver())->resolve($document, 100, 100);

        return \array_map(static fn (string $id): array => $styles[$document->getElementById($id)], ['a' => 'a', 'b' => 'b', 'c' => 'c']);
    }
}
