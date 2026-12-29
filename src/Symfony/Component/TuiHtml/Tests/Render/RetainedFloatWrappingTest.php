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
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedFloatWrappingTest extends TestCase
{
    #[DataProvider('cases')]
    public function testFloatRowsApplyContainingBlockPaddingAndKeepTheOriginalSource(Density $density, string $html, int $columns, int $rows, array $expected)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setMediaContext(new MediaContext()->withDensity($density));
        $document = $view->getDocument();
        $source = $document->saveHtml();
        $terminal = new VirtualTerminal($columns, $rows);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        try {
            $tui->processRender();
            $screen = new ScreenBuffer($columns, $rows);
            $screen->write($terminal->consumeOutput());
            $lines = \array_map(static fn (array $row): string => rtrim(implode('', array_column($row, 'char'))), $screen->getCells());
            $this->assertSame($expected, \array_slice($lines, 0, \count($expected)));
            $this->assertSame(array_fill(0, $rows - \count($expected), ''), \array_slice($lines, \count($expected)));
            $this->assertSame($document, $view->getSession()->getDocument());
            $this->assertSame($source, $document->saveHtml());
        } finally {
            $view->unmount();
            $tui->stop();
        }
    }

    public static function cases(): iterable
    {
        $text = 'aa bb cc dd ee ff gg hh<br>ii jj kk ll mm nn oo pp<br>q r';
        $cases = [
            'list padding' => ['<style>.f { float: left; width: 4ch; height: 6 } ul { margin: 0; padding: 0 0 0 2ch } li { text-align: justify }</style><div class="f">F</div><ul><li>'.$text.'</li></ul>', 20, 8, ['F  • aa  bb cc dd ee', '     ff gg hh', '     ii  jj kk ll mm', '     nn oo pp', '     q r']],
            'hanging indent' => ['<style>.f { float: left; width: 6ch; height: 6 } p { margin: 0; text-align: justify; text-indent: -3ch; padding-left: 3ch }</style><div class="f">F</div><p>'.$text.'</p>', 20, 8, ['F   aa  bb  cc dd ee', '       ff gg hh', '       ii  jj  kk ll', '       mm nn oo pp', '       q r']],
            'wide float marker' => ['<div style="float: left; width: 30ch; height: 2">F</div><p>x</p><ul style="padding-left: 4ch; list-style: disc"><li>URL dispatcher</li></ul>', 40, 3, ['F                              x', '                             • URL', '    dispatcher']],
            'wide float linked marker' => ['<div style="float: left; width: 30ch; height: 2">F</div><p>x</p><ul style="padding-left: 4ch; list-style: disc"><li><a href="#">URL dispatcher</a></li></ul>', 40, 3, ['F                              x', '                             • URL', '    dispatcher']],
        ];
        $text = 'aa bb cc dd ee ff gg hh ii jj kk ll mm nn oo';
        $cases['last line right'] = ['<style>.f { float: left; width: 3ch; height: 2 } p { margin: 0; text-align: justify; text-align-last: right }</style><div class="f">F</div><p>'.$text.'</p>', 20, 8, ['F   aa  bb  cc dd ee', '    ff  gg  hh ii jj', '      kk ll mm nn oo']];
        $cases['last line justified'] = ['<style>.f { float: left; width: 3ch; height: 2 } p { margin: 0; text-align: justify; text-align-last: justify }</style><div class="f">F</div><p>'.$text.'</p>', 20, 8, ['F   aa  bb  cc dd ee', '    ff  gg  hh ii jj', 'kk   ll   mm  nn  oo']];
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach ($cases as $name => $case) {
                yield $density->value.' '.$name => [$density, ...$case];
            }
        }
    }
}
