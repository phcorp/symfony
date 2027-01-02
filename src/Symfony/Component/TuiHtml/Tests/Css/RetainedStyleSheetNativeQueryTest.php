<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Css\StyleResolver;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;

final class RetainedStyleSheetNativeQueryTest extends TestCase
{
    public function testQuerySelectorAll()
    {
        $view = (new HtmlBuilder())->build('<tui-root><tui-text class="item">a</tui-text><div><tui-text class="item">b</tui-text></div></tui-root>');
        $root = $view->querySelector('tui-root');
        $a = $root->firstElementChild;
        $box = $root->lastElementChild;
        $b = $box->firstElementChild;
        $view->getSession()->render();
        $this->assertSame([$a, $b], $view->querySelectorAll('.item'));
        $this->assertSame([$b], $view->querySelectorAll('tui-root > div > .item'));
        $this->assertSame([$b], iterator_to_array($box->querySelectorAll('.item'), false));
        $this->assertSame([$a, $b], $view->querySelectorAll('tui-text:first-child, .item'));
    }

    public function testQuerySelectorAllOnAnotherTree()
    {
        $view = (new HtmlBuilder())->build('<tui-root><tui-text class="item">a</tui-text></tui-root>');
        $document = $view->getDocument();
        $a = $document->getElementsByTagName('tui-text')[0];
        $this->assertSame([$a], $view->querySelectorAll('.item'));
        $this->assertSame($document, $view->getSession()->getDocument());
    }

    public function testQuerySelectorAllInAPartOfTheTree()
    {
        $css = 'tui-root > .item { color: red }';
        $view = (new HtmlBuilder())->build('<style>'.$css.'</style><tui-root><div class="sub"><tui-text class="item">a</tui-text></div></tui-root>');
        $root = $view->querySelector('tui-root');
        $sub = $root->firstElementChild;
        $a = $sub->firstElementChild;
        $view->getSession()->render();
        $b = $view->getDocument()->createElement('tui-text');
        $b->setAttribute('class', 'item');
        $b->textContent = 'b';
        $sub->appendChild($b);
        $this->assertSame([$a, $b], iterator_to_array($sub->querySelectorAll('.item'), false));
        $view->getSession()->render();
        $context = $view->getSession()->getContext();
        $resolver = new StyleResolver($context->resourceLoader, $context->defaultFont, $context->textMeasurer, $context->mediaFeatures, $context->userAgentStylesheet, $context->colors, $context->colorLookup, null, $context->layoutMetrics, $context->allowUnitlessLengths);
        $resolver->resolve($view->getDocument(), $context->width, $context->height);
        $this->assertSame([], array_filter($resolver->getCascadeRecord($b)['declarations'], static fn (array $record): bool => 'author' === $record['origin']));
        $this->assertSame([$root], $view->querySelectorAll('tui-root'));
        $this->assertSame($root, $sub->parentNode);
    }

    public function testQuerySelectorAllBetweenAChangeAndTheNextCascade()
    {
        $css = '.item:last-child { color: red }';
        $view = (new HtmlBuilder())->build('<style>'.$css.'</style><tui-root><tui-text class="item">a</tui-text><tui-text class="item">b</tui-text></tui-root>');
        $root = $view->querySelector('tui-root');
        $a = $root->firstElementChild;
        $b = $root->lastElementChild;
        $this->assertSame('red', $view->getSession()->render()->getComputedStyle($b)['color']);
        $root->removeChild($b);
        $this->assertSame([$a], $view->querySelectorAll('.item'));
        $this->assertSame('red', $view->getSession()->render()->getComputedStyle($a)['color']);
    }
}
