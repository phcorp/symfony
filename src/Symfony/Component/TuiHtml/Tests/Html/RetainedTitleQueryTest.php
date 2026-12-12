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
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Style\ColorScheme;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedTitleQueryTest extends TestCase
{
    private const HTML = '<style>
  .row { display: flex }
  button:hover { color: red }
  .row:hover { font-weight: bold }
</style>
<main>
  <p id="intro" title="The introduction">Intro</p>
  <div class="row" title="Actions"><button id="save">Save</button><button id="off" disabled>Off</button></div>
  <label><input type="checkbox" id="box"> Box</label>
  <details id="more"><summary>More</summary><p>Hidden</p></details>
</main>';
    private array $mounted = [];

    #[DataProvider('densities')]
    public function testTitlesComposeTheNativeCellQueryWithTheClosestSourceAncestor(Density $density)
    {
        [$view] = $this->mount(self::HTML, $density, 50, 12);
        $titleAt = static fn (int $row, int $column): ?string => $view->elementAt($row, $column)?->closest('[title]')?->getAttribute('title');
        $cache = $view->getRoot()->getCurrentRenderCache();
        self::assertNotNull($cache);
        self::assertSame('The introduction', $titleAt(0, 0));
        self::assertSame('Actions', $titleAt(1, 2));
        self::assertNull($titleAt(50, 0));
        self::assertSame($view->getById('save'), $view->elementAt(1, 2));
        $save = $view->getById('save');
        $save->setAttribute('title', '');
        self::assertSame('', $titleAt(1, 2));
        $save->setAttribute('title', 'Save now');
        self::assertSame('Save now', $titleAt(1, 2));
        $save->removeAttribute('title');
        self::assertSame('Actions', $titleAt(1, 2));
        self::assertSame($cache, $view->getRoot()->getCurrentRenderCache());
    }

    public static function densities(): iterable
    {
        foreach (Density::cases() as $density) {
            yield $density->value => [$density];
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->mounted as [$view, $tui]) {
            $view->unmount();
            $tui->stop();
        }
    }

    private function mount(string $html, Density $density, int $columns = 40, int $rows = 8): array
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build($html);
        $view->getRoot()->setDensity($density)->setMediaContext(new MediaContext($columns, $rows, ColorScheme::Dark, $density));
        $tui = new Tui(null, new VirtualTerminal($columns, $rows));
        $view->mount($tui);
        $this->mounted[] = [$view, $tui];
        $tui->start();
        $tui->processRender();

        return [$view, $tui];
    }
}
