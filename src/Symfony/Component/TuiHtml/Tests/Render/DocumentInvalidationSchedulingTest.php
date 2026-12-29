<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Render;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class DocumentInvalidationSchedulingTest extends TestCase
{
    #[DataProvider('callbackMutations')]
    public function testCallbackMutationSchedulesTheNextNativeFrame(string $mode)
    {
        $session = null;
        $armed = false;
        $calls = 0;
        $callback = static function ($node) use (&$session, &$armed, &$calls, $mode) {
            ++$calls;
            if ($armed && 'target' === $node->id) {
                $armed = false;
                'advance' === $mode ? $session->advance(.25) : $session->setState($node, 'loading');
            }

            return null;
        };
        $html = 'advance' === $mode
            ? '<!doctype html><style>@keyframes size{from{width:16px}to{width:48px}}p{margin:0;color:blue;animation:size 1s linear infinite;overflow:hidden;white-space:nowrap}</style><p id="target">XXXX</p>'
            : '<!doctype html><style>p{margin:0;color:blue}p:loading{color:red;font-weight:700}</style><p id="target">Text</p>';
        $context = new RenderingContext(160, 64, null, null, null, new FontStyle('monospace', 16, 16), [], '', [], null, $callback);
        $view = (new HtmlBuilder($context))->build($html);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, Density::Regular, false, false, false, null, false, MediaContext::TRUE_COLORS, false));
        $session = $view->getSession();
        $source = $view->getDocument()->saveHtml();
        $owner = $view->getDocument()->getElementById('target');
        $terminal = new VirtualTerminal(20, 4);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $terminal->clearOutput();
            $armed = true;
            'advance' === $mode ? $session->advance(.25) : $session->invalidate();
            $tui->processRender();
            $before = $calls;
            $terminal->clearOutput();
            $tui->processRender();
            $output = $terminal->getOutput();
            $this->assertGreaterThan($before, $calls);
            $this->assertNotSame('', $output);
            if ('advance' === $mode) {
                $this->assertStringContainsString('XXXX', $output);
                $this->assertSame('32px', $session->render()->getComputedStyle($owner)['width']);
            } else {
                $this->assertStringContainsString('38;2;255;0;0m', $output);
                $this->assertSame('700', $session->render()->getComputedStyle($owner)['font-weight']);
            }
            $this->assertSame($owner, $view->getDocument()->getElementById('target'));
            $this->assertSame($source, $view->getDocument()->saveHtml());
            $terminal->clearOutput();
            $before = $calls;
            $tui->processRender();
            $this->assertSame($before, $calls);
            $this->assertSame('', $terminal->getOutput());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function callbackMutations(): iterable
    {
        yield 'animation advance' => ['advance'];
        yield 'managed state' => ['state'];
    }
}
