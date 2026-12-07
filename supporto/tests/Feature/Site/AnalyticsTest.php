<?php

namespace Tests\Feature\Site;

use App\Support\Analytics;
use Illuminate\Http\Request;
use Tests\SiteTestCase;

class AnalyticsTest extends SiteTestCase
{
    public function test_when_off_the_csp_stays_strict_and_there_is_no_banner(): void
    {
        config(['support.analytics.id' => '']);

        $r = $this->get('/')->assertOk();
        $this->assertStringContainsString("default-src 'none'", (string) $r->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('googletagmanager', (string) $r->headers->get('Content-Security-Policy'));
        $r->assertDontSee('Preferenze cookie');
    }

    public function test_when_on_public_pages_get_nonce_csp_and_banner(): void
    {
        config(['support.analytics.id' => 'G-TEST123']);

        $r = $this->get('/')->assertOk()->assertSee('Preferenze cookie');
        $csp = (string) $r->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'nonce-", $csp);
        $this->assertStringContainsString('googletagmanager.com', $csp);
        $this->assertStringContainsString("frame-ancestors 'none'", $csp);
    }

    public function test_location_hides_ticket_ids_and_query(): void
    {
        $req = Request::create('/ticket/12345?sig=abc', 'GET');
        $this->assertStringEndsWith('/ticket', Analytics::location($req));
        $this->assertStringNotContainsString('12345', Analytics::location($req));
        $this->assertStringNotContainsString('sig', Analytics::location($req));
    }

    public function test_search_term_filters_personal_data(): void
    {
        $this->assertSame('quota socio', Analytics::searchTerm(' quota socio '));
        $this->assertNull(Analytics::searchTerm(''));
        $this->assertNull(Analytics::searchTerm('mario@example.it'));
        $this->assertNull(Analytics::searchTerm('codice 123456'));
        $this->assertNull(Analytics::searchTerm('https://x.it'));
        $this->assertNull(Analytics::searchTerm(str_repeat('a', 41)));
    }
}
