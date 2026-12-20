<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * The plugin's pages inside a dark DirectAdmin skin.
 *
 * Evolution shows a plugin page in a frame of the same address, so the page can look at the frame it sits in: when
 * the panel around it is dark, the page takes its dark colours and the panel's own background (the frame itself is
 * always white in Evolution, so the look starts at the element that holds it). Opened on its own
 * (Enhanced skin, a direct address) or in a light skin, nothing changes.
 */
final class Skin
{
    /** Style and script for the page's head or top; safe to print as it is */
    public static function dark(): string
    {
        return '<style>'
            . 'html[data-sp-dark]{color-scheme:dark}'
            . 'html[data-sp-dark] body{background:transparent;color:#e6e8ec}'
            . 'html[data-sp-dark] .sp{--sp-accent:#3b74e6;--sp-accent-ink:#8fb4ff;--sp-accent-soft:#1c2a47;--sp-on-accent:#fff;'
            . '--sp-page:#14171c;--sp-card:#1d2128;--sp-text:#e6e8ec;--sp-muted:#252a32;--sp-muted-text:#a3a9b4;--sp-border:#333944;'
            . '--sp-border-strong:#4a5160;--sp-success:#3fb773;--sp-success-soft:#15301f;--sp-success-ink:#8fe0b0;--sp-warning:#e0a13c;'
            . '--sp-warning-soft:#3a2c12;--sp-warning-ink:#f2cf8e;--sp-danger:#e5605b;--sp-danger-soft:#3b1b1a;--sp-danger-ink:#f5aaa7;'
            . '--sp-info:#4ea3df;--sp-info-soft:#152b3d;--sp-info-ink:#a5d2f3;color:#e6e8ec}'
            . 'html[data-sp-dark] .sp-brand--product{color:#fff}'
            // a hosting provider's own logo is made for a light page: it gets a light plate
            . 'html[data-sp-dark] .sp-brand:not(.sp-brand--product) img{background:#fff;padding:6px 10px;border-radius:6px}'
            . 'html[data-sp-dark] .sp a:not(.sp-btn){color:var(--sp-accent-ink)}'
            . '</style>'
            . '<script>(function(){try{var f=window.frameElement;if(!f){return;}var w=window.parent,e=f.parentElement;'
            . 'while(e&&e.nodeType===1){var c=w.getComputedStyle(e).backgroundColor,m=c.match(/[\d.]+/g);'
            . 'if(m&&m.length>=3&&(m.length<4||parseFloat(m[3])>0.5)){'
            . 'if(0.2126*m[0]+0.7152*m[1]+0.0722*m[2]<110){var h=document.documentElement;h.setAttribute("data-sp-dark","1");h.style.background=c;}'
            . 'return;}e=e.parentElement;}}catch(x){}})();</script>';
    }
}
