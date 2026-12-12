<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Css;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Render\RenderContext;
use Symfony\Component\TuiHtml\Style\CellSize;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\HtmlBuilderFactory;

final class RetainedMediaViewportTest extends TestCase
{
    #[DataProvider('queriesAndDevices')]
    public function testMediaConditionsFollowGrowingAndShrinkingTerminalViewports(string $query, array $scenes, Density $density, int $scale)
    {
        $view = HtmlBuilderFactory::withoutDocumentSpacing()->build('<!doctype html><style>#probe{--viewport-hit:no}@media '.$query.'{#probe{--viewport-hit:yes}}</style><p id="probe">X</p>');
        $document = $view->getDocument();
        $element = $view->getById('probe');
        $source = $document->saveHtml();
        foreach ([...$scenes, ...array_reverse($scenes)] as $scene) {
            $columns = (int) ($scene['viewport'][0] / 8);
            $view->getRoot()->setMediaContext(new MediaContext($columns, 8)->withDensity($density)->withCellSize(new CellSize(8 * $scale, 16 * $scale)));
            $view->getRoot()->render(new RenderContext($columns, 8));
            $result = $view->getSession()->render();
            self::assertSame($scene['matches'] ? 'yes' : 'no', $result->getComputedStyle($element)['--viewport-hit'], $query.' at '.$columns.' columns');
            self::assertSame($document, $result->getDocument());
            self::assertSame($element, $view->getById('probe'));
            self::assertSame($source, $document->saveHtml());
        }
    }

    public static function queriesAndDevices(): iterable
    {
        $reference = json_decode(file_get_contents(__DIR__.'/../Fixtures/MediaViewportNativeCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        if (8 !== $reference['initialFont']['zeroWidth'] || 16 !== $reference['initialFont']['size']) {
            throw new \LogicException('The native reference must use the terminal profile initial character width.');
        }
        foreach ($reference['queries'] as $query) {
            $scenes = array_values(array_filter($reference['cases'], static fn (array $scene): bool => $scene['query'] === $query));
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach ([1, 2] as $scale) {
                    yield $query.' '.$density->value.' '.$scale => [$query, $scenes, $density, $scale];
                }
            }
        }
    }
}
