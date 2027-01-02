<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Hyphenation;

/** @internal */
final class CachedHyphenator implements HyphenatorInterface
{
    /** @var array<string, LanguageHyphenator> */
    private array $languages = [];

    public function __construct(private readonly HyphenatorInterface $hyphenator)
    {
    }

    public function hyphenate(string $word, string $language): array
    {
        if (!isset($this->languages[$language]) && \count($this->languages) >= 64) {
            $this->languages = [];
        }

        return ($this->languages[$language] ??= new LanguageHyphenator($this->hyphenator, $language))->hyphenate($word);
    }
}
