<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HtmlRenderer\Css;

/** @internal */
final class HtmlUserAgent
{
    public const BASELINE = 'marquee{width:100%;overflow:hidden;white-space:nowrap}marquee[direction="up" i],marquee[direction="down" i]{white-space:normal}rt,rtc{text-emphasis:none;line-height:normal}summary{list-style-position:inside}img{overflow:clip}bdi,::marker{unicode-bidi:isolate}:where(fieldset)::scroll-button(*){display:inline-block}::scroll-marker-group{display:block}textarea{overflow:auto}iframe{display:inline-block;width:300px;height:150px;border:2px inset}[popover]{display:none}[popover]:popover-open,:modal{display:block;position:fixed;inset:0;margin:auto;width:fit-content;height:fit-content}:modal::backdrop{background-color:rgba(0,0,0,.3)}::placeholder{color:GrayText}select::picker(select){background-color:Canvas;color:CanvasText}option:picker-active{background-color:Highlight;color:HighlightText}';

    public const DOCUMENT = <<<'CSS'
        body { margin: 8px }
        optgroup { font-weight: bold }
        option { font-weight: normal }
        button, select, input[type=button], input[type=submit], input[type=reset], input[type=search], input[type=color] { box-sizing: border-box }
        progress, meter { box-sizing: border-box; vertical-align: -.2em }
        meter { width: 5em }
        hr { display: block; margin-block: .5em; margin-inline: auto; overflow: hidden; border-style: inset; border-width: 1px }
        p, blockquote, dl, ul, ol, menu, pre { margin-block: 1em; margin-inline: 0 }
        h1, h2, h3, h4, h5, h6 { display: block; font-weight: bold; margin-inline: 0 }
        h1 { font-size: 2em; margin-block: .67em }
        h2 { font-size: 1.5em; margin-block: .83em }
        h3 { font-size: 1.17em; margin-block: 1em }
        h4 { font-size: 1em; margin-block: 1.33em }
        h5 { font-size: .83em; margin-block: 1.67em }
        h6 { font-size: .67em; margin-block: 2.33em }
        blockquote { margin-inline: 40px }
        ul, ol, menu { padding-inline-start: 40px }
        dl, dt, dd { display: block }
        dd { margin-inline-start: 40px }
        strong, b { font-weight: bolder }
        em, i, cite, dfn, var { font-style: italic }
        q::before { content: open-quote }
        q::after { content: close-quote }
        pre { white-space: pre }
        pre, code, kbd, samp { font-family: monospace }
        table { border-spacing: 2px; border-collapse: separate }
        td, th { padding: 1px }
        th { font-weight: bold; text-align: center }
        caption { text-align: center }
        fieldset { margin: 0 2px; padding: .35em .75em .625em; border: 2px groove ButtonFace; min-inline-size: min-content }
        legend { display: block; padding: 0 2px }
        a[href] { color: LinkText; text-decoration: underline; cursor: pointer }
        area[href] { cursor: pointer }
        u, ins { text-decoration: underline }
        s, del, strike { text-decoration: line-through }
        ::scroll-marker { color: LinkText; text-decoration: underline; cursor: pointer }
        CSS;
}
