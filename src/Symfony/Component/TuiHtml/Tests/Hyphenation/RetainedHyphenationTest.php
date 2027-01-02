<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Hyphenation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Hyphenation\HyphenatorInterface;
use Symfony\Component\HtmlRenderer\RenderingContext;
use Symfony\Component\Tui\Terminal\ScreenBuffer;
use Symfony\Component\Tui\Terminal\VirtualTerminal;
use Symfony\Component\Tui\Tui;
use Symfony\Component\TuiHtml\Html\HtmlBuilder;
use Symfony\Component\TuiHtml\Html\HtmlView;
use Symfony\Component\TuiHtml\Render\TerminalTextMeasurer;
use Symfony\Component\TuiHtml\Style\Density;
use Symfony\Component\TuiHtml\Style\MediaContext;
use Symfony\Component\TuiHtml\Tests\Fixtures\WordListHyphenator;

final class RetainedHyphenationTest extends TestCase
{
    private const PARAGRAPH = '<p lang="en" style="hyphens: auto">Automatic hyphenation breaks extraordinarily long words.</p>';

    public function testWordsWrapWholeWithoutAHyphenator()
    {
        $this->assertSame(['Automatic', 'hyphenation', 'breaks', 'extraordinarily', 'long words.'], $this->draw(self::PARAGRAPH, 15));
    }

    #[DataProvider('provideWidths')]
    public function testAHyphenatorBreaksTheWordsOfTheLanguage(int $columns, array $lines)
    {
        $this->assertSame($lines, $this->draw(self::PARAGRAPH, $columns, WordListHyphenator::forFixtures()));
    }

    public static function provideWidths(): iterable
    {
        yield 'narrow' => [10, ['Automatic', 'hyphen-', 'ation', 'breaks ex-', 'traordi-', 'narily', 'long', 'words.']];
        yield 'medium' => [40, ['Automatic hyphenation breaks extraordi-', 'narily long words.']];
        yield 'wide' => [80, ['Automatic hyphenation breaks extraordinarily long words.']];
    }

    public function testATextWithoutALanguageOrADictionaryWrapsWhole()
    {
        $hyphenator = WordListHyphenator::forFixtures();
        $lines = ['Automatic', 'hyphenation', 'breaks', 'extraordinarily', 'long words.'];

        $this->assertSame($lines, $this->draw('<p style="hyphens: auto">Automatic hyphenation breaks extraordinarily long words.</p>', 15, $hyphenator));
        $this->assertSame([], $hyphenator->asked, 'Not without a language.');
        $this->assertSame($lines, $this->draw('<p lang="nl" style="hyphens: auto">Automatic hyphenation breaks extraordinarily long words.</p>', 15, $hyphenator));
        $this->assertContains(['extraordinarily', 'nl'], $hyphenator->asked, 'Asked, a language it has no dictionary for.');
    }

    public function testTheLanguageIsInheritedAndTaggedInLowercase()
    {
        $hyphenator = WordListHyphenator::forFixtures();
        $this->draw('<div lang="de-CH"><p style="hyphens: auto">Änderungsmöglichkeiten <span lang="FR">développement <b lang="en">hyphenation</b> informatique</span> Silbentrennung</p></div>', 12, $hyphenator);

        $this->assertEqualsCanonicalizing([
            ['Änderungsmöglichkeiten', 'de-ch'], ['Silbentrennung', 'de-ch'],
            ['développement', 'fr'], ['informatique', 'fr'],
            ['hyphenation', 'en'],
        ], $hyphenator->asked);
    }

    public function testAccentedWordsBreakBetweenCharacters()
    {
        $html = '<p lang="de" style="hyphens: auto">Änderungsmöglichkeiten</p><p lang="fr" style="hyphens: auto">développement</p>';

        $this->assertSame(['Änderungs-', 'möglichkei-', 'ten', 'développe-', 'ment'], $this->draw($html, 11, WordListHyphenator::forFixtures()));
    }

    public function testAddressesAndOverlongWordsAreNotHyphenated()
    {
        $hyphenator = WordListHyphenator::forFixtures();
        $long = str_repeat('a', 120);
        $this->draw('<p lang="en" style="hyphens: auto">https://example.com/extraordinarily www.example.org/hyphenation mailto:someone@example.com someone@extraordinarily.example (see:https://example.com/hyphenation) josé@extraordinarily.example '.$long.' example</p>', 40, $hyphenator);

        $this->assertSame([['example', 'en']], $hyphenator->asked, 'Only the word on its own.');
    }

    public function testBreaksOutsideTheWordAreIgnored()
    {
        $hyphenator = new class implements HyphenatorInterface {
            public function hyphenate(string $word, string $language): array
            {
                return [-1, 0, 99, 5, 5, 3];
            }
        };

        $this->assertSame(['Wonde-', 'rful'], $this->draw('<p lang="en" style="hyphens: auto">Wonderful</p>', 6, $hyphenator));
    }

    public function testTheHyphenatorIsAskedOnceAWordAndLanguage()
    {
        $hyphenator = WordListHyphenator::forFixtures();
        $view = $this->build('<p lang="en" style="hyphens: auto">hyphenation hyphenation</p><p lang="en" style="hyphens: auto">hyphenation</p>', $hyphenator);
        foreach ([10, 20, 10] as $columns) {
            $this->drawView($view, $columns);
        }

        $this->assertSame([['hyphenation', 'en']], $hyphenator->asked);
    }

    public function testHyphenatedPaintingPreservesTheSourceDocument()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $dictionary = WordListHyphenator::forFixtures();
            $view = $this->build('<p id="p" lang="en" style="hyphens: auto">Automatic hyphenation breaks extraordinarily long words.</p>', $dictionary);
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $document = $view->getDocument();
            $paragraph = $view->querySelector('#p');
            $source = $document->saveHtml();
            $expected = ['Automatic', 'hyphen-', 'ation', 'breaks ex-', 'traordi-', 'narily', 'long', 'words.'];
            $this->assertSame($expected, $this->drawView($view, 10));
            $this->assertSame($document, $view->getSession()->getDocument());
            $this->assertSame($paragraph, $view->querySelector('#p'));
            $this->assertSame('Automatic hyphenation breaks extraordinarily long words.', $paragraph->textContent);
            $this->assertSame($source, $document->saveHtml());
            $painted = [];
            foreach ($view->getSession()->render()->getDisplayList() as $operation) {
                if ('text' === $operation['type']) {
                    $painted[] = $operation['text'];
                }
            }
            $this->assertSame($expected, $painted);
            $this->assertContains(['extraordinarily', 'en'], $dictionary->asked);
        }
    }

    public function testEmbeddedDocumentsUseTheirConfiguredHyphenator()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            $dictionary = WordListHyphenator::forFixtures();
            $childHtml = '<p lang="en" style="hyphens: auto">hyphenation</p>';
            $view = $this->build('<iframe style="width:8ch;height:4lh;border:0" srcdoc="'.htmlspecialchars($childHtml, \ENT_QUOTES).'"></iframe>', $dictionary);
            $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
            $source = $view->getDocument()->saveHtml();
            $this->assertSame(['hyphen-', 'ation'], $this->drawView($view, 20));
            $child = $view->getSession()->getEmbeddedSession($view->querySelector('iframe'));
            $this->assertNotNull($child);
            $this->assertSame($dictionary, $child->getContext()->hyphenator);
            $this->assertSame('hyphenation', $child->getDocument()->querySelector('p')->textContent);
            $this->assertSame([['hyphenation', 'en']], $dictionary->asked);
            $this->assertSame($source, $view->getDocument()->saveHtml());
        }
    }

    public function testEmergencyWrappingRetainsAuthoredHyphensAndTheRemainingLineSpace()
    {
        foreach ([Density::Regular, Density::Condensed] as $density) {
            foreach (['auto', 'manual', 'none'] as $hyphens) {
                $dictionary = WordListHyphenator::forFixtures();
                $view = $this->build('<p lang="en" style="hyphens: '.$hyphens.';overflow-wrap:anywhere">Automatic hyphenation breaks super&shy;califragilistic words.</p>', $dictionary);
                $view->getRoot()->setMediaContext(MediaContext::fromEnvironment()->withDensity($density));
                $source = $view->getDocument()->saveHtml();
                $this->assertSame('none' === $hyphens ? ['Automatic', 'hyphenation', 'breaks', 'supercalifra', 'gilistic', 'words.'] : ['Automatic', 'hyphenation', 'breaks', 'super-', 'califragilis', 'tic words.'], $this->drawView($view, 12));
                $this->assertSame($source, $view->getDocument()->saveHtml());
                if ('auto' !== $hyphens) {
                    $this->assertSame([], $dictionary->asked);
                } else {
                    $this->assertContains(['hyphenation', 'en'], $dictionary->asked);
                }
            }
        }
    }

    private function draw(string $html, int $columns, ?HyphenatorInterface $hyphenator = null): array
    {
        return $this->drawView($this->build($html, $hyphenator), $columns);
    }

    private function build(string $html, ?HyphenatorInterface $hyphenator): HtmlView
    {
        $metrics = new TerminalTextMeasurer();
        $ua = file_get_contents(\dirname(__DIR__, 2).'/Html/Resources/ua.css');
        $builder = new HtmlBuilder(new RenderingContext(640, 384, $metrics, null, null, new FontStyle('monospace', 16, 16), [], '*{box-sizing:border-box}'.$ua, [], $hyphenator));

        return $builder->build($html);
    }

    private function drawView(HtmlView $view, int $columns): array
    {
        $terminal = new VirtualTerminal($columns, 20);
        $tui = new Tui(null, $terminal);
        $view->mount($tui);
        $tui->start();
        $tui->processRender();
        $tui->stop();
        $view->unmount();
        $screen = new ScreenBuffer($columns, 20);
        $screen->write($terminal->getOutput());

        return array_values(array_filter(\array_map(rtrim(...), explode("\n", $screen->getScreen())), static fn (string $line) => '' !== $line));
    }
}
