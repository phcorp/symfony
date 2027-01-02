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
use Symfony\Component\HtmlRenderer\Css\Conditional;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\HtmlRenderer\Exception\InvalidArgumentException;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ConditionalTest extends TestCase
{
    #[DataProvider('provideValues')]
    public function testResolve(string $value, string $expected)
    {
        // media(wide) and style(dark) pass, the other tests fail
        $test = static fn (string $name, string $argument) => \in_array($name.':'.$argument, ['media:wide', 'style:dark', 'supports:display: grid'], true);
        $this->assertSame($expected, Conditional::resolve($value, $test));
    }

    public static function provideValues(): iterable
    {
        yield 'no if' => ['1ch solid', '1ch solid'];
        yield 'first branch' => ['if(media(wide): 2ch; else: 1ch)', '2ch'];
        yield 'else' => ['if(media(narrow): 2ch; else: 1ch)', '1ch'];
        yield 'later branch' => ['if(media(narrow): a; style(dark): b; else: c)', 'b'];
        yield 'not' => ['if(not media(narrow): a; else: b)', 'a'];
        yield 'and' => ['if(media(wide) and style(dark): a; else: b)', 'a'];
        yield 'and failing' => ['if(media(wide) and style(light): a; else: b)', 'b'];
        yield 'or' => ['if(media(narrow) or style(dark): a; else: b)', 'a'];
        yield 'parentheses' => ['if((media(narrow) or style(dark)) and not media(narrow): a; else: b)', 'a'];
        yield 'supports with a declaration' => ['if(supports(display: grid): grid; else: flex)', 'grid'];
        yield 'unknown test is false' => ['if(foo(bar): a; else: b)', 'b'];
        yield 'empty value' => ['if(media(wide): ; else: b)', ''];
        yield 'in a value' => ['1px if(style(dark): solid; else: dashed) red', '1px solid red'];
        yield 'nested in the value' => ['if(media(wide): if(style(light): a; else: b); else: c)', 'b'];
        yield 'twice' => ['if(media(wide): a; else: b) if(media(narrow): c; else: d)', 'a d'];
        yield 'not a word ending' => ['notif(x)', 'notif(x)'];
        yield 'in a string' => ['"if(ready)" if(media(wide): a; else: b) \'if(x)\'', '"if(ready)" a \'if(x)\''];
    }

    public function testNoBranchPassingIsInvalid()
    {
        $this->expectException(InvalidArgumentException::class);
        Conditional::resolve('if(media(narrow): a)', static fn () => false);
    }

    public function testInStyleSheets()
    {
        $session = (new HtmlRenderer())->createSession(<<<'HTML'
            <style>
              .card { --variant: primary; padding-left: if(media(width < 50px): 1ch; else: 4ch) }
              .card p { color: if(style(--variant: primary): blue; else: gray); background: if(supports(color: oklch(0.5 0.1 200)): green; else: red) }
              .card .other { color: if(style(--variant: secondary): red) }
              div { color: yellow }
            </style>
            <div class="card" id="card"><p id="p">a</p><div><p class="other" id="other">b</p></div></div>
            HTML, new RenderingContext(80, 384));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $card = $document->getElementById('card');
        $paragraph = $document->getElementById('p');
        $other = $document->getElementById('other');
        $resolver = new StyleResolver();
        $resolver->resolve($document, 80, 384);
        $this->assertSame('if(style(--variant: secondary): red)', $resolver->getCascadeRecord($other)['cascaded']['color']);
        $this->assertFalse($resolver->getCascadeRecord($other)['declarations']['color']['valid']);
        $result = $session->render();
        $this->assertSame('4ch', $result->getComputedStyle($card)['padding-left']);
        $this->assertSame('blue', $result->getComputedStyle($paragraph)['color']);
        $this->assertSame('green', $result->getComputedStyle($paragraph)['background-color']);
        $this->assertSame('yellow', $result->getComputedStyle($other)['color']);
        $this->assertSame(32.0, $result->getBounds($paragraph)[0]->x - $result->getBounds($card)[0]->x);
        $session->setContext(new RenderingContext(40, 384));
        $result = $session->render();
        $this->assertSame('1ch', $result->getComputedStyle($card)['padding-left']);
        $this->assertSame(8.0, $result->getBounds($paragraph)[0]->x - $result->getBounds($card)[0]->x);
        $this->assertSame($source, $document->saveHtml());
    }
}
