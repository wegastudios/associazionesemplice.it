<?php

namespace Tests\Feature\Site;

use App\Models\Article;
use App\Models\Topic;
use Tests\SiteTestCase;

class IndexingTest extends SiteTestCase
{
    /** @return array{0: Article, 1: Article} guida del plugin e guida del gestionale */
    private function guides(): array
    {
        $plugin = Topic::create(['name' => 'Soci', 'slug' => 'soci', 'is_public' => true, 'product' => 'plugin']);
        $saas = Topic::create(['name' => 'Gestionale', 'slug' => 'gestionale', 'is_public' => true, 'product' => 'saas']);
        $a = $plugin->sections()->create(['name' => 'Elenco', 'slug' => 'elenco'])->articles()->create([
            'title' => 'Elenco dei soci', 'slug' => 'elenco-soci', 'is_published' => true, 'body' => 'Testo della guida sul plugin, abbastanza lungo.',
        ]);
        $b = $saas->sections()->create(['name' => 'Gestione', 'slug' => 'gestione'])->articles()->create([
            'title' => 'Libro soci online', 'slug' => 'libro-soci', 'is_published' => true, 'body' => 'Il libro soci del gestionale.',
        ]);

        return [$a, $b];
    }

    public function test_public_plugin_pages_are_indexable_with_a_canonical(): void
    {
        [$plugin] = $this->guides();

        $this->get('/')->assertOk()->assertHeaderMissing('X-Robots-Tag')->assertSee('<link rel="canonical" href="http://localhost:8000/">', false);
        $this->get('/argomenti/soci')->assertOk()->assertHeaderMissing('X-Robots-Tag')->assertSee('rel="canonical" href="http://localhost:8000/argomenti/soci"', false);
        $this->get('/articoli/'.$plugin->id.'?utm=1')->assertOk()->assertHeaderMissing('X-Robots-Tag')
            ->assertSee('rel="canonical" href="http://localhost:8000/articoli/'.$plugin->id.'"', false);
    }

    public function test_search_tickets_login_and_errors_are_noindex(): void
    {
        $this->guides();

        foreach (['/cerca?q=soci', '/ticket/nuovo', '/ticket/ricevuto', '/i-miei-ticket', '/pagina-che-non-esiste'] as $url) {
            $this->get($url)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        $this->get('/cerca?q=soci')->assertSee('name="robots" content="noindex, nofollow"', false);
    }

    public function test_sitemap_lists_plugin_guides_and_never_the_saas_ones(): void
    {
        [$plugin, $saas] = $this->guides();

        $r = $this->get('/sitemap.xml')->assertOk()->assertHeaderMissing('X-Robots-Tag');
        $xml = $r->getContent();
        $this->assertStringContainsString('http://localhost:8000/articoli/'.$plugin->id.'</loc>', $xml);
        $this->assertStringContainsString('/argomenti/soci</loc>', $xml);
        $this->assertStringNotContainsString('/articoli/'.$saas->id.'<', $xml);
        $this->assertStringNotContainsString('/argomenti/gestionale', $xml);
    }
}
