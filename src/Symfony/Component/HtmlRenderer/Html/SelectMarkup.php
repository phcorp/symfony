<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Html;

use Symfony\Component\HtmlRenderer\Exception\LengthException;

/** @internal */
final class SelectMarkup
{
    private \SplObjectStorage $templates;
    private int $bytes = 0;

    public function __construct(private readonly int $maxBytes)
    {
        $this->templates = new \SplObjectStorage();
    }

    /** @return array{string, ?string} */
    public static function prepare(string $html): array
    {
        static $richOptions;
        $richOptions ??= null !== \Dom\HTMLDocument::createFromString('<!doctype html><select><option><span>x</span></option></select>', \LIBXML_NOERROR)->querySelector('option span');
        if ($richOptions || false === stripos($html, '<select')) {
            return [$html, null];
        }
        preg_match_all('/html-renderer-select-[0-9]+/i', $html, $reserved);
        $reserved = array_fill_keys(\array_map('strtolower', $reserved[0]), true);
        $index = 0;
        do {
            $tag = 'html-renderer-select-'.$index++;
        } while (isset($reserved[$tag]));
        $prepared = self::replaceTags($html, 'select', $tag);

        return [$prepared, $prepared === $html ? null : $tag];
    }

    public function restore(\Dom\HTMLDocument|\Dom\Element $root, ?string $tag): void
    {
        if (null === $tag) {
            return;
        }
        $document = $root instanceof \Dom\HTMLDocument ? $root : $root->ownerDocument;
        foreach (iterator_to_array($root->getElementsByTagName($tag), false) as $source) {
            $select = $document->createElementNS($source->namespaceURI, 'select');
            foreach ($source->attributes as $attribute) {
                if (null === $attribute->namespaceURI) {
                    $select->setAttribute($attribute->name, $attribute->value);
                } else {
                    $select->setAttributeNS($attribute->namespaceURI, $attribute->name, $attribute->value);
                }
            }
            while (null !== $source->firstChild) {
                $select->appendChild($source->firstChild);
            }
            $source->replaceWith($select);
        }
        foreach ($root->getElementsByTagName('template') as $template) {
            $prepared = $template->innerHTML;
            $original = self::replaceTags($prepared, $tag, 'select');
            if ($original === $prepared) {
                continue;
            }
            $template->innerHTML = $original;
            $normalized = $template->innerHTML;
            if ($normalized === $original) {
                continue;
            }
            $bytes = \strlen($original) + 64;
            if ($bytes > $this->maxBytes - $this->bytes) {
                throw new LengthException('The preserved template markup exceeds the aggregate parsed byte limit.');
            }
            $this->templates[$template] = [$original, hash('sha256', $normalized), $bytes];
            $this->bytes += $bytes;
        }
    }

    public function markup(\Dom\Element $template, string $native): string
    {
        if (!isset($this->templates[$template])) {
            return $native;
        }
        $entry = $this->templates[$template];
        if (hash_equals($entry[1], hash('sha256', $native))) {
            return $entry[0];
        }
        $this->bytes -= $entry[2];
        unset($this->templates[$template]);

        return $native;
    }

    /** @param list<\Dom\DocumentFragment> $roots */
    public function prune(\Dom\HTMLDocument $document, array $roots): void
    {
        foreach (iterator_to_array($this->templates, false) as $template) {
            $entry = $this->templates[$template];
            if ($template->ownerDocument !== $document || !$template->isConnected && !\in_array($template->getRootNode(), $roots, true) || !hash_equals($entry[1], hash('sha256', $template->innerHTML))) {
                $this->bytes -= $entry[2];
                unset($this->templates[$template]);
            }
        }
    }

    private static function replaceTags(string $html, string $source, string $target): string
    {
        return preg_replace_callback(
            '~<!--.*?(?:-->|$)|<!\[CDATA\[.*?(?:\]\]>|$)|<!doctype\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>|<plaintext\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*$'
            .'|<(script|style|textarea|title|xmp|iframe|noembed|noframes)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?(?:</\1\s*>|$)'
            .'|</?[a-z][a-z0-9:-]*(?=[\s>/])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>~is',
            static fn (array $match) => preg_replace('~^(</?)'.preg_quote($source, '~').'(?=[\s>/])~i', '$1'.$target, $match[0]) ?? $match[0],
            $html,
        ) ?? $html;
    }
}
