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
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedLargePageMutationScenarioTest extends TestCase
{
    private string|false $noColor;

    protected function setUp(): void
    {
        $this->noColor = getenv('NO_COLOR');
        putenv('NO_COLOR');
    }

    protected function tearDown(): void
    {
        false === $this->noColor ? putenv('NO_COLOR') : putenv('NO_COLOR='.$this->noColor);
    }

    #[DataProvider('provideStates')]
    public function testOriginalStateTransitionsKeepFreshPaintAndTheirCssEffects(string $name, array $case, Density $density)
    {
        $mounted = $this->mount($case, $density);
        $fresh = null;
        $unsubscribe = null;
        try {
            [$tui, $terminal, $view, $screen] = $mounted;
            $session = $view->getSession();
            $document = $view->getDocument();
            $source = $document->saveHtml();
            $target = $view->querySelector($case['selector']);
            $before = $session->render();
            $changes = 0;
            $unsubscribe = $session->onInvalidation(static function () use (&$changes): void { ++$changes; });
            $point = null;
            if ('focus' === $case['state']) {
                $this->assertNotSame($target, $session->getFocusedElement());
                $session->focus($target);
                $this->assertSame($target, $session->getFocusedElement());
            } else {
                foreach ($before->getBounds($target) as $bounds) {
                    for ($y = $bounds->y + min(8.0, $bounds->height / 2); $y < $bounds->y + $bounds->height; $y += 16) {
                        for ($x = $bounds->x + min(4.0, $bounds->width / 2); $x < $bounds->x + $bounds->width; $x += 8) {
                            $hit = $before->getElementAt($x, $y);
                            if (null !== $hit && ($hit === $target || $target->contains($hit))) {
                                $point = [$x, $y];
                                break 3;
                            }
                        }
                    }
                }
                $this->assertNotNull($point);
                $hit = $session->handlePointerAt(...$point);
                $this->assertTrue($hit === $target || $target->contains($hit));
            }
            $unsubscribe();
            $unsubscribe = null;
            $this->assertSame(1, $changes);
            $tui->requestRender();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $after = $session->render();
            $fresh = $this->mount($case, $density, static function (HtmlView $freshView) use ($case, $point): void {
                $freshTarget = $freshView->querySelector($case['selector']);
                if ('focus' === $case['state']) {
                    $freshView->getSession()->focus($freshTarget);
                } else {
                    $freshView->getRoot()->render(new RenderContext($case['columns'], $case['rows']));
                    $hit = $freshView->getSession()->handlePointerAt(...$point);
                    self::assertTrue($hit === $freshTarget || $freshTarget->contains($hit));
                }
            });
            $this->assertSame($fresh[3]->getStyledScreen(), $screen->getStyledScreen());
            $this->assertSame($source, $document->saveHtml());
            $this->assertSame($source, $fresh[2]->getDocument()->saveHtml());
            $this->assertSame($target, $view->querySelector($case['selector']));
            $style = $after->getComputedStyle($target);
            if ('The numbers of the items after it' === $name) {
                $this->assertSame(['1. b', '2. c'], $this->lines($screen));
                $this->assertSame([], $after->getBounds($target));
            } elseif ('An element hidden, and what it holds' === $name) {
                $this->assertSame(['b'], $this->lines($screen));
                $this->assertSame([], $after->getBounds($target->querySelector('p')));
            } elseif ('Its focus, shown by its form' === $name) {
                $this->assertStringStartsWith('┌', $this->lines($screen)[0]);
                $this->assertStringStartsWith('│>', $this->lines($screen)[1]);
                $this->assertStringStartsWith('└', $this->lines($screen)[2]);
            } elseif ('A text beside a float, its parent now a grid' === $name) {
                $this->assertSame('grid', $style['display']);
                $this->assertNotSame('grid', $before->getComputedStyle($target)['display']);
            } elseif ('A text beside a float, its parent now a row' === $name) {
                $this->assertSame('flex', $style['display']);
                $this->assertNotSame('flex', $before->getComputedStyle($target)['display']);
            } elseif ('A text beside a float, its parent now a table' === $name) {
                $this->assertSame('table', $style['display']);
                $this->assertNotSame('table', $before->getComputedStyle($target)['display']);
            } elseif ('A text beside a float, its parent now out of the flow' === $name) {
                $this->assertSame('absolute', $style['position']);
                $this->assertSame(0.0, $after->getBounds($target)[0]->x);
                $this->assertSame('static', $before->getComputedStyle($target)['position'] ?? 'static');
            } elseif ('A text beside a float, its parent now in columns' === $name) {
                $this->assertSame('2', $style['columns']);
                $this->assertArrayNotHasKey('columns', $before->getComputedStyle($target));
            } else {
                $this->assertSame('red', $style['color']);
                $this->assertNotSame('red', $before->getComputedStyle($target)['color']);
                // Like Chrome, the select as wide as its widest option, bb
                $this->assertStringContainsString('[ a  ▾ ]', $screen->getScreen());
                $this->assertStringContainsString('after', $screen->getScreen());
            }
        } finally {
            $unsubscribe?->__invoke();
            if (null !== $fresh) {
                $fresh[2]->unmount();
                $fresh[0]->stop();
            }
            $mounted[2]->unmount();
            $mounted[0]->stop();
        }
    }

    public static function provideStates(): iterable
    {
        foreach (self::cases() as $name => $case) {
            if ('state' === $case['kind']) {
                foreach (Density::cases() as $density) {
                    yield $name.' '.$density->value => [$name, $case, $density];
                }
            }
        }
    }

    #[DataProvider('provideMutations')]
    public function testOriginalTextMutationsUpdatePhysicalRows(string $name, array $case, Density $density)
    {
        $mounted = $this->mount($case, $density);
        $fresh = null;
        try {
            [$tui, $terminal, $view, $screen] = $mounted;
            $document = $view->getDocument();
            $owner = $document->documentElement;
            if ('absolute-mutation' === $name) {
                $this->assertStringNotContainsString('three', $screen->getScreen());
            }
            $changes = 0;
            $unsubscribe = $view->getSession()->onInvalidation(static function () use (&$changes): void { ++$changes; });
            $this->mutate($view, $name);
            $view->getSession()->invalidate();
            $unsubscribe();
            $this->assertSame(1, $changes);
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            $fresh = $this->mount($case, $density, fn (HtmlView $freshView) => $this->mutate($freshView, $name));
            $this->assertSame($fresh[3]->getStyledScreen(), $screen->getStyledScreen());
            $this->assertSame($fresh[2]->getDocument()->saveHtml(), $document->saveHtml());
            $this->assertSame($owner, $document->documentElement);
            if ('table-mutation' === $name) {
                $this->assertMatchesRegularExpression('/^a wider cell +b *$/m', $screen->getScreen());
                $this->assertMatchesRegularExpression('/^c {12,}d *$/m', $screen->getScreen());
            } elseif ('absolute-mutation' === $name) {
                $this->assertMatchesRegularExpression('/^five six/m', $screen->getScreen());
            } else {
                $this->assertSame(['a          b', 'text a     a text', '           that', '           wraps'], \array_slice(\array_map(rtrim(...), explode("\n", $screen->getScreen())), 0, 4));
            }
        } finally {
            if (null !== $fresh) {
                $fresh[2]->unmount();
                $fresh[0]->stop();
            }
            $mounted[2]->unmount();
            $mounted[0]->stop();
        }
    }

    public static function provideMutations(): iterable
    {
        foreach (self::cases() as $name => $case) {
            if (str_ends_with($case['kind'], 'mutation')) {
                foreach (Density::cases() as $density) {
                    yield $name.' '.$density->value => [$name, $case, $density];
                }
            }
        }
    }

    #[DataProvider('provideGradients')]
    public function testOriginalGradientRowsKeepTheirPaintRelationships(string $name, array $case, Density $density)
    {
        $mounted = $this->mount($case, $density);
        try {
            $rows = explode("\n", $mounted[3]->getStyledScreen());
            if ('narrow-gradients' === $name) {
                $this->assertCount(6, array_unique(\array_slice($rows, 0, 6)));
                $this->assertSame($rows[6], $rows[11]);
                $this->assertNotSame($rows[6], $rows[8]);
            } else {
                $this->assertNotSame($rows[1], $rows[2]);
                $this->assertSame($rows[2], $rows[3]);
                $this->assertSame($rows[2], $rows[5]);
            }
        } finally {
            $mounted[2]->unmount();
            $mounted[0]->stop();
        }
    }

    public static function provideGradients(): iterable
    {
        foreach (self::cases() as $name => $case) {
            if (\in_array($name, ['narrow-gradients', 'layered-gradients'], true)) {
                foreach (Density::cases() as $density) {
                    yield $name.' '.$density->value => [$name, $case, $density];
                }
            }
        }
    }

    private static function cases(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../Fixtures/large-page-remaining.json'), true, flags: \JSON_THROW_ON_ERROR);
    }

    private function mount(array $case, Density $density, ?\Closure $prepare = null): array
    {
        $terminal = new VirtualTerminal($case['columns'], $case['rows']);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build($case['html']);
        $view->getRoot()->setMediaContext(new MediaContext(ColorScheme::Dark, $density));
        if (null !== $prepare) {
            $prepare($view);
        }
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $screen = new ScreenBuffer($case['columns'], $case['rows']);
        $screen->write($terminal->consumeOutput());

        return [$tui, $terminal, $view, $screen];
    }

    private function lines(ScreenBuffer $screen): array
    {
        return array_values(array_filter(\array_map('rtrim', explode("\n", $screen->getScreen())), static fn (string $line): bool => '' !== $line));
    }

    private function mutate(HtmlView $view, string $kind): void
    {
        foreach (match ($kind) {
            'table-mutation' => ['a' => 'a wider cell'],
            'absolute-mutation' => ['p' => 'one two three four five six'],
            'subgrid-mutation' => ['b' => 'b', 'c' => 'a text that wraps'],
            default => throw new \InvalidArgumentException('Unknown text mutation.'),
        } as $id => $text) {
            $node = $view->getById($id)->firstChild;
            $this->assertInstanceOf(\Dom\Text::class, $node);
            $node->data = $text;
        }
    }
}
