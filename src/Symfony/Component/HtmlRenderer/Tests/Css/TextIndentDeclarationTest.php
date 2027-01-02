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
use Symfony\Component\HtmlRenderer\Css\CssParser;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class TextIndentDeclarationTest extends TestCase
{
    public function testFlagsShareTheSupportedDeclarationGrammar()
    {
        $parser = new CssParser();
        foreach (['2ch', '-2ch', '40%', '2ch hanging', 'each-line 2ch hanging', 'calc(20% + 1px) each-line', 'inherit', 'initial', 'unset', 'revert', 'var(--indent)'] as $value) {
            $this->assertTrue($parser->supports('(text-indent:'.$value.')'), $value);
        }
        foreach (['2ch 3ch', 'hanging', '2ch hanging hanging', '2ch each-line each-line', '2ch nope'] as $value) {
            $this->assertFalse($parser->supports('(text-indent:'.$value.')'), $value);
            $result = new HtmlRenderer()->render('<p style="text-indent:2px;text-indent:'.$value.'">X</p>', new RenderingContext(160, 160));
            $this->assertSame('2px', $result->getComputedStyle($result->getDocument()->querySelector('p'))['text-indent']);
        }
    }

    public function testVariablesInheritanceAndCssWideValuesKeepTheFlaggedLength()
    {
        $result = new HtmlRenderer()->render(
            '<!doctype html><style>html,body{margin:0}div{font-size:20px;text-indent:1em hanging}'
            .'p{font-size:10px}#inherited{text-indent:inherit}'
            .'#variable{--indent:2em each-line;text-indent:var(--indent)}#initial{text-indent:initial}'
            .'#unset{text-indent:unset}</style><div><p id="inherited">X</p><p id="variable">X</p>'
            .'<p id="initial">X</p><p id="unset">X</p></div>',
            new RenderingContext(160, 160),
        );
        $document = $result->getDocument();
        $this->assertSame('20px hanging', $result->getComputedStyle($document->querySelector('#inherited'))['text-indent']);
        $this->assertSame('2em each-line', $result->getComputedStyle($document->querySelector('#variable'))['text-indent']);
        $this->assertSame(20.0, array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']))[1]['x']);
        $this->assertArrayNotHasKey('text-indent', $result->getComputedStyle($document->querySelector('#initial')));
        $this->assertSame(0.0, array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']))[2]['x']);
        $this->assertSame('20px hanging', $result->getComputedStyle($document->querySelector('#unset'))['text-indent']);
    }
}
