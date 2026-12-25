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
use Symfony\Component\HtmlRenderer\Css\Declaration;
use Symfony\Component\HtmlRenderer\Css\DeclarationExpander;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class MaskDeclarationTest extends TestCase
{
    public function testMaskShorthandHasItsOwnDefaultsAndKeepsDeclarationProvenance()
    {
        $declarations = DeclarationExpander::expand(new Declaration('mask', 'url(icon.svg) no-repeat', true, 'https://example.test/css/main.css'));
        $values = array_column($declarations, 'value', 'property');
        $this->assertSame('url(icon.svg)', $values['mask-image'] ?? null);
        $this->assertSame('no-repeat', $values['mask-repeat'] ?? null);
        $this->assertSame('auto', $values['mask-size'] ?? null);
        $this->assertSame('0% 0%', $values['mask-position'] ?? null);
        $this->assertSame('border-box', $values['mask-origin'] ?? null);
        $this->assertSame('border-box', $values['mask-clip'] ?? null);
        $this->assertSame('match-source', $values['mask-mode'] ?? null);
        foreach ($declarations as $declaration) {
            $this->assertTrue($declaration->important);
        }
    }

    public function testAliasesCompeteInTheSameCascadeAndNoneResetsShorthand()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#a{mask-image:url(a.svg);-webkit-mask-image:url(b.svg)}#b{-webkit-mask:url(a.svg) no-repeat;mask:none}#c{mask:none;-webkit-mask:url(b.svg) no-repeat}</style><div id="a"></div><div id="b"></div><div id="c"></div>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 100, 100);
        $this->assertSame('url(b.svg)', $styles[$document->getElementById('a')]['mask-image'] ?? null);
        $this->assertSame('none', $styles[$document->getElementById('b')]['mask-image'] ?? null);
        $this->assertSame('repeat', $styles[$document->getElementById('b')]['mask-repeat'] ?? null);
        $this->assertSame('url(b.svg)', $styles[$document->getElementById('c')]['mask-image'] ?? null);
        $this->assertSame('no-repeat', $styles[$document->getElementById('c')]['mask-repeat'] ?? null);
        $this->assertSame('-webkit-mask-image', $resolver->getCascadeRecord($document->getElementById('a'))['declarations']['mask-image']['source'] ?? null);
    }

    public function testCssWideMaskValuesResetOrInheritEveryUsedLonghand()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>main{mask:url(icon.svg) no-repeat}#a{mask:inherit}#b{mask:initial}</style><main><div id="a"></div><div id="b"></div></main>');
        $styles = (new StyleResolver())->resolve($document, 100, 100);
        $this->assertSame('url(icon.svg)', $styles[$document->getElementById('a')]['mask-image'] ?? null);
        $this->assertSame('no-repeat', $styles[$document->getElementById('a')]['mask-repeat'] ?? null);
        $this->assertArrayNotHasKey('mask-image', $styles[$document->getElementById('b')]);
    }
}
