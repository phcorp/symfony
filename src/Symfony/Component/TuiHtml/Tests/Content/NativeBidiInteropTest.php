<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Content;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\Tui\Ansi\Bidi;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\Tui\Widget\EditorWidget;
use Symfony\Component\Tui\Widget\InputWidget;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

#[RequiresPhpExtension('intl')]
final class NativeBidiInteropTest extends TestCase
{
    #[DataProvider('provideWidgets')]
    public function testEmbeddedNativeVisualCellsAreNotReorderedTwice(string $kind, Density $density)
    {
        Bidi::setEnabled(true);
        try {
            $view = (new HtmlBuilder())->build('<app-widget id="slot" style="display:block;width:40ch"></app-widget>');
            $slot = $view->getById('slot');
            if ('input' === $kind) {
                $native = new InputWidget();
                $native->setValue('שלום world');
            } else {
                $native = new EditorWidget();
                $native->setText("abc\nשלום (עולם) 12");
            }
            $view->getNativeContentRegistry()->register($slot, $native);
            $view->getRoot()->setMediaContext(new MediaContext(40, 12, ColorScheme::Dark, $density));
            $lines = array_map(static fn (string $line): string => rtrim(AnsiUtils::stripAnsiCodes($line)), $view->getRoot()->render(new RenderContext(40, 12)));
            if ('input' === $kind) {
                self::assertSame('>  world םולש', $lines[0]);
                self::assertSame('שלום world', $native->getValue());
            } else {
                self::assertSame('abc', $lines[1]);
                self::assertSame('12 (םלוע) םולש', $lines[2]);
                self::assertSame("abc\nשלום (עולם) 12", $native->getText());
            }
            self::assertSame($slot, $view->getById('slot'));
        } finally {
            Bidi::setEnabled(null);
        }
    }

    public static function provideWidgets(): iterable
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            yield 'input '.$density->value => ['input', $density];
            yield 'editor '.$density->value => ['editor', $density];
        }
    }
}
