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

final class FlexCrossAxisTest extends TestCase
{
    #[DataProvider('provideCrossAxes')]
    public function testHorizontalCrossAxesPreserveFlexRelativeAndLogicalAlignment(string $html, array $expected, ?string $alignment)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 240, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $document = $session->getDocument();
        $child = $document->getElementById('child');
        $source = $document->saveHtml();
        $result = $session->render();
        $bounds = $result->getBounds($child)[0];
        $this->assertEquals($expected, [$bounds->x, $bounds->y, $bounds->width, $bounds->height]);
        $this->assertSame($alignment, $result->getComputedStyle($child)['align-self'] ?? null);
        $this->assertSame($child, $document->getElementById('child'));
        $this->assertSame($source, $document->saveHtml());
    }

    #[DataProvider('provideLines')]
    public function testWrappedLineGroupsKeepLogicalAndFlexRelativeContentAlignment(string $html, array $expected)
    {
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 240, null, null, null, new FontStyle('monospace', 16, 16), [], ''));
        $result = $session->render();
        $bounds = [];
        foreach ($session->getDocument()->querySelectorAll('#host > div') as $child) {
            $box = $result->getBounds($child)[0];
            $bounds[] = [$box->x, $box->y, $box->width, $box->height];
        }
        foreach ($expected as $index => $box) {
            foreach ($box as $axis => $value) {
                $this->assertEqualsWithDelta($value, $bounds[$index][$axis], 1 / 64);
            }
        }
    }

    public static function provideLines(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/FlexCrossAxisLineCases.json'), true, flags: \JSON_THROW_ON_ERROR) as $case) {
            yield $case['name'] => [$case['html'], $case['allBounds']];
        }
    }

    public static function provideCrossAxes(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/FlexCrossAxisCases.json'), true, flags: \JSON_THROW_ON_ERROR) as $case) {
            yield $case['name'] => [$case['html'], $case['bounds'], $case['align']];
        }
    }
}
