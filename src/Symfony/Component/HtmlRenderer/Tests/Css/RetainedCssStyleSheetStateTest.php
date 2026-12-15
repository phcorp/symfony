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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class RetainedCssStyleSheetStateTest extends TestCase
{
    public function testOriginalNamedPseudoValuesRemainInspectableWithoutAWidgetProjection()
    {
        $css = '.menu { color: red } select::selected { font-weight: bold } .menu::selected:focus { text-decoration: underline } select::description { color: inherit }';
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>'.$css.'</style><select class="menu"></select>');
        $select = $document->querySelector('select');
        $source = $document->saveHtml();
        $resolver = new StyleResolver();
        $styles = $resolver->resolve($document, 640, 384);
        $this->assertSame('700', $resolver->getPseudoStyle($select, 'selected')['font-weight']);
        $this->assertArrayNotHasKey('text-decoration-line', $resolver->getPseudoStyle($select, 'selected'));
        $this->assertSame('red', $styles[$select]['color']);
        $this->assertSame('red', $resolver->getPseudoStyle($select, 'description')['color']);
        $this->assertSame([], $resolver->getPseudoStyle($select, 'scroll-info'));
        $this->assertSame('bold', $resolver->getCascadeRecord($select, 'selected')['cascaded']['font-weight']);
        $resolver->resolve($document, 640, 384, [[$select, ['focus']]]);
        $focused = $resolver->getPseudoStyle($select, 'selected');
        $this->assertArrayHasKey('text-decoration-line', $focused);
        $this->assertSame('underline', $focused['text-decoration-line']);
        $this->assertSame($select, $document->querySelector('select'));
        $this->assertSame($source, $document->saveHtml());
    }

    public function testFocusChangesTheRightInheritedColorWithoutChangingTheLeftStyle()
    {
        $css = '.left { color: red } .right:focus-within { color: blue }';
        $session = (new HtmlRenderer())->createSession('<style>'.$css.'</style><tui-root><div class="left"><tui-text id="left">a</tui-text></div><div class="right" id="right"><tui-text id="right-text">b</tui-text><input id="field"></div></tui-root>', new RenderingContext(640, 384));
        $document = $session->getDocument();
        $source = $document->saveHtml();
        $left = $document->getElementById('left');
        $right = $document->getElementById('right');
        $text = $document->getElementById('right-text');
        $field = $document->getElementById('field');
        $before = $session->render();
        $leftStyle = $before->getComputedStyle($left);
        $this->assertSame('red', $leftStyle['color']);
        $this->assertNotSame('blue', $before->getComputedStyle($right)['color']);
        $session->focus($field);
        $focused = $session->render();
        $this->assertSame('blue', $focused->getComputedStyle($right)['color']);
        $this->assertSame('blue', $focused->getComputedStyle($text)['color']);
        $this->assertSame($leftStyle, $focused->getComputedStyle($left));
        $this->assertSame($field, $session->getFocusedElement());
        $paint = array_values(array_filter($focused->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'b' === $operation['text']));
        $this->assertCount(1, $paint);
        $this->assertSame('#0000ff', $paint[0]['color']);
        $session->focus(null);
        $restored = $session->render();
        $this->assertSame($before->getComputedStyle($text), $restored->getComputedStyle($text));
        $this->assertSame($leftStyle, $restored->getComputedStyle($left));
        $this->assertSame($left, $document->getElementById('left'));
        $this->assertSame($text, $document->getElementById('right-text'));
        $this->assertSame($source, $document->saveHtml());
    }

    public function testUnrelatedNativeTextMutationKeepsTheStyledOwnerAndRefreshesPaint()
    {
        $css = '.x { color: red }';
        $session = (new HtmlRenderer())->createSession('<style>'.$css.'</style><tui-root><tui-text id="styled" class="x">a</tui-text><tui-text id="other">b</tui-text></tui-root>', new RenderingContext(640, 384));
        $document = $session->getDocument();
        $styled = $document->getElementById('styled');
        $other = $document->getElementById('other');
        $first = $session->render();
        $style = $first->getComputedStyle($styled);
        $this->assertSame('red', $style['color']);
        $this->assertSame($first, $session->render());
        $originalPaint = $first->getDisplayList()->getOperations();
        $this->assertContains('b', array_column($originalPaint, 'text'));
        $other->textContent = 'c';
        $changed = $session->render();
        $this->assertNotSame($first, $changed);
        $this->assertSame($style, $changed->getComputedStyle($styled));
        $this->assertSame($styled, $document->getElementById('styled'));
        $this->assertSame($other, $document->getElementById('other'));
        $this->assertSame('c', $other->textContent);
        $this->assertContains('c', array_column($changed->getDisplayList()->getOperations(), 'text'));
        $this->assertNotContains('b', array_column($changed->getDisplayList()->getOperations(), 'text'));
        $this->assertSame($originalPaint, $first->getDisplayList()->getOperations());
        $this->assertSame($changed, $session->render());
    }
}
