<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\TuiHtml\Tests\Compatibility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HtmlRenderer\Event\KeyboardEvent;
use Symfony\Component\HtmlRenderer\Resource\ResourceLoader;
use Symfony\Component\Tui\Ansi\AnsiUtils;
use Symfony\Component\TuiHtml\Style\Density;

final class RetainedFormStateScenarioTest extends TestCase
{
    #[DataProvider('provideOriginalActions')]
    public function testOriginalFormActionsKeepTheirOwnersValuesAndVisibleControls(string $fixture, Density $density, string $variant, array $options)
    {
        $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', \LIBXML_NOERROR);
        $style = $document->createElement('style');
        $style->textContent = 'html,body { margin:0; padding:0; font-size:16px; line-height:normal; color:default; background-color:transparent }';
        $document->head->prepend($style);
        $owner = $document->querySelector($options['focus']);
        $source = $document->saveHtml();
        [$session, $lines, $unsupported] = DocumentScenario::render($document, new ResourceLoader(), 60, 80, $options + ['density' => $density->value], '#e5e5e5');
        self::assertSame([], $unsupported);
        self::assertSame($document, $session->getDocument());
        self::assertSame($source, $document->saveHtml());
        self::assertSame($owner, $session->getFocusedElement());
        $result = $session->render();
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        if ('css-selectors-forms' === $fixture) {
            $search = $document->getElementById('search');
            $email = $document->getElementById('email');
            $locked = $document->getElementById('locked');
            $plan = $document->getElementById('plan');
            self::assertSame('', $session->getValue($search));
            self::assertSame('ada@example.com', $session->getValue($email));
            self::assertSame('42 (read-only, bold)', $session->getValue($locked));
            self::assertSame('focus-search' === $variant ? 'green' : '#e5e5e5', $result->getComputedStyle($search)['color']);
            self::assertSame('yellow', $result->getComputedStyle($search)['border-top-color']);
            self::assertSame('red', $result->getComputedStyle($email)['border-top-color']);
            self::assertSame('700', $result->getComputedStyle($locked)['font-weight']);
            self::assertSame(['plan-changed' === $variant ? 'Free plan' : 'Pro plan (underlined, selected in the markup)'], $session->getSelectedValues($plan));
            self::assertSame('plan-open' === $variant, [] !== $result->getBounds($plan, 'picker'));
            $markupDefault = $document->querySelector('#plan option[selected]');
            self::assertSame('underline', $result->getComputedStyle($markupDefault)['text-decoration-line']);
            foreach ($document->querySelectorAll('input[type=radio]') as $index => $radio) {
                self::assertSame(3 === $index, $session->isChecked($radio));
                self::assertSame($index < 2 ? 'yellow' : '#e5e5e5', $result->getComputedStyle($radio)['color']);
            }
            self::assertTrue($session->isChecked($document->querySelector('input[type=checkbox]')));
            foreach (['( )', '(•)', '[x]', 'Search…', 'Inside', 'Closed (cyan)'] as $text) {
                self::assertStringContainsString($text, $paint);
            }
            self::assertStringNotContainsString('Hidden', $paint);
            if ('plan-changed' === $variant) {
                self::assertStringContainsString('Free plan', $paint);
            }
        } elseif ('html-input-types' === $fixture) {
            foreach (['Password' => 's3cr3t', 'Date' => '2026-11-05', 'Bad date (red)' => '', 'Time' => '09:30', 'Language' => 'Py'] as $label => $value) {
                self::assertSame($value, $session->getValue($document->querySelector('[aria-label="'.$label.'"]')));
            }
            self::assertSame('7', $session->getValue($owner));
            self::assertSame($result->getComputedStyle($document->querySelector('[aria-label="Date"]'))['color'], $result->getComputedStyle($document->querySelector('[aria-label="Bad date (red)"]'))['color'], 'An invalid default value is sanitized to the empty string.');
            self::assertStringContainsString('••••••', $paint);
            self::assertStringNotContainsString('s3cr3t', $paint);
            self::assertStringContainsString('#2563eb', $paint);
            self::assertStringContainsString('Tell us about you', $paint);
            self::assertNotEmpty($result->getBounds($owner, 'track'));
            self::assertNotEmpty($result->getBounds($owner, 'thumb'));
            $thumb = $result->getBounds($owner, 'thumb')[0];
            $cells = TerminalCellSnapshot::normalize(implode("\r\n", $lines), 60, 80, [229, 229, 229], [0, 0, 0]);
            self::assertSame(['●', [0, 0, 0], [229, 229, 229], '1'], $cells[(int) (($thumb->y + $thumb->height / 2) / 16)][(int) ($thumb->x / 8)]);
        } else {
            self::assertSame(['php'], $session->getSelectedValues($owner));
            self::assertSame(['a'], $session->getSelectedValues($document->querySelector('[aria-label=Tags]')));
            self::assertSame('Ada', $session->getValue($document->getElementById('name')));
            self::assertSame('Analytical engines', $session->getValue($document->getElementById('bio')));
            self::assertSame([], $result->getBounds($owner, 'picker'));
            self::assertSame([], $result->getBounds($document->querySelector('legend')));
            $disabled = $document->querySelector('#lang option[disabled]');
            self::assertNotEmpty($result->getBounds($disabled));
            self::assertGreaterThan(0., $result->getBounds($disabled)[0]->height);
            self::assertTrue($disabled->hasAttribute('disabled'));
            self::assertStringContainsString('Go', $paint);
            foreach (['PHP', 'Rust', 'Analytical engines', 'Details content', 'Saved'] as $text) {
                self::assertStringContainsString($text, $paint);
            }
            self::assertStringNotContainsString('Profile (hidden when condensed)', $paint);
            $session->key(new KeyboardEvent('End'));
            self::assertSame(['rust'], $session->getSelectedValues($owner));
            self::assertSame($owner, $session->getFocusedElement());
            self::assertSame('php', $document->querySelector('#lang option[selected]')->getAttribute('value'));
            self::assertSame($source, $document->saveHtml());
        }
    }

    #[DataProvider('provideDensity')]
    public function testAuthorBoxSizingStillWinsOverTheTerminalControlDefault(Density $density)
    {
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><style>input{box-sizing:border-box;width:5ch;height:3lh;border:1px solid}</style><input type=radio checked><input type=checkbox checked>');
        [$session, $lines] = DocumentScenario::render($document, new ResourceLoader(), 60, 20, ['density' => $density->value], '#e5e5e5');
        foreach ($document->querySelectorAll('input') as $input) {
            self::assertSame('border-box', $session->render()->getComputedStyle($input)['box-sizing']);
            $bounds = $session->render()->getBounds($input)[0];
            self::assertSame(40.0, $bounds->width);
            self::assertSame(48.0, $bounds->height);
        }
        $paint = AnsiUtils::stripAnsiCodes(implode("\n", $lines));
        self::assertStringContainsString('(•)', $paint);
        self::assertStringContainsString('[x]', $paint);
    }

    public static function provideDensity(): iterable
    {
        yield [Density::Regular];
        yield [Density::Condensed];
    }

    public static function provideOriginalActions(): iterable
    {
        foreach (['css-selectors-forms', 'html-input-types', 'forms'] as $fixture) {
            $html = file_get_contents(__DIR__.'/../Fixtures/Compat/'.$fixture.'.html');
            foreach ([Density::Regular, Density::Condensed] as $density) {
                foreach (FixtureVariants::fromHtml($html) as [$variant, $options]) {
                    if (isset($options['focus'])) {
                        yield $fixture.' '.$density->value.' '.$variant => [$fixture, $density, $variant, $options];
                    }
                }
            }
        }
    }
}
