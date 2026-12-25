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
use Symfony\Component\HtmlRenderer\Css\StyleResolver;

final class RetainedStyleSheetCascadeTest extends TestCase
{
    public function testSpecificityWins()
    {
        $document = $this->tree('#a { color: red } tui-text { color: blue } .x { color: green }', 'a');
        $styles = (new StyleResolver())->resolve($document, 80, 24);
        $this->assertSame('red', $styles[$document->getElementById('a')]['color']);
    }

    public function testLaterRuleWinsAtEqualSpecificity()
    {
        $document = $this->tree('.x { color: red } .x { color: blue }');
        $styles = (new StyleResolver())->resolve($document, 80, 24);
        $this->assertSame('blue', $styles[$document->querySelector('tui-text')]['color']);
    }

    public function testLaterSourceWins()
    {
        $document = $this->tree('.x { color: red }');
        $source = $document->createElement('style');
        $source->textContent = '.x { color: blue }';
        $document->head->appendChild($source);
        $styles = (new StyleResolver())->resolve($document, 80, 24);
        $this->assertSame('blue', $styles[$document->querySelector('tui-text')]['color']);
    }

    public function testImportantBeatsSpecificity()
    {
        $document = $this->tree('.x { color: red !important } #a { color: blue }', 'a');
        $styles = (new StyleResolver())->resolve($document, 80, 24);
        $this->assertSame('red', $styles[$document->getElementById('a')]['color']);
    }

    public function testInlineStyle()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>#a { color: red; font-weight: bold } .x { font-style: italic !important }</style><tui-root><p id="a" class="x" style="color: blue; font-style: normal">a</p></tui-root>');
        $target = $document->getElementById('a');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 80, 24);
        $this->assertSame('blue', $styles[$target]['color']);
        $this->assertSame('bold', $resolver->getCascadeRecord($target)['cascaded']['font-weight']);
        $this->assertSame('700', $styles[$target]['font-weight']);
        $this->assertSame('italic', $styles[$target]['font-style']);
        $target->setAttribute('style', 'font-style: normal !important');
        $styles = $resolver->resolve($document, 80, 24);
        $this->assertSame('normal', $styles[$target]['font-style']);
        $this->assertTrue($resolver->getCascadeRecord($target)['declarations']['font-style']['important']);
    }

    public function testCustomPropertyOverriddenInASubtree()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>:root { --c: red } .box { --c: blue } tui-text { color: var(--c) }</style><tui-root><div class="box"><tui-text id="inner">x</tui-text></div><tui-text id="outer">y</tui-text></tui-root>');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 80, 24);
        $this->assertSame('blue', $styles[$document->getElementById('inner')]['color']);
        $this->assertSame('red', $styles[$document->getElementById('outer')]['color']);
        $this->assertSame('var(--c)', $resolver->getCascadeRecord($document->getElementById('inner'))['declarations']['color']['source-value']);
    }

    public function testUndefinedVarDropsTheDeclaration()
    {
        $document = $this->tree('.x { color: var(--nope); font-weight: bold }');
        $target = $document->querySelector('tui-text');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 80, 24);
        $record = $resolver->getCascadeRecord($target);
        $this->assertSame('#000000', $styles[$target]['color']);
        $this->assertFalse($record['declarations']['color']['valid']);
        $this->assertSame('var(--nope)', $record['declarations']['color']['source-value']);
        $this->assertSame('bold', $record['cascaded']['font-weight']);
        $this->assertSame('700', $styles[$target]['font-weight']);
    }

    public function testNoMatchNoStyle()
    {
        $document = $this->tree('p { color: red }');
        $target = $document->querySelector('tui-text');
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 80, 24);
        $this->assertSame([], $resolver->getCascadeRecord($target)['declarations']);
        $this->assertSame('#000000', $styles[$target]['color']);
    }

    private function tree(string $css, ?string $id = null): \Dom\HTMLDocument
    {
        return \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><tui-root><tui-text class="x"'.(null === $id ? '' : ' id="'.$id.'"').'>a</tui-text></tui-root>');
    }
}
