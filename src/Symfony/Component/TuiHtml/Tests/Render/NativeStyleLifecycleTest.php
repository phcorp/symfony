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
use Symfony\Component\Tui\Render\Renderer;
use Symfony\Component\Tui\Style\Style;
use Symfony\Component\Tui\Style\StyleSheet;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\Tui\Widget\AbstractWidget;
use Symfony\Component\Tui\Widget\ContainerWidget;
use Symfony\Component\Tui\Widget\ParentInterface;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class NativeStyleLifecycleTest extends TestCase
{
    #[DataProvider('profiles')]
    public function testNativeStylePreparationPrecedesResolutionWithTheApplicationViewport(Density $density, int $scale)
    {
        $provider = new class {
            public array $preparations = [];
            public string $color = 'blue';
            private ?string $previous = null;

            public function prepare(AbstractWidget $root, int $columns, int $rows): void
            {
                $this->preparations[] = [$root, $columns, $rows];
                if ($this->previous !== $this->color) {
                    $this->previous = $this->color;
                    $invalidate = static function (AbstractWidget $widget) use (&$invalidate): void {
                        $widget->invalidate();
                        if ($widget instanceof ParentInterface) {
                            foreach ($widget->all() as $child) {
                                $invalidate($child);
                            }
                        }
                    };
                    $invalidate($root);
                }
            }

            public function getStyles(AbstractWidget $widget): array
            {
                if (!$this->preparations) {
                    throw new \LogicException('A provider was resolved before preparation.');
                }

                return [new Style()->withColor($this->color)];
            }
        };
        $sheet = new class($provider->getStyles(...)) extends StyleSheet {
            public function __construct(private readonly \Closure $styles)
            {
                parent::__construct();
            }

            protected function resolveExtraStyles(AbstractWidget $widget, array $applicableStyles): array
            {
                return [...parent::resolveExtraStyles($widget, $applicableStyles), ...($this->styles)($widget)];
            }
        };
        $prepare = static function (AbstractWidget $root) use ($provider): void {
            $context = $root->getContext();
            self::assertNotNull($context);
            $provider->prepare($root, $context->getTerminalColumns(), $context->getTerminalRows());
        };
        $outer = new class($prepare) extends ContainerWidget {
            public function __construct(private readonly \Closure $prepare)
            {
            }

            public function beforeRender(): void
            {
                parent::beforeRender();
                ($this->prepare)($this);
            }
        };
        $view = new HtmlBuilder()->build('<p>A</p><p>B</p>');
        $view->getRoot()->setMediaContext(new MediaContext(30, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
        $source = $view->getDocument()->saveHtml();
        $paragraphs = $view->querySelectorAll('p');
        $renderer = new Renderer($sheet);
        $terminal = new VirtualTerminal(30, 8);
        $tui = new Tui(null, $terminal, null, null, $renderer);
        $tui->add($outer);
        $view->mount($tui, $outer);
        try {
            $renderer->renderFrame($outer, 30, 8);
            self::assertSame([[$outer, 30, 8]], $provider->preparations);
            self::assertSame(['#0000ee', '#0000ee'], $this->colors($view));
            $provider->color = 'red';
            $terminal->simulateResize(25, 6);
            $renderer->renderFrame($outer, 25, 6);
            self::assertSame([[$outer, 30, 8], [$outer, 25, 6]], $provider->preparations);
            self::assertSame(['#cd0000', '#cd0000'], $this->colors($view));
            $result = $view->getSession()->render();
            $renderer->renderFrame($outer, 25, 6);
            self::assertSame([[$outer, 30, 8], [$outer, 25, 6], [$outer, 25, 6]], $provider->preparations);
            self::assertSame($result, $view->getSession()->render());
            $renderer->renderFrame($outer, 25, 6);
            self::assertSame([[$outer, 30, 8], [$outer, 25, 6], [$outer, 25, 6], [$outer, 25, 6]], $provider->preparations);
            self::assertSame($result, $view->getSession()->render());
            self::assertSame($source, $view->getDocument()->saveHtml());
            self::assertSame($paragraphs, $view->querySelectorAll('p'));
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function profiles(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ([1, 2] as $scale) {
                yield $density->value.' '.$scale => [$density, $scale];
            }
        }
    }

    private function colors(HtmlView $view): array
    {
        $operations = array_values(array_filter($view->getSession()->render()->getDisplayList()->getOperations(), static fn (array $operation): bool => 'text' === $operation['type'] && \in_array($operation['text'], ['A', 'B'], true)));
        self::assertCount(2, $operations);

        return array_column($operations, 'color');
    }
}
