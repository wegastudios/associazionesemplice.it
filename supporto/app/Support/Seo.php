<?php

namespace App\Support;

use App\Models\Article;
use App\Models\Topic;
use Illuminate\Http\Request;

/**
 * Indicizzazione del sito pubblico: solo home, argomenti e articoli delle guide visibili a tutti.
 * Tutto il resto (ticket, accesso, area personale, ricerca, amministrazione, errori) è sempre noindex.
 * Le guide di un prodotto con l'interruttore spento (oggi il gestionale) non si indicizzano nemmeno se le vede lo staff.
 */
class Seo
{
    /** Il prodotto è aperto al pubblico (interruttore acceso, non «visibile allo staff»). */
    public static function productOpen(?string $product): bool
    {
        return ! in_array($product, ['saas', 'plugin'], true) || SaasGuides::enabled($product);
    }

    /** L'indirizzo canonico della pagina, o null se la pagina non va indicizzata. */
    public static function canonical(Request $request): ?string
    {
        $route = $request->route();
        $name = $route?->getName();
        $base = $request->getSchemeAndHttpHost();

        if ($name === 'help.index') {
            return $base.'/';
        }
        if ($name === 'help.topic') {
            $topic = $route->parameter('topic');

            return $topic instanceof Topic && $topic->is_public && self::productOpen($topic->product)
                ? $base.route('help.topic', $topic, false) : null;
        }
        if ($name === 'help.article') {
            $article = $route->parameter('article');

            return $article instanceof Article && $article->is_published && $article->section->topic->is_public && self::productOpen($article->section->topic->product)
                ? $base.route('help.article', $article, false) : null;
        }

        return null;
    }
}
