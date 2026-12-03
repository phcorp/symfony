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

final class RetainedTextFragmentTest extends TestCase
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
    public function testTheTextFragmentRemainsMarkedPastManyCustomHighlights(Density $density)
    {
        $view = $this->view('<style>::highlight(h) { text-decoration: underline }</style><p id="p">'.str_repeat('a ', 2500).'target</p>', $density);
        $session = $view->getSession();
        $source = $view->getDocument()->saveHtml();
        $session->highlight('h', 'a');
        self::assertTrue($session->navigate('#:~:text=target'));
        self::assertStringEndsWith('[target]', self::marked($session, $view->getById('p')));
        $operations = $session->render()->getDisplayList()->getOperations();
        self::assertContains('#ffff00', array_column(array_filter($operations, static fn (array $operation): bool => 'rectangle' === $operation['type']), 'color'));
        self::assertSame('target', implode('', array_column(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type'] && '#000000' === $operation['color']), 'text')));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    #[DataProvider('densities')]
    public function testATextDirectiveSupersedesTheIdAndKeepsItsHighlight(Density $density)
    {
        $view = $this->view(self::HTML, $density);
        $session = $view->getSession();
        $source = $view->getDocument()->saveHtml();
        self::assertTrue($session->navigate('#end:~:text=line%201'));
        self::assertSame($view->getById('box')->querySelector('p'), $session->getTarget());
        self::assertSame('[line 1]', self::marked($session, $view->getById('box')->querySelector('p')));
        $operations = $session->render()->getDisplayList()->getOperations();
        self::assertContains('#ffff00', array_column(array_filter($operations, static fn (array $operation): bool => 'rectangle' === $operation['type']), 'color'));
        self::assertSame('line 1', implode('', array_column(array_filter($operations, static fn (array $operation): bool => 'text' === $operation['type'] && '#000000' === $operation['color']), 'text')));
        self::assertSame($source, $view->getDocument()->saveHtml());
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function view(string $html, Density $density): \Symfony\Component\TuiHtml\Html\HtmlView
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext((new MediaContext(40, 10))->withDensity($density));
        $view->getRoot()->render(new RenderContext(40, 10));

        return $view;
    }

    private static function marked(\Symfony\Component\HtmlRenderer\RenderSession $session, \Dom\Element $element): string
    {
        $runs = [];
        $walk = static function (\Symfony\Component\HtmlRenderer\Layout\Fragment $fragment, bool $marked = false) use (&$walk, &$runs, $element): void {
            $marked = '#ffff00' === ($fragment->style['background-color'] ?? null) || $marked;
            if (null !== $fragment->text && null !== $fragment->node && $element->contains($fragment->node)) {
                $last = array_key_last($runs);
                if (null !== $last && $runs[$last][0] === $fragment->node && $runs[$last][2] === $marked) {
                    $runs[$last][1] .= $fragment->text;
                } else {
                    $runs[] = [$fragment->node, $fragment->text, $marked];
                }
            }
            foreach ($fragment->children as $child) {
                $walk($child, $marked);
            }
        };
        $walk($session->render()->getLayout());

        return implode('', array_map(static fn (array $run): string => $run[2] ? '['.$run[1].']' : $run[1], $runs));
    }
}
