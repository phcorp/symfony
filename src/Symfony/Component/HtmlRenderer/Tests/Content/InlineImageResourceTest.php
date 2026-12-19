<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Tests\Content;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\HtmlRenderer;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;

#[RequiresPhpExtension('gd')]
final class InlineImageResourceTest extends TestCase
{
    public function testRepeatedAddressesShareOneDecodedResourceAndRetainDistinctOwners()
    {
        $html = '<p id="p">'.str_repeat('<a href="/"><img src="'.self::png(16, 16).'" alt="i"></a>', 3).'</p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 256));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $images = [];
        $walk = static function ($fragment) use (&$walk, &$images): void {
            if (null !== $fragment->image) {
                $images[] = $fragment;
            }
            foreach ($fragment->children as $child) {
                $walk($child);
            }
        };
        $walk($result->getLayout());
        self::assertCount(3, $images);
        self::assertSame($images[0]->image, $images[2]->image);
        self::assertNotSame($images[0]->node, $images[2]->node);
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testTheOriginalFiveLargeImagesExhaustTheDocumentPixelBudget()
    {
        $html = '<p id="p">'.implode('', array_map(static fn (int $i) => '<a href="/"><img src="'.self::png(2048, 2048 - $i).'" alt="big'.$i.'"></a>', range(1, 5))).'</p>';
        // The viewport is tall enough to show every image, so that no alternative text is outside it
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 10000));
        $result = $session->render();
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        self::assertCount(4, $images);
        $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
        self::assertStringNotContainsString('big4', $text);
        self::assertStringContainsString('big5', $text);
        self::assertCount(5, iterator_to_array($session->getDocument()->querySelectorAll('img')));
    }

    public function testTheOriginalGeneratedAddressesAreReadOnceAcrossSchemeChangesAndRemainBounded()
    {
        $png = base64_decode(substr(self::png(16, 16), 22));
        $loads = [];
        $loader = new ResourceLoader(static function (string $href) use ($png, &$loads): string {
            $loads[$href] = ($loads[$href] ?? 0) + 1;

            return $png;
        });
        $rules = implode(' ', array_map(static fn (int $i) => '.i'.$i.'::before { content: url(i'.$i.'.png) }', range(1, 300)));
        $html = '<style>'.$rules.'</style>'.implode('', array_map(static fn (int $i) => '<p class="i'.$i.'">x</p>', range(1, 300)));
        $context = new RenderingContext(160, 6400, null, $loader);
        $session = (new HtmlRenderer())->createSession($html, $context);
        $source = $session->getDocument()->saveHtml();
        $first = $session->render();
        $session->setContext(new RenderingContext(160, 6400, null, $loader, null, null, ['prefers-color-scheme' => 'dark']));
        $next = $session->render();
        self::assertCount(256, $loads);
        self::assertSame([1], array_values(array_unique($loads)));
        foreach ([$first, $next] as $result) {
            self::assertCount(256, array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        }
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testAuthorPrivateUseCharactersCannotReferenceAnotherImage()
    {
        $png = self::png(16, 16);
        $html = '<style>.x::before { content: "\\100000\\100001" attr(data-x) }</style><p>hi <a href="#"><img src="'.$png.'" alt="i"></a> <a href="#"><img src="bad" alt="&#x100000;&#x100001;"></a> <span class="x" data-x="&#x100000;">t</span></p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 256));
        $source = $session->getDocument()->saveHtml();
        $result = $session->render();
        $images = array_values(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        self::assertCount(1, $images);
        self::assertSame(base64_decode(substr($png, 22)), $images[0]['data']);
        $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
        self::assertStringContainsString("\u{100000}\u{100001}", $text);
        self::assertSame("\u{100000}\u{100001}", $session->getDocument()->querySelector('img[src="bad"]')->getAttribute('alt'));
        self::assertSame($source, $session->getDocument()->saveHtml());
    }

    public function testHiddenImagesDoNotRequireAReadUntilTheirOwnerIsDrawn()
    {
        $original = '<style>.hidden { display: none; background: url('.self::png(16, 16).') } p::before { content: url('.self::png(16, 8).') }</style><div class="hidden">x</div><p>text</p>';
        $originalSession = (new HtmlRenderer())->createSession($original, new RenderingContext(320, 256));
        $originalResult = $originalSession->render();
        $images = array_values(array_filter($originalResult->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        self::assertCount(1, $images);
        self::assertSame(base64_decode(substr(self::png(16, 8), 22)), $images[0]['data']);
        self::assertSame([], $originalResult->getBounds($originalSession->getDocument()->querySelector('.hidden')));
        $loads = [];
        $png = base64_decode(substr(self::png(16, 16), 22));
        $loader = new ResourceLoader(static function (string $href) use (&$loads, $png): string {
            $loads[] = $href;

            return $png;
        });
        $html = '<style>.hidden { display: none; background: url(hidden.png) } p::before { content: url(drawn.png) }</style><div id="hidden" class="hidden">x</div><p>text</p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 256, null, $loader));
        $hidden = $session->getDocument()->querySelector('#hidden');
        $session->render();
        self::assertSame(['drawn.png'], $loads);
        $hidden->removeAttribute('class');
        $hidden->setAttribute('style', 'background:url(hidden.png)');
        $session->invalidate();
        $session->render();
        self::assertSame(['drawn.png', 'hidden.png'], $loads);
        self::assertSame($hidden, $session->getDocument()->querySelector('#hidden'));
    }

    public function testSourceAlternativesRemainSemanticDataWithoutAParagraphWidget()
    {
        $html = '<p id="p">Go <a href="/home"><img src="'.self::png(16, 16).'" alt="home"> Home</a>, 􀀀not an image</p>';
        $session = (new HtmlRenderer())->createSession($html, new RenderingContext(320, 256));
        $document = $session->getDocument();
        $image = $document->querySelector('img');
        $source = $document->saveHtml();
        $result = $session->render();
        self::assertSame('home', $image->getAttribute('alt'));
        self::assertStringContainsString("\u{100000}not an image", $document->querySelector('#p')->textContent);
        self::assertCount(1, array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'image' === $op['type']));
        self::assertSame($image, $document->querySelector('img'));
        self::assertSame($source, $document->saveHtml());
    }

    public function testSvgTitlesRemainSourceMetadataRatherThanInventedVisibleText()
    {
        foreach (['<svg><title>empty</title></svg>', '<svg viewBox="0 0 24 24"><title>close</title><path d="M4 4 L20 20" stroke="currentColor"/></svg>'] as $svg) {
            $session = (new HtmlRenderer())->createSession('<p>a <a href="/">'.$svg.' link</a></p>', new RenderingContext(320, 256));
            $document = $session->getDocument();
            $title = $document->querySelector('svg title');
            $source = $document->saveHtml();
            $result = $session->render();
            $text = implode('', array_column(array_filter($result->getDisplayList()->getOperations(), static fn (array $op): bool => 'text' === $op['type']), 'text'));
            self::assertStringContainsString('link', $text);
            self::assertStringNotContainsString($title->textContent, $text);
            self::assertSame($source, $document->saveHtml());
            self::assertSame($title, $document->querySelector('svg title'));
            self::assertNotEmpty($result->getBounds($document->querySelector('svg')));
        }
    }

    private static function png(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, $width - 1, intdiv($height, 2) - 1, imagecolorallocate($image, 255, 0, 0) ?: 0);
        imagefilledrectangle($image, 0, intdiv($height, 2), $width - 1, $height - 1, imagecolorallocate($image, 0, 0, 255) ?: 0);
        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }
}
