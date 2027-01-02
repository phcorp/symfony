<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Twig;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Twig\TuiRenderer;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

class TuiRendererTest extends TestCase
{
    public function testRenderBuildsAnInteractiveDocumentFromTheTemplate()
    {
        $view = $this->createRenderer(['form.html.twig' => <<<'TWIG'
            <style>
                .field { font-weight: bold }
            </style>
            <main id="form">
                <label for="name">Name</label>
                <input id="name" class="field" value="{{ name }}">
                <select id="language" aria-label="Language">
                    {% for language in languages %}
                        <option value="{{ language }}">{{ language|upper }}</option>
                    {% endfor %}
                </select>
            </main>
            TWIG])->render('form.html.twig', ['name' => 'Fabien', 'languages' => ['php', 'rust']]);
        $input = $view->getById('name');
        $this->assertInstanceOf(\Dom\Element::class, $input);
        $this->assertSame('input', $input->localName);
        $this->assertSame('Fabien', $view->getSession()->getValue($input));
        $this->assertSame('Name', $view->querySelector('label[for=name]')->textContent);
        $this->assertSame(['field'], iterator_to_array($input->classList));
        $select = $view->getById('language');
        $this->assertInstanceOf(\Dom\Element::class, $select);
        $this->assertSame('select', $select->localName);
        $this->assertSame(['php', 'rust'], \array_map(static fn (\Dom\Element $option): string => $option->getAttribute('value'), iterator_to_array($select->querySelectorAll('option'))));
        $this->assertSame('Language', $select->getAttribute('aria-label'));
        $result = $view->getSession()->render();
        $this->assertSame('700', $result->getComputedStyle($input)['font-weight']);
    }

    public function testRenderEscapesTerminalSequencesOfTheData()
    {
        $view = $this->createRenderer(['t.html.twig' => '<p id="text">{{ text }}</p>'])->render('t.html.twig', ['text' => "<b>evil</b>\x1b]0;title\x07"]);
        $text = $view->getById('text');
        $this->assertInstanceOf(\Dom\Element::class, $text);
        $this->assertNull($view->querySelector('b'));
        $lines = $view->getRoot()->render(new RenderContext(80, 24));
        $painted = implode("\n", \array_map(AnsiUtils::stripAnsiCodes(...), $lines));
        $this->assertSame('<b>evil</b>', trim($painted));
        $this->assertStringNotContainsString("\x1b]0;title", implode("\n", $lines));
    }

    public function testRenderBlock()
    {
        $view = $this->createRenderer(['page.html.twig' => '{% block header %}<h1 id="title">{{ title }}</h1>{% endblock %}<p>body</p>'])->renderBlock('page.html.twig', 'header', ['title' => 'Hello']);
        $this->assertSame('Hello', $view->getById('title')->textContent);
        $this->assertSame([], $view->querySelectorAll('p'));
    }

    private function createRenderer(array $templates): TuiRenderer
    {
        return new TuiRenderer(new Environment(new ArrayLoader($templates)), new HtmlBuilder());
    }
}
