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
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;

class CanvasPropagationReferenceTest extends TestCase
{
    public function testAnEmptyBodyBackgroundReachesTheViewportCanvas()
    {
        $directory = __DIR__.'/../Fixtures/BrowserReference/micro';
        $html = file_get_contents($directory.'/ua-empty-canvas.html');
        $reference = json_decode(file_get_contents($directory.'/ua-empty-canvas.json'), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame($reference['sourceSha256'], hash('sha256', $html));
        $this->assertSame($reference['screenshotSha256'], hash_file('sha256', $directory.'/ua-empty-canvas.png'));
        $result = (new HtmlRenderer())->render($html, new RenderingContext(400, 300, null, null, null, new FontStyle('Times', 16, 18)));
        foreach ($reference['probes'] as $probe) {
            $this->assertSame($probe['rgba'], SolidPaintSampler::sample($result->getDisplayList(), ...$probe['point']));
        }
    }
}
