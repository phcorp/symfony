<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

function benchmarkHtml(int $count): string
{
    $paragraphs = '';
    for ($index = 0; $index < (int) $count; ++$index) {
        $paragraphs .= '<p id="p'.$index.'">Paragraph '.$index.' has ordinary words and <a href="https://example.test/'.$index.'">a link</a>.</p>';
    }

    return '<!doctype html><style>html,body{margin:0;padding:0;color:#e5e5e5;background:#000;font:16px/16px monospace}p{margin:0}.changed{color:#00cdcd;padding-left:8px}#scroller{height:320px;overflow:auto}</style><div id="scroller"><div id="slot"><p>One</p></div>'.$paragraphs.'</div>';
}
