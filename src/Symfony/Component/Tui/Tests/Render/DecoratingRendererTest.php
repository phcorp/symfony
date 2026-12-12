<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Tests\Render;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Render\RendererDecoratorInterface;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\InputWidget;

/**
 * The decorator of the README, loaded from it so that it keeps up with the interfaces it implements: styles come from
 * the style sheet, the focus from the decorator.
 */
final class DecoratingRendererTest extends TestCase
{
    public function testTheReadmeExampleRuns()
    {
        $terminal = new VirtualTerminal(20, 4);
        $tui = (static function (VirtualTerminal $terminal): Tui {
            eval(self::readmeExample(true));

            return $tui;
        })($terminal);

        [$first, $muted] = $tui->getFocusManager()->all();
        $this->assertInstanceOf(\MutingRenderer::class, $tui->getRenderer());
        $this->assertSame([$first], $tui->getFocusManager()->getCycle());
        $tui->start();
        try {
            $tui->processRender();
            $this->assertNotNull($tui->getWidgetRect($muted), 'Drawn by the decorated renderer.');
        } finally {
            $tui->stop();
        }
    }

    public function testTheReadmeDecoratorMutesWidgets()
    {
        $tui = new Tui(new StyleSheet([':muted' => (new Style())->withDim(true)]), new VirtualTerminal(20, 4));
        $tui->setRenderer(self::mutingRenderer($tui->getRenderer()));
        $tui->add($first = new InputWidget())->add($muted = (new InputWidget())->setState('muted'))->add($last = new InputWidget());
        $tui->add((new InputWidget())->setStyle((new Style())->withHidden(true)));

        $this->assertTrue($tui->getRenderer()->resolveStyle($muted)->getDim());
        $this->assertNull($tui->getRenderer()->resolveStyle($first)->getDim());

        $tui->start();
        $tui->processRender();
        $this->assertSame($first, $tui->getFocusManager()->getFocus());
        $tui->handleInput("\x1b[17~"); // F6
        $this->assertSame($last, $tui->getFocusManager()->getFocus(), 'F6 skips the muted widget.');
        $tui->handleInput("\x1b[17~"); // F6
        $this->assertSame($first, $tui->getFocusManager()->getFocus(), 'F6 skips the hidden widget too.');
        $tui->stop();
    }

    public function testTheDecoratedRendererIsFoundThroughTheDecorator()
    {
        $native = new Renderer();
        $tui = new Tui(null, null, null, null, self::mutingRenderer(self::mutingRenderer($native)));

        $renderer = $tui->getRenderer();
        while (!$renderer instanceof Renderer && $renderer instanceof RendererDecoratorInterface) {
            $renderer = $renderer->getDecoratedRenderer();
        }

        $this->assertSame($native, $renderer, 'Each decorator gives the renderer it decorates.');
    }

    private static function mutingRenderer(object $inner): \MutingRenderer
    {
        if (!class_exists(\MutingRenderer::class, false)) {
            eval(self::readmeExample(false));
        }

        return new \MutingRenderer($inner);
    }

    /**
     * The PHP code of the README example: its class only, or all of it on a virtual terminal $terminal, the event loop
     * left out.
     */
    private static function readmeExample(bool $run): string
    {
        $readme = file_get_contents(\dirname(__DIR__, 2).'/README.md');
        if (!preg_match('/```php\n(use [^`]*?\n)(final class MutingRenderer [^`]*?\n})\n([^`]*)```/', $readme, $match)) {
            throw new \LogicException('The README has no MutingRenderer example.');
        }
        // Its use statements, then its class once
        $code = $match[1].(class_exists(\MutingRenderer::class, false) ? '' : $match[2]);
        if ($run) {
            $code .= str_replace(['new Style(dim: true)]))', '$tui->run();'], ['new Style(dim: true)]), $terminal)', ''], $match[3], $count);
            if (2 !== $count) {
                throw new \LogicException('The README example changed: update this test.');
            }
        }

        return $code;
    }
}
