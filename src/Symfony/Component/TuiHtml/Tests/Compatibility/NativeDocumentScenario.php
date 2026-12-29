<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\FilesystemResourceLoader;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Render\TerminalLayoutMetrics;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\WordListHyphenator;

/** Drives one native document widget; expected output must come from an independent oracle. */
final class NativeDocumentScenario
{
    public static function render(string $html, array $options): string
    {
        $columns = (int) ($options['columns'] ?? 60);
        $rows = (int) ($options['rows'] ?? 80);
        $dppx = max(1, (int) ($options['dppx'] ?? 1));
        $metrics = new TerminalTextMeasurer(8 * $dppx, 16 * $dppx);
        $resources = new ResourceLoader(new FilesystemResourceLoader([__DIR__.'/../Fixtures/Compat'])->load(...));
        $context = new RenderingContext($columns * $metrics->cellWidth, $rows * $metrics->cellHeight, $metrics, $resources, new TerminalLayoutMetrics($metrics), new FontStyle('monospace', 16, $metrics->cellHeight), [], '', ['default' => '#e5e5e5'], WordListHyphenator::forFixtures());
        $view = new HtmlBuilder($context, new HtmlRenderer(), $metrics)->build($html);
        $media = new MediaContext(
            ColorScheme::from($options['scheme'] ?? 'dark'),
            Density::from($options['density'] ?? 'regular'),
            isset($options['contrast']),
            isset($options['forced-colors']),
            isset($options['reduced-motion']),
            new CellSize($metrics->cellWidth, $metrics->cellHeight),
            isset($options['pointer']),
            (int) ($options['colors'] ?? MediaContext::TRUE_COLORS),
            isset($options['text-sizing']),
        );
        $widget = $view->getRoot()->setMediaContext($media->withDensity($media->density));
        $session = $view->getSession();
        // No tick or wall-clock advance: animation state is sampled at session time zero.
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        try {
            $view->mount($tui);
            $tui->setFocus(null);
            $unsupported = DocumentScenario::applyOptions($session, $widget, new RenderContext($columns, $rows), $metrics, $options);
            if ($unsupported) {
                throw new \LogicException('Unsupported scenario options: '.implode(', ', $unsupported));
            }
            $tui->requestRender();
            $tui->processRender();
            $screen = new ScreenBuffer($columns, $rows);
            $screen->write($terminal->getOutput());

            return str_replace("\x1b[", '⟨', $screen->getStyledScreen())."\n";
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }
}
