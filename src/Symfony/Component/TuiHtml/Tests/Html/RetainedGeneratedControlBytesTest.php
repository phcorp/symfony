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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedGeneratedControlBytesTest extends TestCase
{
    #[DataProvider('provideDensities')]
    public function testTheContentHasNoControlBytes(\Symfony\Component\TuiHtml\Style\Density $density)
    {
        $html = "<style>section::before { content: attr(data-x) }</style><section id=\"s\" data-x=\"\x1b]0;pwned\x07x\"><p>One</p></section>";
        $view = \Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $terminal = new VirtualTerminal(30, 10);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        try {
            $tui->start();
            $tui->processRender();
            $output = $terminal->consumeOutput();
            $buffer = new ScreenBuffer(30, 10);
            $buffer->write($output);
            $this->assertSame([']0;pwnedx', 'One'], \array_slice(\array_map('rtrim', explode("\n", $buffer->getScreen())), 0, 2));
            $this->assertStringNotContainsString("\x1b]0;", $output);
            $this->assertStringNotContainsString("\x07", $output);
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($document->getElementById('s'), $view->getById('s'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function provideDensities(): iterable
    {
        foreach (\Symfony\Component\TuiHtml\Style\Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }
}
