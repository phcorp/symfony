<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\BrowserReference;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;

class RecordedTextMeasurerTest extends TestCase
{
    public function testMissingMeasurementsAreNotApproximated()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Chrome did not record typography');
        (new RecordedTextMeasurer([]))->measure('missing', new FontStyle('Arial'));
    }

    public function testRecordedNormalHeightDoesNotChangeTheGlyphMetrics()
    {
        $font = new FontStyle('Arial', 16, 24);
        $key = '["arial",16,400,"ltr","normal",0,0]';
        $metrics = (new RecordedTextMeasurer([$key => ['M' => [13.328125, 14, 3]]], [$key => ['lineHeight' => 18]]))->measure('M', $font);
        $this->assertSame(18.0, $metrics->normalLineHeight);
        $this->assertSame(13.328125, $metrics->width);
        $this->assertSame(14.0, $metrics->ascent);
        $this->assertSame(3.0, $metrics->descent);
    }

    public function testRecordedEmBoxIsReplayed()
    {
        $font = new FontStyle('Times', 16, 18);
        $key = '["times",16,400,"ltr","normal",0,0]';
        $measurements = [$key => ['base' => [28.4375, 14, 4, 12, 4], 'x' => [8, 14, 4]]];
        $measurer = new RecordedTextMeasurer($measurements, [$key => ['lineHeight' => 18]], emBoxes: true);
        $this->assertSame([12.0, 4.0], $measurer->measureEmBox('base', $font));
        $this->assertSame(28.4375, $measurer->measure('base', $font)->width);
        $this->assertNull($measurer->measureEmBox('x', $font));

        // Recorded for another case that shares the measurements
        $this->assertNull(new RecordedTextMeasurer($measurements, [$key => ['lineHeight' => 18]])->measureEmBox('base', $font));
    }

    public function testMissingNormalHeightCannotBecomeAGuessedRatio()
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('did not record a normal line height');
        (new RecordedTextMeasurer(['["arial",16,400,"ltr","normal",0,0]' => ['M' => [13, 14, 3]]]))->measure('M', new FontStyle('Arial', 16, 24));
    }
}
