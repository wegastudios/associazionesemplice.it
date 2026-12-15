<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Contracts\StructureProposer;
use App\Modules\Sito\Jobs\ProposeStructures;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Services\AiQuota;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\StructurePlanner;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\SpecValidator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;

// Percorso guidato, tappa 2: cinque proposte di schema per giro, una rigenerazione a giro, feedback prima del giro nuovo.
beforeEach(function (): void {
    config(['saas.site.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 2]], null, null, 'media');
        }
    });
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'T', 'profile' => 'aps', 'subdomain' => 'alfa-percorso']);
    $this->id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);
    $this->site = fn (): Site => $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($this->id));
    $this->left = fn (): int => $this->orgContext()->run($this->alfa->id, fn () => app(AiQuota::class)->remaining());
    $this->base = "/gestionale/sito/{$this->id}/percorso";
});

it('un sito nuovo ha il percorso, e il primo giro dà cinque proposte valide per una rigenerazione', function (): void {
    $before = ($this->left)();
    expect(StructurePlanner::state(($this->site)()))->toMatchArray(['step' => 1, 'round' => 0]);

    $this->orgContext()->run($this->alfa->id, fn () => app(StructurePlanner::class)->propose(($this->site)(), 'Circolo Alfa'));

    $w = StructurePlanner::state(($this->site)());
    expect($w['proposals'])->toHaveCount(5)->and($w['round'])->toBe(1)->and($before - ($this->left)())->toBe(1);
    expect(array_column($w['proposals'], 'name'))->toBe(array_unique(array_column($w['proposals'], 'name')));
    foreach ($w['proposals'] as $p) {
        expect(array_column($p['pages'], 'slug'))->toBe(['home', 'eventi', 'diventa-socio', 'contatti'])
            ->and($p['pages'][0]['sections'][0]['type'])->toBe('hero');
    }
});

it('un nuovo giro chiede prima il feedback, che non costa niente', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        $planner = app(StructurePlanner::class);
        $planner->propose(($this->site)(), 'Circolo Alfa');
        expect(StructurePlanner::canPropose(($this->site)()))->toBeFalse()
            ->and(fn () => $planner->propose(($this->site)(), 'Circolo Alfa'))->toThrow(SiteError::class, 'preferita');
        $left = app(AiQuota::class)->remaining();
        expect(fn () => $planner->feedback(($this->site)(), 9, ''))->toThrow(SiteError::class)
            ->and(fn () => $planner->feedback(($this->site)(), 1, str_repeat('a', 301)))->toThrow(SiteError::class);
        $planner->feedback(($this->site)(), 2, 'più spazio ai corsi');
        expect(app(AiQuota::class)->remaining())->toBe($left)->and(StructurePlanner::canPropose(($this->site)()))->toBeTrue();
        $planner->propose(($this->site)(), 'Circolo Alfa');
        expect(StructurePlanner::state(($this->site)()))->toMatchArray(['round' => 2, 'feedback' => null])
            ->and(app(AiQuota::class)->remaining())->toBe($left - 1);
    });
});

it('se l\'AI sbaglia la rigenerazione non si consuma; se risponde male si ripulisce', function (): void {
    app()->instance(StructureProposer::class, new class implements StructureProposer
    {
        public function propose(Profile $profile, string $orgName, array $brief, ?array $feedback): array
        {
            throw new RuntimeException('giù');
        }
    });
    $left = ($this->left)();
    $this->orgContext()->run($this->alfa->id, fn () => expect(fn () => app(StructurePlanner::class)->propose(($this->site)(), 'Circolo Alfa'))->toThrow(SiteError::class, 'Non è stata consumata'));
    expect(($this->left)())->toBe($left);

    $clean = StructurePlanner::normalize([['name' => '<b>X</b>', 'summary' => 'ok', 'pages' => [
        ['slug' => 'home', 'title' => 'Altro', 'sections' => [['type' => 'about', 'variant' => 9], ['type' => 'transparency', 'variant' => 1], ['type' => 'boh', 'variant' => 1]]],
        ['slug' => 'strana', 'title' => 'Boh', 'sections' => [['type' => 'faq', 'variant' => 1]]],
    ]]]);
    expect($clean)->toHaveCount(1)->and($clean[0]['name'])->toBe('X')
        ->and(array_column($clean[0]['pages'], 'slug'))->toBe(['home', 'eventi', 'diventa-socio', 'contatti'])
        ->and(array_column($clean[0]['pages'][0]['sections'], 'type'))->toBe(['hero', 'about'])
        ->and($clean[0]['pages'][0]['sections'][1]['variant'])->toBe(2)
        ->and($clean[0]['pages'][1]['sections'][0]['type'])->toBe('events')
        ->and(StructurePlanner::normalize([['name' => 'x']]))->toBe([]);
});

it('scegliere una proposta mette le sue pagine nella bozza, valide, con testi segnaposto', function (): void {
    $this->orgContext()->run($this->alfa->id, function (): void {
        $planner = app(StructurePlanner::class);
        $planner->propose(($this->site)(), 'Circolo Alfa');
        $planner->choose(($this->site)(), 'Circolo Alfa', 1);
        $site = ($this->site)();
        expect(SpecValidator::validate($site->draft_spec ?? []))->toBe([])
            ->and(array_column($site->draft_spec['pages'], 'slug'))->toBe(['home', 'eventi', 'diventa-socio', 'contatti'])
            ->and(StructurePlanner::state($site))->toMatchArray(['step' => 3, 'chosen' => 1]);
        expect(fn () => $planner->choose($site, 'Circolo Alfa', 7))->toThrow(SiteError::class);
    });
});

it('dalla pagina: le proposte vanno in coda, il feedback e la scelta si salvano, il percorso si lascia', function (): void {
    Queue::fake();
    $this->actingAs($this->anna)->post("{$this->base}/proposte")->assertSessionHasNoErrors();
    Queue::assertPushed(ProposeStructures::class);
    expect(StructurePlanner::state(($this->site)())['status'])->toBe('running');
    $this->actingAs($this->anna)->post("{$this->base}/proposte")->assertSessionHasErrors('wizard');

    $this->orgContext()->run($this->alfa->id, fn () => (new ProposeStructures($this->alfa->id, $this->id, 'Circolo Alfa'))->handle(app(StructurePlanner::class)));
    $this->actingAs($this->anna)->post("{$this->base}/proposte")->assertSessionHasErrors('wizard');
    $this->actingAs($this->anna)->put("{$this->base}/feedback", ['chosen' => 0, 'note' => 'ok'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post("{$this->base}/scelta", ['chosen' => 0])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->get("/gestionale/sito/{$this->id}")->assertOk()->assertInertia(fn ($p) => $p->where('wizard.step', 3));

    $this->actingAs($this->anna)->delete($this->base)->assertSessionHasNoErrors();
    expect(($this->site)()->wizard)->toBeNull();
    $this->actingAs($this->anna)->get("/gestionale/sito/{$this->id}")->assertInertia(fn ($p) => $p->where('wizard', null));
});

it('blocchi a mano: aggiungi, sposta, cambia aspetto, togli, rinomina la pagina', function (): void {
    $url = "/gestionale/sito/{$this->id}/blocchi";
    $ids = fn (string $page): array => $this->orgContext()->run($this->alfa->id, function () use ($page): array {
        $spec = Site::query()->findOrFail($this->id)->draft_spec;
        foreach ($spec['pages'] as $p) {
            if ($p['slug'] === $page) {
                return array_column($p['sections'], 'id');
            }
        }

        return [];
    });
    $this->actingAs($this->anna)->post($url, ['page' => 'home', 'type' => 'faq'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post($url, ['page' => 'home', 'type' => 'faq'])->assertSessionHasNoErrors();
    expect($ids('home'))->toContain('faq', 'faq-2');

    $before = $ids('home');
    $this->actingAs($this->anna)->put("{$url}/sposta", ['page' => 'home', 'section' => 'faq-2', 'direction' => 'up'])->assertSessionHasNoErrors();
    expect($ids('home'))->not->toBe($before)->and($ids('home')[count($before) - 2])->toBe('faq-2');
    $this->actingAs($this->anna)->put("{$url}/sposta", ['page' => 'home', 'section' => $before[0], 'direction' => 'up'])->assertSessionHasNoErrors();
    expect($ids('home')[0])->toBe($before[0]);

    $this->actingAs($this->anna)->put("{$url}/variante", ['page' => 'home', 'section' => 'apertura', 'variant' => 3])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->put("{$url}/variante", ['page' => 'home', 'section' => 'faq', 'variant' => 3])->assertSessionHasErrors('blocks');

    $this->actingAs($this->anna)->delete($url, ['page' => 'home', 'section' => 'faq-2'])->assertSessionHasNoErrors();
    expect($ids('home'))->not->toContain('faq-2');
    $this->actingAs($this->anna)->post($url, ['page' => 'home', 'type' => 'transparency'])->assertSessionHasErrors('blocks');
    $this->actingAs($this->anna)->post($url, ['page' => 'home', 'type' => 'gallery'])->assertSessionHasErrors('blocks');

    $this->actingAs($this->anna)->put("/gestionale/sito/{$this->id}/pagina", ['page' => 'eventi', 'title' => 'Agenda'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->get("/gestionale/sito/{$this->id}")->assertInertia(fn ($p) => $p->where('pages.1.title', 'Agenda')->has('addable'));
});

it('una pagina non resta senza blocchi', function (): void {
    $url = "/gestionale/sito/{$this->id}/blocchi";
    $this->actingAs($this->anna)->delete($url, ['page' => 'contatti', 'section' => 'contatti'])->assertSessionHasErrors('blocks');
});

it('abbina le foto non usate ai posti vuoti senza bloccare le sezioni, e il percorso passa alla tappa 4 quando si scrivono le pagine', function (): void {
    Queue::fake();
    $this->orgContext()->run($this->alfa->id, function (): void {
        $planner = app(StructurePlanner::class);
        $planner->propose(($this->site)(), 'Circolo Alfa');
        $planner->choose(($this->site)(), 'Circolo Alfa', 0);
    });
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $this->actingAs($this->anna)->post("/gestionale/sito/{$this->id}/immagini", ['image' => UploadedFile::fake()->createWithContent('a.png', (string) $png), 'alt' => 'Prima'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post("/gestionale/sito/{$this->id}/immagini/abbina")->assertSessionHasNoErrors();
    $slots = $this->orgContext()->run($this->alfa->id, fn () => app(App\Modules\Sito\Services\SiteEditor::class)->imageSlots(($this->site)()->draft_spec));
    expect(array_column(array_filter($slots, fn ($s) => $s['asset'] !== null), 'path'))->not->toBe([]);
    $locked = collect(($this->site)()->draft_spec['pages'])->flatMap(fn ($p) => $p['sections'])->where('locked', true)->count();
    expect($locked)->toBe(0);

    config(['saas.site.require_own_key' => false]);
    $this->actingAs($this->anna)->post("/gestionale/sito/{$this->id}/rigenera")->assertSessionHasNoErrors();
    expect(StructurePlanner::state(($this->site)())['step'])->toBe(4);
});

it('con la funzione AI spenta, scrivere le pagine non consuma nulla e dice che non è ancora disponibile', function (): void {
    $this->actingAs($this->anna)->post("/gestionale/sito/{$this->id}/rigenera")
        ->assertSessionHasErrors(['regenerate' => 'La scrittura del sito con l\'AI non è ancora disponibile. Non consumi nessuna rigenerazione.']);
    expect(($this->left)())->toBe(20);
    $this->actingAs($this->anna)->get("/gestionale/sito/{$this->id}")->assertInertia(fn ($p) => $p->where('aiFeature', false)->where('remaining', 20));
});

it('con la funzione AI accesa ma senza chiave, rimanda a «Gestione → AI con la tua chiave» senza consumare', function (): void {
    config(['saas.ai_byok.enabled' => true]);
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['site' => ['sites' => 2], 'ai_byok' => []], null, null, 'media');
        }
    });

    $this->actingAs($this->anna)->post("/gestionale/sito/{$this->id}/rigenera")
        ->assertSessionHasErrors(['regenerate' => 'Per far scrivere il sito all\'AI serve la tua chiave AI: aggiungila in Gestione → AI con la tua chiave. Non consumi nessuna rigenerazione.']);
    expect(($this->left)())->toBe(20);
    $this->actingAs($this->anna)->get("/gestionale/sito/{$this->id}")->assertInertia(fn ($p) => $p->where('aiFeature', true)->where('ownKey', false));
});
