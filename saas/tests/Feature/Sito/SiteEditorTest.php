<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\SiteEditor;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteModules;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SpecValidator;
use Inertia\Testing\AssertableInertia as Assert;

// Editor dei siti: bozza dal profilo, testi modificati e bloccati, anteprima, pagine del gestionale.
/** @param  array<string, list<string>>  $byOrg */
function sitoPackages(array $byOrg): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($byOrg) implements Entitlements
    {
        /** @param  array<string, list<string>>  $byOrg */
        public function __construct(private array $byOrg) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, array_fill_keys($this->byOrg[$orgId] ?? [], ['sites' => 2]), null, null, 'media');
        }
    });
}

beforeEach(function (): void {
    config(['saas.site.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    sitoPackages([$this->alfa->id => ['site']]);
});

it('senza il pacchetto le pagine non esistono', function (): void {
    sitoPackages([$this->alfa->id => []]);
    $this->actingAs($this->anna)->get('/gestionale/sito')->assertNotFound();
});

it('crea un sito dal profilo e lo mostra nell\'elenco e nell\'editor', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'Principale', 'profile' => 'aps', 'subdomain' => 'circolo-alfa-sito'])
        ->assertRedirect();
    $id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);

    $this->actingAs($this->anna)->get('/gestionale/sito')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sito/Elenco')->has('sites', 1)->where('allowed', 2));
    $this->actingAs($this->anna)->get("/gestionale/sito/$id")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Sito/Editor')->where('site.subdomain', 'circolo-alfa-sito')->has('pages', 4));
});

it('rifiuta un indirizzo non valido con un messaggio sul campo', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'X', 'profile' => 'aps', 'subdomain' => 'Non Valido'])
        ->assertSessionHasErrors('subdomain');
});

it('cambia un testo, blocca la sezione e lo mostra nell\'anteprima, protetto', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-editor');
    $editor = app(SiteEditor::class);
    $spec = $editor->draft($site, 'Circolo Alfa');
    expect(SpecValidator::validate($spec))->toBe([]);

    $editor->setText($site, 'Circolo Alfa', 'home', 'chi-siamo', 'title', 'Chi <siamo>');
    $fresh = Site::query()->findOrFail($site->id);
    $about = collect($editor->editable($fresh->draft_spec ?? []))->firstWhere('page', 'home')['sections'];
    $section = collect($about)->firstWhere('id', 'chi-siamo');
    expect($section['locked'])->toBeTrue()
        ->and(collect($section['fields'])->firstWhere('path', 'title')['value'])->toBe('Chi <siamo>');

    $html = $editor->preview($fresh, $this->alfa->id, 'Circolo Alfa');
    expect($html)->toContain('Chi &lt;siamo&gt;')->toContain('<style>')->not->toContain('href="assets/');

    $editor->setLocked($fresh, 'Circolo Alfa', 'home', 'chi-siamo', false);
    $again = collect($editor->editable(Site::query()->findOrFail($site->id)->draft_spec ?? []))->firstWhere('page', 'home')['sections'];
    expect(collect($again)->firstWhere('id', 'chi-siamo')['locked'])->toBeFalse();
});

it('rifiuta percorsi che non sono testi, sezioni inesistenti e testi troppo lunghi', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $site = app(SiteService::class)->create('Sito', Profile::Asd, 'alfa-editor-2');
    $editor = app(SiteEditor::class);

    expect(fn () => $editor->setText($site, 'Circolo Alfa', 'home', 'apertura', 'cta_link', 'https://example.org'))->toThrow(SiteError::class);
    expect(fn () => $editor->setText($site, 'Circolo Alfa', 'home', 'non-c-e', 'title', 'x'))->toThrow(SiteError::class);
    expect(fn () => $editor->setText($site, 'Circolo Alfa', 'home', 'apertura', 'title', str_repeat('a', 500)))->toThrow(SiteError::class);
});

it('l\'anteprima arriva in una cornice isolata', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'P', 'profile' => 'odv', 'subdomain' => 'alfa-anteprima']);
    $id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);

    $this->actingAs($this->anna)->get("/gestionale/sito/$id/anteprima")->assertOk()
        ->assertHeader('Cache-Control')
        ->assertSee('Sostienici', false);
    $this->actingAs($this->anna)->get("/gestionale/sito/$id/anteprima?pagina=non-esiste")->assertNotFound();
});

it('salva le risposte del questionario (solo le domande del profilo) e riscrive il sito', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'Q', 'profile' => 'asd', 'subdomain' => 'alfa-questionario']);
    $id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);

    $this->actingAs($this->anna)->put("/gestionale/sito/$id/questionario", ['brief' => [
        'slogan' => '  Si gioca insieme  ', 'discipline' => 'Minivolley', 'servizi' => 'non è di questo profilo', 'storia' => '   ', 'altro' => 'x',
    ]])->assertRedirect();
    $brief = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($id)->brief);
    expect($brief)->toBe(['slogan' => 'Si gioca insieme', 'discipline' => 'Minivolley']);

    $this->actingAs($this->anna)->get("/gestionale/sito/$id")->assertInertia(fn (Assert $page) => $page
        ->where('brief.slogan', 'Si gioca insieme')->where('remaining', 20)->where('ownKey', false)->has('questions', 7));

    config(['saas.site.require_own_key' => false]);
    $this->actingAs($this->anna)->post("/gestionale/sito/$id/rigenera", ['instruction' => 'Più giovane'])->assertRedirect()->assertSessionHasNoErrors();
    $tagline = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($id)->draft_spec['site']['tagline'] ?? null);
    expect($tagline)->toBe('Si gioca insieme');
    $this->actingAs($this->anna)->get("/gestionale/sito/$id")->assertInertia(fn (Assert $page) => $page->where('remaining', 19));
});

it('senza rigenerazioni rimaste mostra l\'errore sul pulsante', function (): void {
    config(['saas.site.ai_monthly' => 0]);
    config(['saas.site.require_own_key' => false]);
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'Q', 'profile' => 'aps', 'subdomain' => 'alfa-senza-crediti']);
    $id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);

    $this->actingAs($this->anna)->post("/gestionale/sito/$id/rigenera")->assertSessionHasNoErrors();
    $after = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($id));
    expect($after->regen_status)->toBe('failed')->and($after->regen_message)->toContain('rigenerazioni');
});

it('la scheda «Servizi e cookie» accende con la password e la presa visione, e spegne', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'S', 'profile' => 'aps', 'subdomain' => 'alfa-servizi-pagina']);
    $id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);
    $url = "/gestionale/sito/$id/servizi/ga4";
    $data = ['params' => ['id' => 'G-ABC123XYZ9'], 'accepted' => Responsibility::VERSION];

    // Senza la password confermata si va alla pagina di conferma e non si scrive niente.
    $this->actingAs($this->anna)->put($url, $data)->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->actingAs($this->anna)->put($url, ['params' => ['id' => 'G-ABC123XYZ9']])->assertSessionHasErrors('service');
    $this->actingAs($this->anna)->put($url, $data)->assertSessionHasNoErrors();

    $this->actingAs($this->anna)->get("/gestionale/sito/$id")->assertInertia(fn (Assert $page) => $page
        ->where('services.items.0.code', 'ga4')->where('services.items.0.active', true)->where('services.items.0.params.0.value', 'G-ABC123XYZ9')
        ->has('services.items', 9));

    $this->actingAs($this->anna)->delete($url)->assertRedirect();
    $this->actingAs($this->anna)->get("/gestionale/sito/$id")->assertInertia(fn (Assert $page) => $page->where('services.items.0.active', false));
});

it('la scheda «Script personalizzati» invia con la password e resta in attesa; ritirare non la chiede', function (): void {
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'M', 'profile' => 'aps', 'subdomain' => 'alfa-moduli-pagina']);
    $id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);
    $url = "/gestionale/sito/$id/moduli";
    $data = ['name' => 'Chat', 'category' => 'functional', 'code' => 'window.x = 1;', 'sources' => [], 'hosts' => ['api.example.org'], 'accepted' => Responsibility::VERSION];

    $this->actingAs($this->anna)->post($url, $data)->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->actingAs($this->anna)->post($url, ['accepted' => null] + $data)->assertSessionHasErrors('module');
    $this->actingAs($this->anna)->post($url, $data)->assertSessionHasNoErrors();

    $this->actingAs($this->anna)->get("/gestionale/sito/$id")->assertInertia(fn (Assert $page) => $page
        ->has('modules.items', 1)->where('modules.items.0.status', 'pending')->where('modules.items.0.hosts.0', 'api.example.org')->has('modules.categories', 3));

    $module = app(SiteModules::class)->pending()[0]['id'];
    $this->actingAs($this->anna)->delete("$url/$module")->assertRedirect();
    $this->actingAs($this->anna)->get("/gestionale/sito/$id")->assertInertia(fn (Assert $page) => $page->has('modules.items', 0));
});
