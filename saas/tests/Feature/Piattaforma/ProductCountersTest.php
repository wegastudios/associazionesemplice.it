<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\ProductCounters;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__.'/StaffHelpers.php';

/*
 * Conteggi d'uso del gestionale (decisione del titolare del 7/12/2026): solo contatori giornalieri, senza persone né enti,
 * spenti finché non si accendono; pagina di sola lettura per lo staff.
 */

/** @return array<string, int> «evento|dettaglio» => conteggio */
function counters(): array
{
    $out = [];
    foreach (DB::table('core.product_counters')->get() as $r) {
        $out[$r->event.'|'.$r->detail] = (int) $r->count;
    }

    return $out;
}

it('da spento non conta niente', function (): void {
    app(ProductCounters::class)->count(ProductCounters::LOGIN);

    expect(counters())->toBe([]);
});

it('da acceso conta per giorno, evento e dettaglio, senza nessun dato di persone o enti', function (): void {
    config(['saas.product_counters.enabled' => true]);
    $c = app(ProductCounters::class);
    $c->count(ProductCounters::LOGIN);
    $c->count(ProductCounters::LOGIN);
    $c->count(ProductCounters::MODULE_ENABLED, 'site');
    $c->count('pagina_vista');

    expect(counters())->toBe(['login|' => 2, 'module_enabled|site' => 1])
        ->and(Schema::getColumnListing('core.product_counters'))->toEqualCanonicalizing(['day', 'event', 'detail', 'count']);
});

it('conta gli accessi al gestionale e non quelli dello staff', function (): void {
    config(['saas.product_counters.enabled' => true]);
    $user = $this->createUser('titolare@example.com', twoFactor: true);
    event(new Login('web', $user, false));
    event(new Login('platform', $user, false));

    expect(counters())->toBe(['login|' => 1]);
});

it('mostra i conteggi allo staff, anche in sola lettura, e li scarica in CSV', function (): void {
    DB::table('core.product_counters')->insert([
        ['day' => now('Europe/Rome')->toDateString(), 'event' => 'login', 'detail' => '', 'count' => 7],
        ['day' => now('Europe/Rome')->toDateString(), 'event' => 'module_enabled', 'detail' => 'site', 'count' => 2],
    ]);
    loginStaff($this, makeStaff('lettura@example.test', 'readonly'));

    $this->get('/saas/admin/conteggi')->assertOk()->assertSee('Accessi')->assertSee('Add-on accesi')->assertSee('site')
        ->assertSee('I conteggi sono spenti');
    $this->get('/saas/admin/conteggi?periodo=mese')->assertOk()->assertSee('Accessi');
    $csv = $this->get('/saas/admin/conteggi.csv?periodo=settimana')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
    expect($csv)->toContain('"login";"";"7"')->toContain('"module_enabled";"site";"2"');
});

it('la pagina non è per gli operatori delle associazioni', function (): void {
    $this->get('/saas/admin/conteggi')->assertRedirect();
});
