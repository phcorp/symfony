<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Widget;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class SelectUserAgentTest extends TestCase
{
    #[DataProvider('provideProfiles')]
    public function testSingleSelectHasAColorIndependentSelectedArrow(Density $density, bool $forced)
    {
        $view = $this->view('<select size="8"><optgroup label="Compiled"><option selected>Rust</option><option>Go</option></optgroup><optgroup disabled label="Disabled"><option>PHP</option></optgroup><option>Shell</option></select>');
        [$raw, $lines] = $this->frame($view, $density, $forced);
        self::assertSame(['Compiled', '→ Rust', '  Go', 'Disabled', '  PHP', '  Shell'], \array_slice($lines, 0, 6));
        self::assertMatchesRegularExpression('/\x1b\[(?:[0-9]+;)*1(?:;[0-9]+)*m/', $raw[0]);
        $session = $view->getSession();
        $select = $session->getDocument()->querySelector('select');
        $options = $select->querySelectorAll('option');
        self::assertSame('700', $session->render()->getComputedStyle($select->querySelector('optgroup'))['font-weight']);
        self::assertSame('400', $session->render()->getComputedStyle($options[1])['font-weight']);
        $source = $session->getDocument()->saveHtml();
        $session->focus($select);
        $session->key(new KeyboardEvent('ArrowDown'));
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertSame('  Rust', $lines[1]);
        self::assertSame('→ Go', $lines[2]);
        $session->key(new KeyboardEvent('ArrowDown'));
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertSame('→ Shell', $lines[5]);
        self::assertSame('Shell', $session->getValue($select));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    #[DataProvider('provideProfiles')]
    public function testMultipleSelectShowsCheckedAndUncheckedBoxes(Density $density, bool $forced)
    {
        $view = $this->view('<select multiple size="8"><option value="a" selected>Alpha</option><option value="b">Beta</option><option disabled>Disabled</option></select>');
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertSame(['[x] Alpha', '[ ] Beta'], \array_slice($lines, 0, 2));
        $session = $view->getSession();
        $select = $session->getDocument()->querySelector('select');
        $session->select($select, ['b']);
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertSame(['[ ] Alpha', '[x] Beta'], \array_slice($lines, 0, 2));
        self::assertSame(['b'], $session->getSelectedValues($select));
    }

    #[DataProvider('provideProfiles')]
    public function testMultipleKeyboardFocusAndCheckedStateHaveIndependentCues(Density $density, bool $forced)
    {
        $view = $this->view('<select multiple size="8"><option value="a" selected>Alpha</option><option value="b">Beta</option></select>');
        $this->frame($view, $density, $forced);
        $session = $view->getSession();
        $select = $session->getDocument()->querySelector('select');
        $options = $select->querySelectorAll('option');
        $session->focus($select);
        $this->frame($view, $density, $forced);
        self::assertSame(['a'], $session->getSelectedValues($select));
        $session->key(new KeyboardEvent('ArrowDown'));
        [$raw, $lines] = $this->frame($view, $density, $forced);
        self::assertSame(['[x] Alpha', '[ ] Beta'], \array_slice($lines, 0, 2));
        self::assertSame(['a'], $session->getSelectedValues($select));
        self::assertSame('700', $session->render()->getComputedStyle($options[1])['font-weight']);
        self::assertSame($forced ? '700' : '400', $session->render()->getComputedStyle($options[0])['font-weight']);
        self::assertMatchesRegularExpression('/\x1b\[(?:[0-9]+;)*1(?:;[0-9]+)*m/', $raw[1]);
        $session->key(new KeyboardEvent('Space'));
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertSame(['[x] Alpha', '[x] Beta'], \array_slice($lines, 0, 2));
        self::assertSame(['a', 'b'], $session->getSelectedValues($select));
        self::assertSame('700', $session->render()->getComputedStyle($options[1])['font-weight']);
    }

    #[DataProvider('provideProfiles')]
    public function testClosedLabelStaysUnmarkedWhileThePickerUsesMarks(Density $density, bool $forced)
    {
        $calls = [];
        $context = new RenderingContext(320, 240, null, null, null, null, [], null, [], null, static function (\Dom\Element $element) use (&$calls) {
            if ('option' === $element->localName) {
                $calls[] = $element;
            }

            return null;
        });
        $view = (new HtmlBuilder($context))->build($this->html('<select><option selected>Alpha</option><option>Beta</option></select>'));
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertSame('[ Alpha ▾ ]', $lines[0]);
        $session = $view->getSession();
        $select = $session->getDocument()->querySelector('select');
        $a = $select->querySelector('option');
        self::assertSame([], $session->render()->getBounds($a, 'checkmark'));
        self::assertSame([], $calls);
        $session->showPicker($select);
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertStringContainsString('→ Alpha', implode("\n", $lines));
        self::assertStringContainsString('  Beta', implode("\n", $lines));
        self::assertNotEmpty($session->render()->getBounds($a, 'checkmark'));
        self::assertCount(2, $calls);
    }

    #[DataProvider('provideOverrides')]
    public function testAuthorMarksOverrideTheTerminalUserAgent(string $rule, array $expected, Density $density, bool $forced)
    {
        $view = $this->view('<style>'.$rule.'</style><select size="4"><option selected>Alpha</option><option>Beta</option></select>');
        [, $lines] = $this->frame($view, $density, $forced);
        self::assertSame($expected, \array_slice($lines, 0, 2));
    }

    #[DataProvider('provideDensities')]
    public function testNoColorEnvironmentHasTheSameVisibleSelectionCue(Density $density)
    {
        $view = $this->view('<select multiple size="4"><option value="a" selected>Alpha</option><option value="b">Beta</option></select>');
        $media = MediaContext::fromEnvironment(['NO_COLOR' => '1'])->withDensity($density);
        self::assertTrue($media->forcedColors);
        $view->getRoot()->setMediaContext($media);
        $context = new RenderContext(32, 14);
        $raw = $view->getRoot()->render($context);
        self::assertSame('[x] Alpha', rtrim(AnsiUtils::stripAnsiCodes($raw[0])));
        $session = $view->getSession();
        $select = $session->getDocument()->querySelector('select');
        $session->focus($select);
        $session->key(new KeyboardEvent('ArrowDown'));
        $raw = $view->getRoot()->render($context);
        self::assertSame('[ ] Beta', rtrim(AnsiUtils::stripAnsiCodes($raw[1])));
        self::assertMatchesRegularExpression('/\x1b\[(?:[0-9]+;)*1(?:;[0-9]+)*m/', $raw[1]);
        self::assertSame(['a'], $session->getSelectedValues($select));
        $session->key(new KeyboardEvent('Space'));
        $raw = $view->getRoot()->render($context);
        self::assertSame('[x] Beta', rtrim(AnsiUtils::stripAnsiCodes($raw[1])));
        self::assertSame(['a', 'b'], $session->getSelectedValues($select));
    }

    public function testStandaloneCoreStillSuppliesNoDefaultCheckmark()
    {
        $session = (new HtmlRenderer())->createSession('<select size="4"><option selected>Alpha</option><option>Beta</option></select>', new RenderingContext(320, 240));
        $result = $session->render();
        self::assertSame([], $result->getBounds($session->getDocument()->querySelector('option'), 'checkmark'));
        self::assertSame(['Alpha', 'Beta'], array_values(array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text')));
    }

    #[DataProvider('provideProfiles')]
    public function testAuthorGroupAndOptionTypographyOverrideTheTerminalDefaults(Density $density, bool $forced)
    {
        $view = $this->view('<style>optgroup{font-weight:400}option{font-weight:500}</style><select size="4"><optgroup label="Group"><option selected>Alpha</option></optgroup></select>');
        $this->frame($view, $density, $forced);
        $session = $view->getSession();
        $result = $session->render();
        self::assertSame('400', $result->getComputedStyle($session->getDocument()->querySelector('optgroup'))['font-weight']);
        self::assertSame('500', $result->getComputedStyle($session->getDocument()->querySelector('option'))['font-weight']);
    }

    public static function provideDensities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    public static function provideProfiles(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density, false];
            yield $density->value.' forced colors' => [$density, true];
        }
    }

    public static function provideOverrides(): iterable
    {
        foreach (self::provideProfiles() as $name => [$density, $forced]) {
            yield $name.' custom' => ['option::checkmark{content:"*";visibility:visible}', ['*Alpha', '*Beta'], $density, $forced];
            yield $name.' none' => ['option::checkmark{content:none}', ['Alpha', 'Beta'], $density, $forced];
        }
    }

    private function view(string $body): HtmlView
    {
        return (new HtmlBuilder())->build($this->html($body));
    }

    private function html(string $body): string
    {
        return '<style>html,body{margin:0;padding:0}select{width:20ch;height:8lh;padding:0;border:0}</style>'.$body;
    }

    private function frame(HtmlView $view, Density $density, bool $forced): array
    {
        $view->getRoot()->setMediaContext(new MediaContext(32, 14, ColorScheme::Dark, $density, false, $forced));
        $raw = $view->getRoot()->render(new RenderContext(32, 14));

        return [$raw, array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $raw)];
    }
}
