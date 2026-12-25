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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\DataProvider\DensitiesTrait;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFragmentStateTest extends TestCase
{
    use DensitiesTrait;

    private const HTML = <<<'HTML'
        <style>:target { font-weight: bold } h2:target::before { content: "→ " }</style>
        <p>Go to the <a href="#end">end</a> or <a href="#nowhere">nowhere</a></p>
        <div id="box" style="overflow: auto; max-height: 3">
          <p>line 1</p><p>line 2</p><p>line 3</p><p>line 4</p><p>line 5</p><p>line 6</p>
          <h2 id="end">The end</h2>
          <p>line 7</p><p>line 8</p><p>line 9</p>
        </div>
        <input id="field">
        HTML;

    #[DataProvider('densities')]
    public function testNavigationFocusAndTargetStateFollowTheOriginalDocument(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build(self::HTML);
        $document = $view->getDocument();
        $before = $document->saveHtml();
        $field = $view->getById('field');
        $end = $view->getById('end');
        $session = $view->getSession();
        $root = $view->getRoot();
        $root->setMediaContext((new MediaContext())->withDensity($density));
        $context = new RenderContext(40, 12);
        $root->render($context);
        $this->assertTrue($session->navigate('#field'));
        $root->render($context);
        $this->assertSame($field, $session->getFocusedElement());
        $this->assertSame($field, $session->getTarget());
        $this->assertSame('700', $session->render()->getComputedStyle($field)['font-weight']);
        $this->assertFalse($session->navigate('#nowhere'));
        $this->assertNull($session->getTarget());
        $this->assertSame('400', $session->render()->getComputedStyle($field)['font-weight']);
        $paintedText = static fn (): string => implode('', array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        $this->assertTrue($session->navigate('end'));
        $this->assertSame($end, $session->getTarget());
        $this->assertSame('700', $session->render()->getComputedStyle($end)['font-weight']);
        $this->assertStringContainsString('→ ', $paintedText());
        $this->assertFalse($session->navigate(''));
        $this->assertNull($session->getTarget());
        $this->assertSame('700', $session->render()->getComputedStyle($end)['font-weight']);
        $this->assertStringNotContainsString('→ ', $paintedText());
        $this->assertSame($field, $view->getById('field'));
        $this->assertSame($end, $view->getById('end'));
        $this->assertSame($before, $document->saveHtml());
    }
}
