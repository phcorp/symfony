<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Tests\Html;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Gui\Html\HostTextMeasurer;
use Symfony\Component\Gui\Protocol\FrameCodec;
use Symfony\Component\Gui\Tests\Fixtures\HostStub;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\RenderSession;

class HostTextMeasurerTest extends TestCase
{
    private HostStub $host;
    private HostTextMeasurer $measurer;

    protected function setUp(): void
    {
        if (!class_exists(RenderSession::class)) {
            $this->markTestSkipped('The HtmlRenderer component is not installed.');
        }
        $this->host = new HostStub(['capabilities' => ['surface']] + HostStub::HELLO);
        $this->measurer = new HostTextMeasurer($this->host->connection);
    }

    public function testTheHostMeasuresWithItsFonts()
    {
        $metrics = $this->measurer->measure('Hello you', new FontStyle('Foo, sans-serif', 16, weight: 700));

        $this->assertSame([72.0, 12.0, 4.0, 16.0], [$metrics->width, $metrics->ascent, $metrics->descent, $metrics->normalLineHeight]);
        $this->assertEquals(['family' => ['Foo', 'sans-serif'], 'size' => 16, 'weight' => 700], $this->host->receive()[0]['font']);
    }

    public function testTheFamiliesOfAFontAreBounded()
    {
        $long = str_repeat('x', 200);

        $this->assertSame(['Foo', 'serif'], HostTextMeasurer::describe(new FontStyle($long.', "Foo", serif', 16))['family']);
        $this->assertSame(['sans-serif'], HostTextMeasurer::describe(new FontStyle($long, 16))['family']);
        $this->assertCount(16, HostTextMeasurer::describe(new FontStyle(implode(',', range(1, 5000)), 16))['family']);
    }

    public function testSpacingIsAddedToTheWidthsOfTheHost()
    {
        $this->assertSame(16.0 + 2 * 3, $this->measurer->measure('ab', new FontStyle('serif', 16, letterSpacing: 3))->width);
        $this->assertSame(24.0 + 5, $this->measurer->measure('a b', new FontStyle('serif', 16, wordSpacing: 5))->width);
    }

    public function testTextIsMeasuredOnce()
    {
        $font = new FontStyle('serif', 16);
        $this->measurer->measure('one two', $font);
        $this->host->receive();

        $this->measurer->measure('two one two', $font);

        $this->assertSame([], $this->host->receive());
    }

    public function testTheNextWordsOfTheDocumentAreMeasuredAtTheSameTime()
    {
        $words = \array_map(static fn (int $i): string => 'word'.$i, range(1, 2000));
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><p>'.implode(' ', $words));
        $this->measurer->prepare($document);
        $font = new FontStyle('serif', 16);

        foreach ($words as $word) {
            $this->assertSame(8.0 * \strlen($word), $this->measurer->measure($word, $font)->width);
        }

        $this->assertLessThanOrEqual(8, \count($this->host->receive()), 'For 2000 words');
    }

    public function testWordsOfTransformedTextAreMeasuredTogetherToo()
    {
        $this->measurer->prepare(\Dom\HTMLDocument::createFromString('<!DOCTYPE html><p>one two three'));
        $font = new FontStyle('serif', 16);
        $this->measurer->measure('ONE', $font);
        $this->host->receive();

        $this->measurer->measure('TWO THREE', $font);

        $this->assertSame([], $this->host->receive());
    }

    public function testAnAnswerThatDoesNotFollowTheProtocolMeasuresNothing()
    {
        $host = new HostStub();
        fwrite((new \ReflectionProperty($host, 'stream'))->getValue($host), FrameCodec::encode(['type' => 'metrics', 'id' => 1, 'ascent' => 'x', 'widths' => [null, -5]]));

        $metrics = (new HostTextMeasurer($host->connection))->measure(' ', new FontStyle('serif', 16));

        $this->assertSame([0.0, 0.0], [$metrics->width, $metrics->ascent]);
    }

    public function testNothingIsMeasuredOnceTheWindowIsGone()
    {
        $host = new HostStub();
        fclose((new \ReflectionProperty($host, 'stream'))->getValue($host));

        $this->assertSame(0.0, (new HostTextMeasurer($host->connection))->measure('a', new FontStyle('serif', 16))->width);
    }
}
