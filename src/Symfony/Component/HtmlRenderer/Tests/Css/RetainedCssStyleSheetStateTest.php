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
        self::assertSame('700', $resolver->getPseudoStyle($select, 'selected')['font-weight']);
        self::assertArrayNotHasKey('text-decoration-line', $resolver->getPseudoStyle($select, 'selected'));
        self::assertSame('red', $styles[$select]['color']);
        self::assertSame('red', $resolver->getPseudoStyle($select, 'description')['color']);
        self::assertSame([], $resolver->getPseudoStyle($select, 'scroll-info'));
        self::assertSame('bold', $resolver->getCascadeRecord($select, 'selected')['cascaded']['font-weight']);
        $resolver->resolve($document, 640, 384, [[$select, ['focus']]]);
        $focused = $resolver->getPseudoStyle($select, 'selected');
        self::assertArrayHasKey('text-decoration-line', $focused);
        self::assertSame('underline', $focused['text-decoration-line']);
        self::assertSame($select, $document->querySelector('select'));
        self::assertSame($source, $document->saveHtml());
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
        self::assertSame('red', $leftStyle['color']);
        self::assertNotSame('blue', $before->getComputedStyle($right)['color']);
        $session->focus($field);
        $focused = $session->render();
        self::assertSame('blue', $focused->getComputedStyle($right)['color']);
        self::assertSame('blue', $focused->getComputedStyle($text)['color']);
        self::assertSame($leftStyle, $focused->getComputedStyle($left));
        self::assertSame($field, $session->getFocusedElement());
        $paint = array_values(array_filter($focused->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && 'b' === $operation['text']));
        self::assertCount(1, $paint);
        self::assertSame('blue', $paint[0]['color']);
        $session->focus(null);
        $restored = $session->render();
        self::assertSame($before->getComputedStyle($text), $restored->getComputedStyle($text));
        self::assertSame($leftStyle, $restored->getComputedStyle($left));
        self::assertSame($left, $document->getElementById('left'));
        self::assertSame($text, $document->getElementById('right-text'));
        self::assertSame($source, $document->saveHtml());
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
        self::assertSame('red', $style['color']);
        self::assertSame($first, $session->render());
        $originalPaint = $first->getDisplayList()->getOperations();
        self::assertContains('b', array_column($originalPaint, 'text'));
        $other->textContent = 'c';
        $changed = $session->render();
        self::assertNotSame($first, $changed);
        self::assertSame($style, $changed->getComputedStyle($styled));
        self::assertSame($styled, $document->getElementById('styled'));
        self::assertSame($other, $document->getElementById('other'));
        self::assertSame('c', $other->textContent);
        self::assertContains('c', array_column($changed->getDisplayList()->getOperations(), 'text'));
        self::assertNotContains('b', array_column($changed->getDisplayList()->getOperations(), 'text'));
        self::assertSame($originalPaint, $first->getDisplayList()->getOperations());
        self::assertSame($changed, $session->render());
    }
}
