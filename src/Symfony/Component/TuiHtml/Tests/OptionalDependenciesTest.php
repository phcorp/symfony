<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\TextWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Tests\Fixtures\MissingPackages;

/**
 * TuiHtml renders HTML with none of the packages it suggests installed.
 */
final class OptionalDependenciesTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('provideMissingMarkdownRenderer')]
    public function testMarkdownIsDrawnAsWrittenWithoutCommonMark(string $namespace, string $class)
    {
        MissingPackages::hide($namespace);
        $this->assertFalse(class_exists($class));

        $view = (new HtmlBuilder())->build("<p>Intro</p><tui-markdown>\n  # Title\n  *text*\n</tui-markdown><tui-markdown>more</tui-markdown>");
        $output = $this->draw($view);
        $element = $view->querySelector('tui-markdown');
        $markdown = $view->getNativeContentRegistry()->getWidget($element);

        $this->assertInstanceOf(TextWidget::class, $markdown);
        $this->assertSame("# Title\n*text*", $markdown->getText());
        $this->assertSame("\n  # Title\n  *text*\n", $element->textContent);
        $this->assertStringContainsString('# Title', $output);
        $this->assertStringContainsString('Intro', $output);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testHtmlIsDrawnWithoutAnySuggestedPackage()
    {
        MissingPackages::hide('League\\', 'Tempest\\', 'Twig\\', 'Symfony\\UX\\', 'Symfony\\Component\\AssetMapper\\', 'Org\\Heigl\\', 'Vanderlee\\');

        $view = (new HtmlBuilder())->build('<style>p { hyphens: auto }</style><h1>Title</h1><p lang="en">An extraordinarily long paragraph</p><input aria-label="Name"><button>Save</button>');
        $output = $this->draw($view);

        foreach (['Title', 'paragraph', 'Save'] as $text) {
            $this->assertStringContainsString($text, $output);
        }
    }

    public static function provideMissingMarkdownRenderer(): iterable
    {
        yield 'CommonMark' => ['League\\CommonMark\\', 'League\\CommonMark\\Parser\\MarkdownParser'];
        yield 'Highlight' => ['Tempest\\Highlight\\', 'Tempest\\Highlight\\Highlighter'];
    }

    private function draw(\Symfony\Component\TuiHtml\Html\HtmlView $view): string
    {
        $terminal = new VirtualTerminal(30, 12);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $tui->stop();

        return preg_replace('/\e\[[0-9;?]*[A-Za-z]|\e\][^\a]*\a/', '', $terminal->getOutput());
    }
}
