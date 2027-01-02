<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Gui\Html;

use Symfony\Component\Gui\Exception\ProtocolException;
use Symfony\Component\Gui\Protocol\HostConnection;
use Symfony\Component\HtmlRenderer\Font\FontStyle;
use Symfony\Component\HtmlRenderer\Font\TextMeasurerInterface;
use Symfony\Component\HtmlRenderer\Font\TextMetrics;

/**
 * Measures text with the fonts of the host, which draws it.
 *
 * Like browsers, it measures words and spaces and adds them up, whatever the
 * line they are in, so that a document needs the size of each of its words
 * once per font. As asking for one takes a round trip to the host, it asks for
 * those that come next in the document at the same time: more of them each
 * time, as a font that needed many words needs more.
 *
 * @internal
 */
final class HostTextMeasurer implements TextMeasurerInterface
{
    private const FIRST_BATCH = 32;
    private const MAX_BATCH = 4096;
    private const MAX_FAMILIES = 16;
    private const MAX_FAMILY_BYTES = 128;
    /** The sizes of words kept, for all fonts */
    private const MAX_WORDS = 100000;

    private int $requestId = 0;
    /** @var array<string, array{ascent: float, descent: float, lineHeight: float, capHeight: float|null, batch: int}> */
    private array $fonts = [];
    /** @var array<string, array<string, float>> */
    private array $words = [];
    private int $wordCount = 0;
    /** @var array<int, array{\WeakReference<\Dom\Document>, string}> The documents measured, with the text their words are of */
    private array $documents = [];
    /** @var list<string> */
    private array $upcoming = [];
    /** @var array<string, int>|null The position of each word in the upcoming ones */
    private ?array $positions = null;
    /** @var array<string, int> The same in lowercase */
    private array $lowercase = [];

    public function __construct(
        private readonly HostConnection $connection,
    ) {
    }

    /**
     * Tells which words will be asked for next.
     */
    public function prepare(\Dom\Document $document): void
    {
        foreach ($this->documents as $id => [$reference]) {
            if (null === $reference->get()) {
                unset($this->documents[$id]);
                $this->positions = null;
            }
        }
        $text = $document->documentElement->textContent ?? '';
        if ($text !== ($this->documents[spl_object_id($document)][1] ?? null)) {
            $this->documents[spl_object_id($document)] = [\WeakReference::create($document), $text];
            $this->positions = null;
        }
    }

    public function measure(string $text, FontStyle $font): TextMetrics
    {
        $key = self::key($font);
        if (!isset($this->fonts[$key])) {
            $this->request($key, $font, ['', ' ']);
        }

        $width = 0.0;
        if ('' !== $text) {
            $spaces = substr_count($text, ' ');
            $width = $spaces * ($this->words[$key][' '] + $font->wordSpacing);
            foreach ($spaces ? explode(' ', $text) : [$text] as $word) {
                if ('' !== $word) {
                    $width += $this->words[$key][$word] ?? $this->fetch($key, $font, $word);
                }
            }
            if (0.0 !== $font->letterSpacing) {
                $width += preg_match_all('/\X/u', $text) * $font->letterSpacing;
            }
        }
        $metrics = $this->fonts[$key];

        return new TextMetrics(max(0.0, $width), $metrics['ascent'], $metrics['descent'], normalLineHeight: $metrics['lineHeight'], capHeight: $metrics['capHeight']);
    }

    /**
     * The font the host draws and measures with.
     *
     * @return array{family: non-empty-list<string>, size: float, weight: int|float, italic?: true, smallCaps?: true}
     */
    public static function describe(FontStyle $font): array
    {
        $families = [];
        foreach (explode(',', $font->family, self::MAX_FAMILIES + 1) as $family) {
            // A name of no font is as long as the document wants, and goes with each text
            if ('' !== ($family = trim($family, " \t\n\r\0\x0B\"'")) && \strlen($family) <= self::MAX_FAMILY_BYTES && \count($families) < self::MAX_FAMILIES) {
                $families[] = $family;
            }
        }

        return ['family' => $families ?: ['sans-serif'], 'size' => round($font->size, 3), 'weight' => $font->weight]
            + ('normal' === $font->style ? [] : ['italic' => true])
            + (\in_array($font->variantCaps, ['small-caps', 'all-small-caps'], true) ? ['smallCaps' => true] : []);
    }

    private static function key(FontStyle $font): string
    {
        return $font->family.'|'.round($font->size, 3).'|'.$font->weight.'|'.$font->style.'|'.$font->variantCaps;
    }

    private function fetch(string $key, FontStyle $font, string $word): float
    {
        $batch = $this->fonts[$key]['batch'];
        $this->fonts[$key]['batch'] = min(self::MAX_BATCH, 2 * $batch);

        $words = [$word];
        $this->index();
        $position = $this->positions[$word] ?? null;
        $transform = null;
        if (null === $position && null !== $position = $this->lowercase[mb_strtolower($word)] ?? null) {
            // The case text-transform gives the words of this font
            $transform = match ($word) {
                mb_strtoupper($word) => mb_strtoupper(...),
                mb_strtolower($word) => mb_strtolower(...),
                default => mb_ucfirst(...),
            };
        }
        if (null !== $position) {
            $added = [$word => true];
            for ($total = \count($this->upcoming); $position < $total && \count($words) < $batch; ++$position) {
                $next = $this->upcoming[$position];
                $next = null === $transform ? $next : $transform($next);
                if (!isset($this->words[$key][$next]) && !isset($added[$next])) {
                    $added[$next] = true;
                    $words[] = $next;
                }
            }
        } elseif (preg_match_all('/\X/u', $word, $matches) > 1) {
            // A word cut or being typed, or the start of one, for the position of a caret: those of its starts come next
            $start = '';
            foreach (\array_slice($matches[0], 0, 64) as $character) {
                if (!isset($this->words[$key][$start .= $character]) && $start !== $word) {
                    $words[] = $start;
                }
            }
        }
        $this->request($key, $font, $words);

        return $this->words[$key][$word];
    }

    /**
     * @param non-empty-list<string> $texts
     */
    private function request(string $key, FontStyle $font, array $texts): void
    {
        if ($this->wordCount > self::MAX_WORDS) {
            $this->words = \array_map(static fn (array $words): array => [' ' => $words[' ']], $this->words);
            $this->wordCount = \count($this->words);
        }

        try {
            $answer = $this->connection->request(['type' => 'measure', 'id' => ++$this->requestId, 'font' => self::describe($font), 'texts' => $texts], 'metrics');
        } catch (ProtocolException $e) {
            if (!$this->connection->isClosed()) {
                throw $e;
            }
            // The window is gone, which stops the application: nothing shows this frame
            $answer = [];
        }
        // Whole pixels above and below the baseline, like browsers: lines of text keep the same distance
        $ascent = round(self::number($answer['ascent'] ?? null));
        $descent = round(self::number($answer['descent'] ?? null));
        $this->fonts[$key] ??= [
            'ascent' => $ascent,
            'descent' => $descent,
            'lineHeight' => $ascent + $descent + self::number($answer['lineGap'] ?? null),
            'capHeight' => isset($answer['capHeight']) ? self::number($answer['capHeight']) : null,
            'batch' => self::FIRST_BATCH,
        ];
        foreach ($texts as $index => $text) {
            $this->words[$key][$text] = self::number($answer['widths'][$index] ?? null);
            ++$this->wordCount;
        }
    }

    private function index(): void
    {
        if (null !== $this->positions) {
            return;
        }
        $this->positions = [];
        foreach ($this->documents as [, $text]) {
            foreach (preg_split('/\s+/u', $text, -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $this->positions[$word] ??= \count($this->positions);
            }
        }
        // Digits alone are integers as keys
        $this->upcoming = \array_map(\strval(...), array_keys($this->positions));
        $this->lowercase = [];
        foreach ($this->upcoming as $position => $word) {
            $this->lowercase[mb_strtolower($word)] ??= $position;
        }
    }

    private static function number(mixed $value): float
    {
        return (\is_int($value) || \is_float($value)) && is_finite($value) ? max(0.0, (float) $value) : 0.0;
    }
}
