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
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\TuiHtml\Render\ScreenWriter;

final class ScreenWriterFocusTest extends TestCase
{
    #[DataProvider('providePolicies')]
    public function testNativeHiddenFocusPolicySurvivesTheProtocolWriter(bool $protocolWriter, bool $theme)
    {
        $sheet = new StyleSheet(['.hidden' => (new Style())->withHidden(true)]);
        $tui = new Tui($sheet, new VirtualTerminal(30, 8));
        if ($protocolWriter) {
            $tui->setFrameWriter(new ScreenWriter($tui->getTerminal()));
        }
        $first = new InputWidget();
        $hidden = new InputWidget();
        $container = new ContainerWidget();
        $nested = new InputWidget();
        $container->add($nested);
        $last = new InputWidget();
        if ($theme) {
            $hidden->addStyleClass('hidden');
            $container->addStyleClass('hidden');
        } else {
            $hidden->setStyle((new Style())->withHidden(true));
            $container->setStyle((new Style())->withHidden(true));
        }
        $tui->add($first)->add($hidden)->add($container)->add($last);
        $tui->start();
        try {
            $tui->processRender();
            $this->assertSame([$first, $last], $tui->getFocusManager()->getCycle());
            $this->assertSame($first, $tui->getFocus());
            $tui->handleInput("\x1b[17~");
            $this->assertSame($last, $tui->getFocus());
            $last->setStyle((new Style())->withHidden(true));
            $tui->processRender();
            $this->assertSame([$first], $tui->getFocusManager()->getCycle());
            $this->assertNotSame($last, $tui->getFocus());
        } finally {
            $tui->stop();
        }
    }

    public static function providePolicies(): iterable
    {
        foreach ([false, true] as $protocolWriter) {
            foreach ([false, true] as $theme) {
                yield ($protocolWriter ? 'protocol writer' : 'native writer').($theme ? ' theme' : ' instance') => [$protocolWriter, $theme];
            }
        }
    }
}
