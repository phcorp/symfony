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
    public const BASELINE =
        'marquee{width:100%;overflow:hidden;white-space:nowrap}'
        .'marquee[direction="up" i],marquee[direction="down" i]{white-space:normal}'
        .'rt,rtc{text-emphasis:none;line-height:normal}summary{list-style-position:inside}img{overflow:clip}'
        .'bdi,::marker,[dir]:not(bdo,output){unicode-bidi:isolate}bdo,bdo[dir]{unicode-bidi:isolate-override}::scroll-button(*){display:inline-block}'
        .'::scroll-marker-group{display:block}textarea{overflow:auto}'
        .'iframe{display:inline-block;width:300px;height:150px;border:2px inset}[popover]{display:none}'
        .'[popover]:popover-open,:modal{display:block;position:fixed;inset:0;margin:auto;width:fit-content;'
        .'height:fit-content}:modal::backdrop{background-color:rgba(0,0,0,.3)}::placeholder{color:GrayText}'
        .'select::picker(select){background-color:Canvas;color:CanvasText}'
        .'option:picker-active{background-color:Highlight;color:HighlightText}';

    public const DOCUMENT = <<<'CSS'
        body { margin: 8px }
        optgroup { font-weight: bold }
        option { font-weight: normal; padding: 0 2px 1px; min-height: round(down, 1.2em + 0.00002px, 0.015625px); white-space: nowrap }
        button, select, input[type=button], input[type=submit], input[type=reset], input[type=search], input[type=color] { box-sizing: border-box }
        input, textarea, select, button { margin: 0; font: 13.333333px Arial; letter-spacing: normal; word-spacing: normal; text-transform: none; text-indent: 0; text-shadow: none; text-align: start }
        input:where(:not([type=image i], [type=file i], [type=range i], [type=hidden i])) { padding: 1px 2px; border: 2px inset }
        canvas, video, object, embed { --html-object-size: 300px 150px }
        iframe { width: auto; height: auto; --html-object-size: 300px 150px }
        audio { width: 300px; height: 54px; --html-object-size: 0px 0px }
        svg { --html-viewbox-ratio: 1; overflow: hidden }
        img { --html-broken-image-icon: 1 }
        audio:not([controls]), embed:not([src], [type]) { display: none }
        input, textarea { --html-field-character: average }
        input:where([type=file i]) { width: round(up, 34ch, 1px); padding: 0; border: 0; overflow: clip; --html-file-selector-button: 1 }
        input:where([type=range i]) { width: 129px; margin: 2px; padding: 0; border: 0 }
        input:where([type=color i])::-webkit-color-swatch-wrapper { padding: 4px 2px }
        input:where([type=date i], [type=datetime-local i], [type=month i], [type=time i], [type=week i]) { padding: 0; padding-inline-start: 1px; font-family: monospace }
        input:where([type=color i]) { width: 50px; height: 27px; border: 1px solid }
        textarea { font-family: monospace; padding: 2px; border: 1px solid; --html-field-extra: 16px }
        select { padding: 0; border: 1px solid; --html-list-box-item-extra: 1px }
        select { padding-block: 1px; padding-inline: 4px 12px; --html-option-label-width: ceil }
        button, input:where([type=button], [type=submit], [type=reset]) { padding: 1px 6px; border: 2px outset; text-align: center }
        button { min-height: 0 }
        input:where([type=checkbox], [type=radio]) { box-sizing: border-box; min-height: 0; padding: 0; border-width: 1px; border-style: solid }
        input:where([type=checkbox]) { margin: 3px 3px 3px 4px }
        input:where([type=radio]) { margin: 3px 3px 0 5px }
        progress, meter { display: inline-block; box-sizing: border-box; height: 1em; vertical-align: -.2em }
        progress { width: 10em }
        meter { width: 5em }
        hr { display: block; margin-block: .5em; margin-inline: auto; overflow: hidden; border-style: inset; border-width: 1px }
        p, blockquote, dl, ul, ol, menu, dir, pre { margin-block: 1em; margin-inline: 0 }
        h1, h2, h3, h4, h5, h6 { display: block; font-weight: bold; margin-inline: 0 }
        h1 { font-size: 2em; margin-block: .67em }
        h2 { font-size: 1.5em; margin-block: .83em }
        h3 { font-size: 1.17em; margin-block: 1em }
        h4 { font-size: 1em; margin-block: 1.33em }
        h5 { font-size: .83em; margin-block: 1.67em }
        h6 { font-size: .67em; margin-block: 2.33em }
        blockquote, figure { margin-inline: 40px }
        figure { margin-block: 1em }
        address { font-style: italic }
        center { display: block; text-align: -webkit-center }
        slot { display: contents }
        listing, plaintext, xmp { display: block; white-space: pre; margin-block: 1em }
        big { font-size: larger }
        small { font-size: smaller }
        sub { vertical-align: sub }
        sup { vertical-align: super }
        sub, sup { font-size: smaller }
        mark { background-color: yellow; color: black }
        ul, ol, menu, dir { padding-inline-start: 40px }
        :is(dir, dl, menu, ol, ul) :is(dir, dl, menu, ol, ul) { margin-block: 0 }
        dl, dt, dd { display: block }
        dd { margin-inline-start: 40px }
        strong, b { font-weight: bolder }
        em, i, cite, dfn, var { font-style: italic }
        q::before { content: open-quote }
        q::after { content: close-quote }
        pre { white-space: pre }
        pre, code, kbd, samp, tt, listing, plaintext, xmp { font-family: monospace }
        table { box-sizing: border-box; border-spacing: 2px; border-collapse: separate }
        thead, tbody, tfoot { vertical-align: middle }
        tr, td, th { vertical-align: inherit }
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
        ::scroll-button(*) { margin: 0; padding: 1px 6px; border: 2px outset ButtonText; box-sizing: border-box; font: 13.333333px Arial; line-height: normal; letter-spacing: normal; word-spacing: normal; text-transform: none; text-indent: 0; text-shadow: none; text-align: center; color: ButtonText; background-color: ButtonFace; cursor: default }
        ::scroll-button(*):disabled { color: rgba(16, 16, 16, .3); background-color: rgba(239, 239, 239, .3); border-color: rgba(118, 118, 118, .3) }
        CSS;

    /**
     * The rules that the style sheet of a document in quirks mode adds, as in Chrome.
     */
    public const QUIRKS = <<<'CSS'
        table { white-space: normal; line-height: normal; font-weight: normal; font-size: medium; font-variant: normal; font-style: normal; text-align: start }
        form { margin-block-end: 1em }
        CSS;

    /**
     * The margins of the HTML style sheet that Chrome marks quirky in quirks mode, by element: a margin stays quirky while
     * no author declaration sets it.
     */
    public const QUIRKY_MARGINS = [
        'p' => ['margin-top', 'margin-bottom'],
        'pre' => ['margin-top', 'margin-bottom'],
        'listing' => ['margin-top', 'margin-bottom'],
        'xmp' => ['margin-top', 'margin-bottom'],
        'plaintext' => ['margin-top', 'margin-bottom'],
        'blockquote' => ['margin-top'],
        'dl' => ['margin-top'],
        'ul' => ['margin-top'],
        'ol' => ['margin-top'],
        'menu' => ['margin-top'],
        'dir' => ['margin-top'],
        'h1' => ['margin-top'],
        'h2' => ['margin-top'],
        'h3' => ['margin-top'],
        'h4' => ['margin-top'],
        'h5' => ['margin-top'],
        'h6' => ['margin-top'],
    ];
}
