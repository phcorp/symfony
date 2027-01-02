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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\RenderingResult;

final class CssWideKeywordsTest extends TestCase
{
    public function testUnsetInheritsAnInheritedProperty()
    {
        $view = $this->build('div { color: #ff0000; padding: 0 2ch } p { color: #00ff00; padding: 1 } p.unset { color: unset; padding: unset }', '<div><p id="p" class="unset">text</p></div>');
        $sheet = $view;
        $this->assertSame('#ff0000', $view->getComputedStyle($view->getDocument()->getElementById('p'))['color'] ?? null, 'unset on an inherited property: the parent value.');
        $style = $view->getComputedStyle($view->getDocument()->getElementById('p'));
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $this->assertArrayNotHasKey('padding-'.$side, $style);
        }
    }

    public function testRevertGoesBackToTheUserAgentValue()
    {
        $view = $this->build('summary, button { display: none } button { display: revert }', '<button id="b">b</button>');
        $this->assertNotSame('none', $view->getComputedStyle($view->getDocument()->getElementById('b'))['display'] ?? null);
        $this->assertNotEmpty($view->getBounds($view->getDocument()->getElementById('b')));
    }

    public function testAll()
    {
        $view = $this->build('section { color: #ff0000 } h2 { color: #00ff00; border: 1px solid; --tone: blue; text-align: center }
             h2.reset { all: unset } h2.initial { all: initial } h2.revert { all: revert; color: #0000ff }', '<section><h2 id="unset" class="reset">a</h2><h2 id="initial" class="initial">b</h2><h2 id="revert" class="revert">c</h2></section>');
        $sheet = $view;
        $value = static fn (string $id, string $property) => $view->getComputedStyle($view->getDocument()->getElementById($id))[$property] ?? null;
        $this->assertSame('#ff0000', $value('unset', 'color'), 'all: unset inherits what inherits.');
        $style = $view->getComputedStyle($view->getDocument()->getElementById('unset'));
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $this->assertArrayNotHasKey('border-'.$side.'-style', $style);
        }
        $this->assertSame([], array_values(array_filter($view->getDisplayList()->getOperations(), static fn (array $operation): bool => 'border' === $operation['type'])));
        $this->assertSame('blue', $value('unset', '--tone'), 'Not the custom properties.');
        $this->assertSame('#000000', $value('initial', 'color'), 'all: initial does not inherit.');
        $this->assertSame('#0000ff', $value('revert', 'color'), 'What follows all wins.');
        $this->assertNotSame('center', $value('revert', 'text-align'));
    }

    private function build(string $css, string $html): RenderingResult
    {
        $document = \Dom\HTMLDocument::createFromString('<style>'.$css.'</style>'.$html, \LIBXML_NOERROR);
        $source = $document->saveHtml();
        $result = new HtmlRenderer()->render($document, new RenderingContext(800, 600));
        $this->assertSame($source, $document->saveHtml());

        return $result;
    }
}
