<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Density;

use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Widget\DocumentWidget;

/** Exercises the minimal document adapter through the actual native Tui lifecycle. */
final class DocumentScenario
{
    public static function render(string $html, array $options): string
    {
        $columns = $options['columns'];
        $rows = $options['rows'];
        $scale = $options['dppx'];
        $metrics = new TerminalTextMeasurer(8 * $scale, 16 * $scale);
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext($columns * $metrics->cellWidth, $rows * $metrics->cellHeight, $metrics));
        $media = new MediaContext($columns, $rows, ColorScheme::Dark, Density::from($options['density']), false, false, false, new CellSize(8 * $scale, 16 * $scale));
        $widget = (new DocumentWidget($session, $metrics))->setMediaContext($media)->setDensity($media->density);
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $tui->add($widget);
        try {
            $tui->setFocus($widget);
            $tui->start();
            $session->focus($session->getDocument()->querySelector($options['focus']) ?? throw new \LogicException('The focused density fixture control is missing.'));
            $tui->processRender();
            $output = $terminal->getOutput();
        } finally {
            $tui->remove($widget);
            $tui->stop();
        }
        $screen = new ScreenBuffer($columns, $rows);
        $screen->write($output);

        return str_replace("\x1b[", '⟨', $screen->getStyledScreen())."\n";
    }
}
