<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Content;

use Symfony\Component\HtmlRenderer\Content\ContentLayout;
use Symfony\Component\HtmlRenderer\Content\IntrinsicSize;
use Symfony\Component\HtmlRenderer\Content\ReplacedContentInterface;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\ArrayLineBuffer;
use Symfony\Component\Tui\Render\ChromeApplier;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Render\WidgetRendererInterface;
use Symfony\Component\Tui\Style\Color;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\Figlet\FontRegistry;
use Symfony\Component\TuiHtml\Exception\LengthException;
use Symfony\Component\TuiHtml\Exception\LogicException;
use Symfony\Component\TuiHtml\Internal\FontFamilies;
use Symfony\Component\TuiHtml\Internal\TerminalColor;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\MediaContext;

/**
 * @experimental
 *
 * @internal
 */
final class NativeContentAdapter implements ReplacedContentInterface
{
    private array $renders = [];
    /** @var array<string, \WeakReference<ContentLayout>> */
    private array $layouts = [];
    private ?IntrinsicSize $intrinsic = null;

    public function __construct(private readonly \WeakReference $widget, private readonly int $revision, private readonly array $computedStyle, private readonly TerminalTextMeasurer $metrics, private readonly FontRegistry $fonts, private readonly MediaContext $media, private readonly Style $nativeStyle, private readonly WidgetRendererInterface $renderer)
    {
    }

    public function getIntrinsicSize(): IntrinsicSize
    {
        if (null !== $this->intrinsic) {
            $this->widget();

            return $this->intrinsic;
        }
        $lines = $this->render(4096, 1000, true);
        $width = max([0, ...array_map(AnsiUtils::visibleWidth(...), $lines)]) * $this->metrics->cellWidth;

        return $this->intrinsic = new IntrinsicSize($width, $width, \count($lines) * $this->metrics->cellHeight);
    }

    public function layout(float $width, float $availableHeight): ContentLayout
    {
        $columns = max(1, min(4096, (int) floor($width / $this->metrics->cellWidth)));
        $rows = max(1, min(100000, (int) floor($availableHeight / $this->metrics->cellHeight)));
        $this->widget();
        $key = $columns.':'.$rows;
        if (null !== $layout = ($this->layouts[$key] ?? null)?->get()) {
            return $layout;
        }
        $lines = $this->render($columns, $rows);
        $foreground = TerminalColor::color($this->computedStyle['color'] ?? '#eeeeee', $this->media) ?: Color::hex('#eeeeee');
        $background = TerminalColor::color($this->computedStyle['background-color'] ?? '#000000', $this->media) ?: Color::hex('#000000');

        $layout = new ContentLayout(\count($lines) * $this->metrics->cellHeight, new CellDisplayList($this->metrics)->convert($lines, $columns, max(1, \count($lines)), $foreground, $background));
        if (\count($this->layouts) >= 8) {
            $this->layouts = [];
        }
        $this->layouts[$key] = \WeakReference::create($layout);

        return $layout;
    }

    private function render(int $columns, int $rows, bool $intrinsic = false): array
    {
        $widget = $this->widget();
        $key = $columns.':'.$rows.':'.(int) $intrinsic;
        if (isset($this->renders[$key])) {
            return $this->renders[$key];
        }
        $color = TerminalColor::color($this->computedStyle['color'] ?? '#eeeeee', $this->media) ?: Color::hex('#eeeeee');
        $colorToken = $color->toForegroundCode() === Color::named('default')->toForegroundCode() ? 'default' : $color->toHex();
        $css = new Style()->withColor($colorToken)->withBold(($this->computedStyle['font-weight'] ?? 400) >= 600)->withItalic(\in_array($this->computedStyle['font-style'] ?? '', ['italic', 'oblique'], true));
        if (null !== $font = FontFamilies::first($this->fonts, $this->computedStyle['font-family'] ?? 'monospace')) {
            $css = $css->withFont($font);
        }
        $style = Style::mergeAll([$this->nativeStyle, $css, $widget->getStyle() ?? new Style()]);
        if ($style->getHidden()) {
            return $this->renders[$key] = [];
        }
        if (null !== $max = $style->getMaxColumns()) {
            $columns = min($columns, max(1, $max));
        }
        $context = new RenderContext($columns, $rows, $css, $this->fonts);
        $chrome = new ChromeApplier($this->renderer);
        $lines = $widget->render($chrome->computeInnerContext($context->withStyle($style), $style));
        $this->widget();
        if ($intrinsic) {
            [$innerColumns] = $chrome->computeInnerDimensions($columns, $rows, $style);
            $contentWidth = max([0, ...array_map(AnsiUtils::visibleWidth(...), $lines)]);
            $columns = min($columns, max(1, $contentWidth + $columns - $innerColumns));
        }
        $lines = $chrome->apply(new ArrayLineBuffer($lines), $columns, $style, $widget)->toArray();
        $lines = $widget->postRender($lines, $context);
        $this->widget();
        if (\count($lines) > 100000 || array_sum(array_map('strlen', $lines)) > 8 * 1024 * 1024) {
            throw new LengthException('Native content exceeds the rendering budget.');
        }
        if (\count($this->renders) >= 8) {
            $this->renders = [];
        }

        return $this->renders[$key] = $lines;
    }

    private function widget(): AbstractWidget
    {
        $widget = $this->widget->get();
        if (null === $widget || $widget->getRenderRevision() !== $this->revision) {
            throw new LogicException('Native content changed after preparation; prepare and render the document again.');
        }

        return $widget;
    }
}
