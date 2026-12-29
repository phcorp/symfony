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

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Html\TreeScope;

final class TreeScopeIdTest extends TestCase
{
    public function testReplacingAnIdFindsTheNewNativeElement()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="slot"><input id="same"></div>');
        $old = $document->getElementById('same');
        $document->getElementById('slot')->innerHTML = '<input id="same" value="new">';
        $new = $document->querySelector('#same');
        $this->assertNotSame($old, $new);
        $this->assertSame($new, TreeScope::getElementById($document, 'same'));
        $this->assertSame($new, TreeScope::getElementById($new, 'same'));
    }

    public function testLookupRetainsNativeOrderAndLiteralIdMatching()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><div id="slot"><i id="same"></i></div>');
        $old = $document->getElementById('same');
        $slot = $document->getElementById('slot');
        $slot->innerHTML = '<b id="same"></b><em id="same"></em><span></span>';
        $literal = $slot->querySelector('span');
        $literal->setAttribute('id', 'x"[]#');
        $this->assertSame($slot->querySelector('b'), TreeScope::getElementById($document, 'same'));
        $this->assertSame($literal, TreeScope::getElementById($document, 'x"[]#'));
        $this->assertNull(TreeScope::getElementById($document, 'missing'));
        $this->assertNull(TreeScope::getElementById($document, ''));
        $this->assertSame('i', $old->localName);
    }

    public function testDocumentAndFragmentLookupsDoNotCrossNativeTreeScopes()
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><p id="same">outer</p>');
        $fragment = $document->createDocumentFragment();
        $inner = $document->createElement('b');
        $inner->setAttribute('id', 'same');
        $fragment->appendChild($inner);
        $this->assertSame($inner, TreeScope::getElementById($inner, 'same'));
        $this->assertSame($document->querySelector('p'), TreeScope::getElementById($document, 'same'));
        $this->assertNull(TreeScope::getElementById($inner, 'outer'));
        $inner->setAttribute('id', 'fragment-only');
        $this->assertSame($inner, TreeScope::getElementById($fragment, 'fragment-only'));
        $this->assertNull(TreeScope::getElementById($document, 'fragment-only'));
    }
}
