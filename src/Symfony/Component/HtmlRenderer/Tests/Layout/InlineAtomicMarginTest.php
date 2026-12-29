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
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class InlineAtomicMarginTest extends TestCase
{
    #[DataProvider('cases')]
    public function testAtomicMarginsMatchTheRecordedBrowserLine(array $case, string $css, array $measurements)
    {
        $measurer = new class($measurements) implements TextMeasurerInterface {
            public function __construct(private array $measurements)
            {
            }

            public function measure(string $text, FontStyle $font): TextMetrics
            {
                if (!\array_key_exists($text, $this->measurements)) {
                    throw new \LogicException('Missing recorded font measurement.');
                }

                return new TextMetrics(...$this->measurements[$text]);
            }
        };
        $result = (new HtmlRenderer())->render('<!doctype html><style>'.$css.'</style>'.$case['html'], new RenderingContext(400, 300, $measurer, null, null, new FontStyle('Arial', 16, 24)));
        $section = $result->getDocument()->getElementById($case['id']);
        $origin = $result->getBounds($section)[0];
        foreach (['label', 'after'] as $role) {
            $bounds = $result->getBounds($section->querySelector('.'.$role))[0];
            $actual = [$bounds->x - $origin->x, $bounds->y - $origin->y, $bounds->width, $bounds->height];
            foreach ($actual as $index => $value) {
                $this->assertEqualsWithDelta($case[$role][$index], $value, .02, $case['id'].' '.$role);
            }
        }
    }

    public static function cases(): iterable
    {
        $record = json_decode(file_get_contents(__DIR__.'/../Fixtures/BrowserReference/micro/inline-margins.json'), true, 512, \JSON_THROW_ON_ERROR)['marginCases'];
        foreach ($record['cases'] as $case) {
            yield $case['id'] => [$case, $record['css'], $record['measurements']];
        }
    }
}
