<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class RetainedCascadeOriginDocumentTest extends TestCase
{
    public function testInheritedOriginsRespectExplicitResetsNumericLineHeightAndPseudoOverrides()
    {
        $view = new HtmlBuilder()->build(
            '<!doctype html><style>section{color:red;font-weight:700;font-style:italic;line-height:1.5}'
            .'#override{font-weight:normal}#override::before{content:"before";font-weight:inherit;color:inherit}'
            .'#absolute{line-height:inherit}#length{font-size:20px}</style><section dir="rtl">'
            .'<p id="unitless">inherited</p><p id="override">normal</p><div id="absolute">'
            .'<p id="length">length</p></div><p id="zero" style="line-height:0">zero</p>'
            .'<p id="reset" style="line-height:initial;font-weight:initial">reset</p></section>'
            .'<p id="ambient">ambient</p>',
        );
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $result = $view->getSession()->render();
        $resolver = new StyleResolver();
        $resolver->resolve($document, 640, 480);
        $this->assertSame('1.5', $resolver->getCascadeRecord($document->querySelector('section'))['cascaded']['line-height']);
        $this->assertSame('24px', $result->getComputedStyle($view->getById('unitless'))['line-height']);
        $this->assertSame('30px', $result->getComputedStyle($view->getById('length'))['line-height']);
        $this->assertSame('0', $resolver->getCascadeRecord($view->getById('zero'))['cascaded']['line-height']);
        $this->assertSame('0px', $result->getComputedStyle($view->getById('zero'))['line-height']);
        $this->assertSame('initial', $resolver->getCascadeRecord($view->getById('reset'))['cascaded']['line-height']);
        $this->assertSame($result->getComputedStyle($view->getById('ambient'))['line-height'], $result->getComputedStyle($view->getById('reset'))['line-height']);
        $this->assertSame('rtl', $result->getComputedStyle($view->getById('unitless'))['direction']);
        $this->assertSame('700', $result->getComputedStyle($view->getById('unitless'))['font-weight']);
        $this->assertSame('400', $result->getComputedStyle($view->getById('override'))['font-weight']);
        $this->assertSame('400', $result->getComputedStyle($view->getById('reset'))['font-weight']);
        $this->assertSame('italic', $result->getComputedStyle($view->getById('override'))['font-style']);
        $this->assertSame('400', $resolver->getPseudoStyle($view->getById('override'), 'before')['font-weight']);
        $this->assertArrayNotHasKey('color', $resolver->getCascadeRecord($view->getById('ambient'))['declarations']);
        $this->assertArrayNotHasKey('font-weight', $resolver->getCascadeRecord($view->getById('ambient'))['declarations']);
        $this->assertSame($source, $document->saveHtml());
    }
}
