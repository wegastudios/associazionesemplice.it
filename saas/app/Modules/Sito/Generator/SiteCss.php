<?php

declare(strict_types=1);

namespace App\Modules\Sito\Generator;

use App\Modules\Sito\Spec\FontSet;
use App\Modules\Sito\Spec\Palette;

/** Un solo CSS per tutti i siti; il tema passa da variabili CSS, quindi nessuna compilazione per singolo sito. */
final class SiteCss
{
    /** Le variabili del tema di un sito. */
    public static function theme(Palette $palette, FontSet $font, ?string $brand = null): string
    {
        $c = $palette->colors($brand);
        $f = $font->stacks();

        return ":root{--bg:{$c['bg']};--surface:{$c['surface']};--text:{$c['text']};--muted:{$c['muted']};"
            ."--primary:{$c['primary']};--on-primary:{$c['on_primary']};--font-body:{$f['body']};--font-heading:{$f['heading']}}\n";
    }

    public static function base(): string
    {
        return <<<'CSS'
*,*::before,*::after{box-sizing:border-box}
html{scroll-behavior:smooth}
body{margin:0;background:var(--bg);color:var(--text);font:1.0625rem/1.65 var(--font-body)}
h1,h2,h3{font-family:var(--font-heading);line-height:1.2;margin:0 0 .6em}
h1{font-size:clamp(2rem,5vw,3.25rem)}h2{font-size:clamp(1.5rem,3.5vw,2.25rem)}h3{font-size:1.2rem}
p{margin:0 0 1em}a{color:var(--primary)}img{max-width:100%;height:auto;display:block}
.skip{position:absolute;left:-999px}.skip:focus{left:1rem;top:1rem;background:var(--bg);padding:.5rem;z-index:10}
:focus-visible{outline:3px solid var(--primary);outline-offset:2px}
.wrap{max-width:68rem;margin:0 auto;padding:0 1.25rem}
.site-header{border-bottom:1px solid #d9e0e6;background:var(--bg)}
.site-header .wrap{display:flex;flex-wrap:wrap;align-items:center;gap:.75rem 1.5rem;padding-top:.9rem;padding-bottom:.9rem}
.brand{display:flex;align-items:center;gap:.6rem;font:700 1.25rem var(--font-heading);color:var(--text);text-decoration:none;margin-right:auto}.brand img{height:2.5rem;width:auto;max-width:9rem;object-fit:contain}
.nav{display:flex;flex-wrap:wrap;gap:.25rem 1.25rem}.nav a{color:var(--text);text-decoration:none;padding:.25rem 0}
.nav a[aria-current=page]{border-bottom:2px solid var(--primary)}
.btn{display:inline-block;background:var(--primary);color:var(--on-primary);padding:.65rem 1.25rem;border-radius:.5rem;text-decoration:none;font-weight:600}
.section{padding:3.5rem 0}.section:nth-of-type(even){background:var(--surface)}
.lead{font-size:1.25rem;color:var(--muted)}
.hero{padding:4.5rem 0}.hero.v2{text-align:center}.hero.v3{background:var(--primary);color:var(--on-primary)}
.hero.v3 .lead{color:var(--on-primary)}.hero.v3 .btn{background:var(--on-primary);color:var(--primary)}
.hero img{border-radius:.75rem;margin-top:2rem}
.cols{display:grid;gap:2rem;align-items:center;grid-template-columns:repeat(auto-fit,minmax(16rem,1fr))}
.cols.v2 .media{order:-1}
.numbers{display:grid;gap:1.5rem;grid-template-columns:repeat(auto-fit,minmax(9rem,1fr));text-align:center}
.numbers strong{display:block;font:700 2.5rem var(--font-heading);color:var(--primary)}
.quote{font:italic 1.5rem/1.5 var(--font-heading);border-left:4px solid var(--primary);padding-left:1.25rem;margin:0}
.quote cite{display:block;font:normal 1rem var(--font-body);color:var(--muted);margin-top:.5rem}
details{border-bottom:1px solid #d9e0e6;padding:.75rem 0}summary{cursor:pointer;font-weight:600}
.gallery{display:grid;gap:1rem;grid-template-columns:repeat(auto-fill,minmax(14rem,1fr));margin:0;padding:0;list-style:none}
.gallery img{border-radius:.5rem;width:100%;aspect-ratio:4/3;object-fit:cover}.gallery figcaption{font-size:.9rem;color:var(--muted)}
.cards{display:grid;gap:1.25rem;grid-template-columns:repeat(auto-fill,minmax(15rem,1fr));margin:0;padding:0;list-style:none}
.cards li{background:var(--bg);border:1px solid #d9e0e6;border-radius:.75rem;padding:1rem}.cards img{border-radius:.5rem;margin-bottom:.75rem;width:100%;aspect-ratio:3/4;object-fit:cover}
.cards.v2{grid-template-columns:1fr}.cards p{margin:0 0 .35rem;color:var(--muted)}
.hours{display:grid;grid-template-columns:max-content 1fr;gap:.35rem 1.5rem;margin:0}.hours dt{font-weight:600}.hours dd{margin:0}
.docs{padding-left:1.25rem}.docs li{margin-bottom:.5rem}.docs span{color:var(--muted)}
.sponsors{display:flex;flex-wrap:wrap;gap:1.5rem;align-items:center;margin:0;padding:0;list-style:none}.sponsors img{max-height:4rem;width:auto}
.links{display:flex;flex-wrap:wrap;gap:.75rem;padding:0;list-style:none}
.site-footer{background:var(--text);color:#fff;padding:2.5rem 0;font-size:.95rem}.site-footer a{color:#fff}
.site-footer p{margin:0 0 .35rem}
.fixed-action{position:fixed;right:1rem;bottom:1rem;box-shadow:0 2px 8px rgba(0,0,0,.3)}
.wa-float{position:fixed;left:1rem;bottom:1rem;padding:.75rem 1rem;border-radius:999px;background:#0b6b3a;color:#fff;font-weight:600;text-decoration:none;box-shadow:0 2px 8px rgba(0,0,0,.3)}.wa-float:hover,.wa-float:focus{color:#fff;background:#08532d}
@media (max-width:30rem){.wa-float{font-size:.85rem;padding:.6rem .8rem}}
@media (prefers-reduced-motion:reduce){html{scroll-behavior:auto}}
CSS;
    }
}
