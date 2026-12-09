<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Article;
use App\Models\Topic;
use App\Support\Seo;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Mappa del sito per i motori di ricerca: home, argomenti e guide pubbliche; mai le guide di un prodotto spento. */
class SitemapController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $base = $request->getSchemeAndHttpHost();
        $urls = [['loc' => $base.'/', 'lastmod' => null]];

        $topics = Topic::query()->where('is_public', true)->orderBy('sort')->orderBy('name')->get()
            ->filter(fn (Topic $t) => Seo::productOpen($t->product));

        foreach ($topics as $topic) {
            $urls[] = ['loc' => $base.route('help.topic', $topic, false), 'lastmod' => null];
        }

        $articles = Article::query()->where('is_published', true)
            ->whereIn('section_id', fn ($q) => $q->select('id')->from('sections')->whereIn('topic_id', $topics->pluck('id')))
            ->orderBy('id')->get(['id', 'updated_at']);

        foreach ($articles as $article) {
            $urls[] = ['loc' => $base.route('help.article', $article, false), 'lastmod' => $article->updated_at?->toAtomString()];
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach ($urls as $u) {
            $xml .= '  <url><loc>'.e($u['loc']).'</loc>'.($u['lastmod'] ? '<lastmod>'.$u['lastmod'].'</lastmod>' : '').'</url>'."\n";
        }
        $xml .= '</urlset>'."\n";

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }
}
