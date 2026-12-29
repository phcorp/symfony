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
use Symfony\Component\HtmlRenderer\Css\ParsedStylesheet;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

class ParsedStylesheetMediaTest extends TestCase
{
    public function testParsedStylesheetMediaQueriesEvaluateAtEachViewport()
    {
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p>Target</p>');
        $stylesheet = new ParsedStylesheet(new CssParser()->parse('p{color:blue}@media(min-width:40px){p{color:red}}'));
        $resolver = new StyleResolver();
        $narrow = $resolver->resolve($document, 20, 24, [], null, 0, null, $stylesheet);
        $wide = $resolver->resolve($document, 80, 24, [], null, 0, null, $stylesheet);
        $this->assertSame('blue', $narrow[$document->querySelector('p')]['color']);
        $this->assertSame('red', $wide[$document->querySelector('p')]['color']);
    }
}
