<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Html\Element;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;

final class RetainedEmbeddedMediaTest extends TestCase
{
    private Density $density;

    #[RequiresPhpExtension('gd')]
    #[DataProvider('densities')]
    public function testThePosterOfAVideoAndTheImagesOfObjectsAreDrawn(Density $density)
    {
        $this->density = $density;
        $image = imagecreatetruecolor(16, 16);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 0, 0) ?: 0);
        ob_start();
        imagepng($image);
        $png = 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
        $screen = $this->render('<video poster="'.$png.'" title="Intro">Your browser cannot play it</video><video title="No poster">Fallback</video><video poster="missing.png" title="Broken"></video>', 20);
        $this->assertSame("▀▀\nFallback\n[Broken]", trim($screen), 'Its poster over its fallback content, like a browser that plays videos; else as before.');
        $screen = $this->render('<object data="'.$png.'" type="image/png">Fallback</object><object data="'.$png.'">Untyped</object><object data="report.pdf" type="application/pdf">PDF fallback</object><object data="'.$png.'" type="text/html">HTML</object><embed src="'.$png.'" title="Embedded">', 20);
        $this->assertSame("▀▀\n▀▀\nPDF fallback\nHTML\n▀▀", trim($screen), 'The image an <object> or an <embed> holds, unless its type is another.');
    }

    #[DataProvider('densities')]
    public function testVideoFallbackUsesNormalizedSemanticAlternatives(Density $density)
    {
        $this->density = $density;
        foreach ([
            '<video title="Intro"></video>' => '[Intro]',
            '<video title=""></video>' => '',
            '<video title="   "></video>' => '',
            '<video title="  A   title  "></video>' => '[A title]',
            '<video title="Title" aria-label="Name"></video>' => '[Name]',
            '<video title="Title" aria-label=""></video>' => '',
            '<video title="Title" aria-hidden="true"></video>' => '',
            '<video title="Title"><source src="missing.mp4"><track></video>' => '[Title]',
            '<video title="Title"><strong>Fallback</strong></video>' => 'Fallback',
        ] as $html => $expected) {
            self::assertSame($expected, trim($this->render($html, 40)));
        }
    }

    #[RequiresPhpExtension('gd')]
    #[DataProvider('densities')]
    public function testLiveVideoAlternativesReleaseTheirPreviousPresentation(Density $density)
    {
        $view = (new HtmlBuilder())->build('<video title="One"></video>');
        $view->getRoot()->setMediaContext((new MediaContext(20, 8))->withDensity($density));
        $video = $view->querySelector('video');
        $terminal = new VirtualTerminal(20, 8);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $screen = new ScreenBuffer(20, 8);
        try {
            $tui->start();
            $tui->processRender();
            $screen->write($terminal->consumeOutput());
            self::assertSame('[One]', trim($screen->getScreen()));
            $image = 'data:image/svg+xml,'.rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16"><rect width="16" height="16" fill="red"/></svg>');
            foreach (['title', 'empty-label', 'fallback', 'clear-fallback', 'poster', 'clear-poster'] as $mutation) {
                if ('title' === $mutation) {
                    $video->setAttribute('title', 'Two');
                    $expected = '[Two]';
                } elseif ('empty-label' === $mutation) {
                    $video->setAttribute('aria-label', '');
                    $expected = '';
                } elseif ('fallback' === $mutation) {
                    $video->removeAttribute('aria-label');
                    $video->textContent = 'Fallback';
                    $expected = 'Fallback';
                } elseif ('clear-fallback' === $mutation) {
                    $video->textContent = '';
                    $expected = '[Two]';
                } elseif ('poster' === $mutation) {
                    $video->setAttribute('poster', $image);
                    $expected = '▀▀';
                } else {
                    $video->removeAttribute('poster');
                    $expected = '[Two]';
                }
                $view->getSession()->invalidate();
                $tui->processRender();
                $screen->write($terminal->consumeOutput());
                self::assertSame($expected, trim($screen->getScreen()), $mutation);
                self::assertSame($video, $view->querySelector('video'));
            }
        } finally {
            $tui->stop();
            $view->unmount();
        }
    }

    public static function densities(): iterable
    {
        yield 'spacious' => [Density::Regular];
        yield 'condensed' => [Density::Condensed];
    }

    private function render(string $html, int $columns): string
    {
        $terminal = new VirtualTerminal($columns, 20);
        $tui = new Tui(null, $terminal);
        $view = (new HtmlBuilder())->build($html);
        $view->getRoot()->setMediaContext((new MediaContext($columns, 20))->withDensity($this->density));
        $source = $view->getDocument()->saveHtml();
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $tui->stop();
        self::assertSame($source, $view->getDocument()->saveHtml());
        $view->unmount();
        $screen = new ScreenBuffer($columns, 20);
        $screen->write($terminal->getOutput());

        return implode("\n", array_map('rtrim', explode("\n", $screen->getScreen())));
    }
}
