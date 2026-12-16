<?php

declare(strict_types=1);

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Ai\Models\AiKey;
use App\Modules\Ai\Models\AiUsage;
use App\Modules\Ai\Vendors\Providers;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Http\Middleware\ConfirmPassword;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Models\SiteAiUsage;
use App\Modules\Sito\Services\AiQuota;
use App\Modules\Sito\Services\SiteComposer;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteService;
use App\Modules\Sito\Spec\Profile;
use App\Modules\Sito\Spec\ProfileTemplates;
use App\Modules\Sito\Spec\SpecValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// AI con la propria chiave: fornitori, chiave cifrata che non torna al browser, prova, tetto tecnico e crediti intatti.
/** @param  list<string>  $packages */
function aiPackages(array $packages): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($packages) implements Entitlements
    {
        /** @param  list<string>  $packages */
        public function __construct(private array $packages) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, array_fill_keys($this->packages, ['sites' => 2]), null, null, 'media');
        }
    });
}

beforeEach(function (): void {
    config(['saas.site.enabled' => true, 'saas.ai_byok.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    $this->withSession(['auth.password_confirmed_at' => time()]); // salvare e togliere la chiave chiedono la password
    aiPackages(['site', 'ai_byok']);
});

it('senza il pacchetto la pagina non esiste', function (): void {
    aiPackages(['site']);
    $this->actingAs($this->anna)->get('/gestionale/ai')->assertNotFound();
});

it('salva fornitore, modello e chiave senza mai restituire la chiave', function (): void {
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6-luna', 'api_key' => 'sk-segretissima'])->assertRedirect();

    $page = $this->actingAs($this->anna)->get('/gestionale/ai');
    $page->assertOk()->assertInertia(fn (Assert $p) => $p->component('Ai/Chiavi')
        ->where('settings.provider', 'openai')->where('settings.model', 'gpt-6-luna')->where('settings.hasKey', true)->has('providers', 4));
    expect($page->getContent())->not->toContain('sk-segretissima');

    $raw = (array) $this->orgContext()->run($this->alfa->id, fn () => DB::table('app.ai_keys')->first());
    expect($raw)->not->toBeEmpty()->and(str_contains(print_r($raw, true), 'sk-segretissima'))->toBeFalse();

    // chiave vuota con lo stesso fornitore: resta quella di prima
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6.1-terra', 'api_key' => ''])->assertRedirect();
    expect($this->orgContext()->run($this->alfa->id, fn () => AiKey::query()->sole()->config))->toBe(['api_key' => 'sk-segretissima']);
});

it('rifiuta un modello fuori lista e un fornitore senza chiave', function (): void {
    Http::fake(['*' => Http::response([], 500)]);
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'inventato', 'api_key' => 'k'])->assertSessionHasErrors('ai');
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'mistral', 'model' => 'mistral-small-latest', 'api_key' => ''])->assertSessionHasErrors('ai');
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'altro', 'model' => 'x', 'api_key' => 'k'])->assertSessionHasErrors('ai');
});

it('ogni fornitore parla con la sua API e legge la sua risposta', function (): void {
    Http::fake([
        'api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'uno']]]]),
        'api.mistral.ai/*' => Http::response(['choices' => [['message' => ['content' => 'due']]]]),
        'api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => 'tre']]]),
        'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'quattro']]]]]]),
    ]);

    $out = [];
    foreach (['openai', 'mistral', 'anthropic', 'gemini'] as $id) {
        $out[] = Providers::make($id)?->complete('chiave', Providers::all()[$id]::models()[0], 'sistema', 'utente');
    }
    expect($out)->toBe(['uno', 'due', 'tre', 'quattro']);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'api.anthropic.com') && $r->header('x-api-key') === ['chiave'] && $r->header('anthropic-version') !== []);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'generativelanguage') && $r->header('x-goog-api-key') === ['chiave']);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'api.openai.com') && $r->header('Authorization') === ['Bearer chiave']);
});

it('i modelli che ragionano prima di rispondere si leggono lo stesso: conta solo il testo', function (): void {
    Http::fake([
        'api.anthropic.com/*' => Http::sequence()
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'firma'], ['type' => 'text', 'text' => '{"a":'], ['type' => 'text', 'text' => '1}']]])
            ->push(['stop_reason' => 'max_tokens', 'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'firma'], ['type' => 'text', 'text' => '{"a":']]])
            ->push(['stop_reason' => 'refusal', 'content' => []])
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'firma']]]),
        'generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['thought' => true, 'text' => 'penso'], ['text' => 'uno'], ['text' => ' due']]]]]]),
    ]);
    $claude = Providers::make('anthropic');

    expect($claude?->complete('k', 'claude-haiku-5-5', 's', 'u'))->toBe('{"a":1}')
        ->and(fn () => $claude?->complete('k', 'claude-haiku-5-5', 's', 'u'))->toThrow(RuntimeException::class, 'incompleta')
        ->and(fn () => $claude?->complete('k', 'claude-haiku-5-5', 's', 'u'))->toThrow(RuntimeException::class, 'rifiutato questa richiesta')
        ->and(fn () => $claude?->complete('k', 'claude-haiku-5-5', 's', 'u'))->toThrow(RuntimeException::class, 'formato inatteso')
        ->and(Providers::make('gemini')?->complete('k', 'gemini-3.5-flash-lite', 's', 'u'))->toBe('uno due');
});

it('OpenAI, Mistral e Gemini: ragionamento, risposta incompleta, rifiuto ed errori si riconoscono', function (string $provider, array $body, int $status, string $expected): void {
    Http::fake(['*' => Http::response($body, $status)]);
    $ask = fn (): ?string => Providers::make($provider)?->complete('k', Providers::all()[$provider]::models()[0], 's', 'u');

    if (str_starts_with($expected, '{')) {
        expect($ask())->toBe($expected);
    } else {
        expect($ask)->toThrow(RuntimeException::class, $expected);
    }
})->with([
    'mistral a blocchi' => ['mistral', ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'penso']]], ['type' => 'text', 'text' => '{"a":1}']]]]]], 200, '{"a":1}'],
    'mistral incompleta' => ['mistral', ['choices' => [['finish_reason' => 'model_length', 'message' => ['content' => '{"a":']]]], 200, 'incompleta'],
    'openai testo' => ['openai', ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => '{"a":1}', 'refusal' => null]]]], 200, '{"a":1}'],
    'openai incompleta senza testo' => ['openai', ['choices' => [['finish_reason' => 'length', 'message' => ['content' => null]]]], 200, 'incompleta'],
    'openai rifiuto' => ['openai', ['choices' => [['finish_reason' => 'stop', 'message' => ['content' => null, 'refusal' => 'No.']]]], 200, 'rifiutato questa richiesta'],
    'openai filtro' => ['openai', ['choices' => [['finish_reason' => 'content_filter', 'message' => ['content' => 'met']]]], 200, 'rifiutato questa richiesta'],
    'openai errore nel corpo' => ['openai', ['error' => ['message' => 'guasto']], 200, 'formato inatteso'],
    'openai modello spento' => ['openai', ['error' => ['message' => 'no']], 404, 'non è disponibile'],
    'gemini incompleta' => ['gemini', ['candidates' => [['finishReason' => 'MAX_TOKENS']]], 200, 'incompleta'],
    'gemini filtro' => ['gemini', ['candidates' => [['finishReason' => 'SAFETY']]], 200, 'rifiutato questa richiesta'],
    'gemini domanda bloccata' => ['gemini', ['promptFeedback' => ['blockReason' => 'OTHER']], 200, 'rifiutato questa richiesta'],
    'gemini chiave sbagliata' => ['gemini', ['error' => ['code' => 400, 'details' => [['reason' => 'API_KEY_INVALID']]]], 400, 'La chiave non è valida'],
]);

it('la prova di collegamento dice se la chiave funziona, senza mostrarla', function (): void {
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6-luna', 'api_key' => 'sk-prova']);

    Http::fake([
        'api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-6.1-terra']]]),
        'api.openai.com/v1/chat/completions' => Http::sequence()->push(['choices' => [['message' => ['content' => 'ok']]]])->push(['error' => ['message' => 'sk-prova non va']], 401),
    ]);
    $this->actingAs($this->anna)->post('/gestionale/ai/prova')->assertSessionHas('status', 'Collegamento riuscito.');

    $status = $this->actingAs($this->anna)->post('/gestionale/ai/prova')->getSession()->get('status');
    expect($status)->toContain('La chiave non è valida')->not->toContain('sk-prova');
});

it('con la chiave propria si scrive il sito, vale il tetto di 50 e i crediti inclusi restano intatti', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-byok');
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'api_key' => 'sk-ant']);
    $spec = ProfileTemplates::starter(Profile::Aps, 'Circolo Alfa');
    $spec['site']['tagline'] = 'Scritto con la mia chiave';
    $this->orgContext()->enter($this->alfa->id);
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => "```json\n".json_encode($spec)."\n```"]]])]);

    app(SiteComposer::class)->regenerate($site, 'Circolo Alfa');

    expect(Site::query()->findOrFail($site->id)->draft_spec['site']['tagline'])->toBe('Scritto con la mia chiave')
        ->and(AiUsage::query()->where('purpose', 'site')->sole()->used)->toBe(1)
        ->and(SiteAiUsage::query()->count())->toBe(0)
        ->and(app(AiQuota::class)->remaining())->toBe(20);

    AiUsage::query()->update(['used' => 50]);
    expect(fn () => app(SiteComposer::class)->regenerate($site, 'Circolo Alfa'))->toThrow(SiteError::class, 'limite tecnico');
});

it('il tetto vale per scopo, il fornitore che sbaglia non conta e senza pacchetto non si chiama nessuno', function (): void {
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6-luna', 'api_key' => 'sk-x']);
    $this->orgContext()->enter($this->alfa->id);
    config(['saas.ai.caps.data_question' => 1]);
    Http::fake(['api.openai.com/*' => Http::sequence()->push([], 500)->push(['choices' => [['message' => ['content' => 'uno']]]])]);
    $ai = app(TextGeneration::class);

    expect($ai->available())->toBeTrue()
        ->and(fn () => $ai->complete('data_question', 's', 'u'))->toThrow(AiError::class, 'errore (500)')
        ->and($ai->complete('data_question', 's', 'u'))->toBe('uno')
        ->and(fn () => $ai->complete('data_question', 's', 'u'))->toThrow(AiError::class, 'limite tecnico di 1')
        ->and(AiUsage::query()->where('purpose', 'data_question')->sole()->used)->toBe(1)
        ->and(fn () => $ai->complete('altro', 's', 'u'))->toThrow(InvalidArgumentException::class);

    aiPackages(['site']);
    $this->orgContext()->enter($this->alfa->id);
    $ai = app(TextGeneration::class);
    expect($ai->available())->toBeFalse()
        ->and(fn () => $ai->complete('site', 's', 'u'))->toThrow(AiError::class, 'imposta il fornitore');
    Http::assertSentCount(2);
});

it('se il fornitore sbaglia la rigenerazione con la chiave propria non si conta', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $site = app(SiteService::class)->create('Sito', Profile::Aps, 'alfa-byok-2');
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'gemini', 'model' => 'gemini-3.5-flash-lite', 'api_key' => 'g-key']);

    Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()->push([], 429)->push(['candidates' => [['content' => ['parts' => [['text' => '{"version":1,"pages":"rotto"}']]]]]])]);
    $this->orgContext()->enter($this->alfa->id);
    expect(fn () => app(SiteComposer::class)->regenerate($site, 'Circolo Alfa'))->toThrow(SiteError::class, 'troppe richieste');
    expect(fn () => app(SiteComposer::class)->regenerate($site, 'Circolo Alfa'))->toThrow(SiteError::class)
        ->and(AiUsage::query()->sum('used'))->toEqual(0)
        ->and(SpecValidator::validate(Site::query()->findOrFail($site->id)->draft_spec ?? []))->toBe([]);
});

it('salvare e togliere la chiave chiedono la password, e il registro ha il fornitore ma mai la chiave', function (): void {
    $this->flushSession();
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6-luna', 'api_key' => 'sk-senza-password'])->assertRedirect(route('password.confirm'));
    expect($this->orgContext()->run($this->alfa->id, fn () => AiKey::query()->count()))->toBe(0);

    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6-luna', 'api_key' => 'sk-nel-registro-no'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->delete('/gestionale/ai')->assertSessionHasNoErrors();

    $log = $this->orgContext()->run($this->alfa->id, fn () => DB::table('audit.log')->whereIn('action', ['ai.key_saved', 'ai.key_removed'])->orderBy('action')->get());
    expect($log->pluck('action')->all())->toBe(['ai.key_removed', 'ai.key_saved'])
        ->and(str_contains(print_r($log->all(), true), 'sk-nel-registro-no'))->toBeFalse()
        ->and($this->orgContext()->run($this->alfa->id, fn () => AiKey::query()->count()))->toBe(0);
});

it('dalla pagina la password si chiede senza lasciarla, e la stessa richiesta ripetuta salva', function (): void {
    $this->flushSession();
    $key = ['provider' => 'openai', 'model' => 'gpt-4o-mini', 'api_key' => 'sk-ripetuta'];
    $count = fn (): int => $this->orgContext()->run($this->alfa->id, fn (): int => AiKey::query()->count());

    $this->actingAs($this->anna)->from('/gestionale/ai')->put('/gestionale/ai', $key, ['X-Inertia' => 'true'])
        ->assertRedirect('/gestionale/ai')->assertSessionHasErrors(ConfirmPassword::ERROR);
    expect($count())->toBe(0)->and(session()->getOldInput())->toBe([]);

    $this->postJson('/conferma-password', ['password' => 'sbagliata'])->assertStatus(422);
    $this->postJson('/conferma-password', ['password' => $this::PASSWORD])->assertCreated();
    $this->from('/gestionale/ai')->put('/gestionale/ai', $key, ['X-Inertia' => 'true'])->assertRedirect('/gestionale/ai')->assertSessionHasNoErrors();
    expect($count())->toBe(1);
});

it('con la validazione fallita la chiave non resta nella sessione', function (): void {
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => str_repeat('m', 81), 'api_key' => 'sk-da-non-ricordare'])->assertSessionHasErrors('model');
    expect(session()->getOldInput('api_key'))->toBeNull()->and(session()->getOldInput('provider'))->toBe('openai');
});

it('cancella i conteggi mensili oltre i 12 mesi, mai quelli più recenti', function (): void {
    $this->travelTo('2028-06-15 12:00:00');
    $this->orgContext()->run($this->alfa->id, function (): void {
        foreach (['2027-05-01', '2027-06-01', '2028-06-01'] as $month) {
            AiUsage::query()->create(['month' => $month, 'purpose' => 'site', 'used' => 3]);
        }
    });

    $this->artisan('saas:ai:purge-questions')->expectsOutputToContain('0 domande e 1 conteggi cancellati')->assertSuccessful();
    $this->orgContext()->run($this->alfa->id, function (): void {
        expect(AiUsage::query()->orderBy('month')->pluck('month')->all())->toBe(['2027-06-01', '2028-06-01']);
    });
});
