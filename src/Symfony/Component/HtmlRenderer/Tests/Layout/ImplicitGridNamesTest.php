<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Layout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

final class ImplicitGridNamesTest extends TestCase
{
    #[DataProvider('cases')]
    public function testNamedPlacementsCreateTheMeasuredImplicitTracks(string $html, array $expected, float $width, float $height, int $dpr)
    {
        $session = new HtmlRenderer()->createSession($html, new RenderingContext($width, $height, null, null, null, new FontStyle('monospace', 16, 16), ['resolution' => $dpr.'dppx']));
        $result = $session->render();
        foreach (['ref', 'item'] as $index => $id) {
            $element = $session->getDocument()->getElementById($id);
            $this->assertNotNull($element);
            $bounds = $result->getViewportBounds($element);
            $this->assertNotNull($bounds);
            $this->assertSame(\array_map(\floatval(...), $expected[$index]), [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        }
    }

    public static function cases(): iterable
    {
        $data = json_decode(file_get_contents(__DIR__.'/ImplicitGridNamesCases.json'), true, 512, \JSON_THROW_ON_ERROR);
        foreach ($data['cases'] as $case) {
            foreach ([[390.0, 844.0], [768.0, 1024.0], [1440.0, 900.0]] as [$width, $height]) {
                foreach ([1, 2] as $dpr) {
                    yield $case['name'].' '.$width.' '.$dpr => [$case['html'], $case['rects'], $width, $height, $dpr];
                }
            }
        }
    }
}
