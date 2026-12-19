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

final class RetainedFragmentClickTest extends TestCase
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
    public function testClickNavigationStylesAndManualScrollingKeepTheOriginalBehavior(Density $density)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build(self::HTML);
        $document = $view->getDocument();
        $before = $document->saveHtml();
        $session = $view->getSession();
        $box = $view->getById('box');
        $end = $view->getById('end');
        $link = $document->querySelector('a');
        $root = $view->getRoot();
        $root->setMediaContext((new MediaContext(40, 10))->withDensity($density));
        $context = new RenderContext(40, 10);
        $screen = static function (array $lines): array {
            $buffer = new \Symfony\Component\Tui\Terminal\ScreenBuffer(40, 10);
            $buffer->write("\033[H".implode("\r\n", $lines));

            return explode("\n", $buffer->getScreen());
        };
        self::assertSame('Go to the end or nowhere', rtrim($screen($root->render($context))[0]));
        self::assertNotSame($link, $root->handlePointer(0, 2, true));
        self::assertNull($session->getTarget());
        self::assertSame($link, $root->handlePointer(0, 11, true));
        $rows = $screen($root->render($context));
        self::assertSame($end, $session->getTarget());
        self::assertSame('700', $session->render()->getComputedStyle($end)['font-weight']);
        self::assertSame([0.0, 96.0], $session->getScroll($box));
        self::assertSame('→ The end', rtrim($rows[1], ' │┃'));
        $session->scroll($box, 0, 0);
        $root->render($context);
        self::assertSame([0.0, 0.0], $session->getScroll($box));
        self::assertSame($end, $session->getTarget());
        self::assertSame($before, $document->saveHtml());
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }
}
