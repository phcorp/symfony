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
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFragmentStateTest extends TestCase
{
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
        $root->setMediaContext((new MediaContext(40, 12))->withDensity($density));
        $context = new RenderContext(40, 12);
        $root->render($context);
        self::assertTrue($session->navigate('#field'));
        $root->render($context);
        self::assertSame($field, $session->getFocusedElement());
        self::assertSame($field, $session->getTarget());
        self::assertSame('700', $session->render()->getComputedStyle($field)['font-weight']);
        self::assertFalse($session->navigate('#nowhere'));
        self::assertNull($session->getTarget());
        self::assertSame('400', $session->render()->getComputedStyle($field)['font-weight']);
        $paintedText = static fn (): string => implode('', array_column(array_filter($session->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type']), 'text'));
        self::assertTrue($session->navigate('end'));
        self::assertSame($end, $session->getTarget());
        self::assertSame('700', $session->render()->getComputedStyle($end)['font-weight']);
        self::assertStringContainsString('→ ', $paintedText());
        self::assertFalse($session->navigate(''));
        self::assertNull($session->getTarget());
        self::assertSame('700', $session->render()->getComputedStyle($end)['font-weight']);
        self::assertStringNotContainsString('→ ', $paintedText());
        self::assertSame($field, $view->getById('field'));
        self::assertSame($end, $view->getById('end'));
        self::assertSame($before, $document->saveHtml());
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
