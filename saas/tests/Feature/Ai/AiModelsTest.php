<?php

declare(strict_types=1);

use App\Modules\Ai\Services\ModelCatalog;
use App\Modules\Ai\Vendors\Providers;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// Lista mista dei modelli: breve consigliata (config/ai_models.php) + «altri modelli» presi dal fornitore, filtrati e in cache.
beforeEach(function (): void {
    Cache::flush();
    config(['saas.ai_byok.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    $this->withSession(['auth.password_confirmed_at' => time()]); // salvare e togliere la chiave chiedono la password
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['ai_byok' => []], null, null, 'media');
        }
    });
});

it('ogni fornitore ha la sua lista breve nel file di configurazione', function (): void {
    foreach (array_keys(Providers::all()) as $id) {
        $list = ModelCatalog::recommended($id);
        expect(count($list))->toBeGreaterThanOrEqual(2)->toBeLessThanOrEqual(4)
            ->and(Providers::all()[$id]::models())->toBe($list);
    }
});

it('il filtro scarta immagini, audio, embedding e simili e tiene i modelli di testo', function (): void {
    foreach (['text-embedding-3-large', 'whisper-1', 'tts-1', 'dall-e-3', 'gpt-image-1', 'omni-moderation-latest', 'gpt-4o-realtime-preview', 'imagen-3.0', 'gemini-nano-banana-3', 'gemini-3.1-flash-lite-image', 'mistral-embed', 'gpt-3.5-turbo-instruct', ''] as $bad) {
        expect(ModelCatalog::usable($bad))->toBeFalse($bad);
    }
    foreach (['gpt-6.1-terra', 'gpt-5', 'claude-opus-5-5', 'gemini-3.5-flash-lite', 'mistral-large-4-0', 'open-mistral-nemo'] as $good) {
        expect(ModelCatalog::usable($good))->toBeTrue($good);
    }
});

it('ogni fornitore legge il proprio elenco, filtra i modelli non adatti e toglie quelli già consigliati', function (): void {
    Http::fake([
        'api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-6.1-terra'], ['id' => 'gpt-5'], ['id' => 'whisper-1'], ['id' => 'text-embedding-3-small']]]),
        'api.mistral.ai/v1/models' => Http::response(['data' => [['id' => 'mistral-large-4-0'], ['id' => 'open-mistral-nemo'], ['id' => 'mistral-embed']]]),
        'api.anthropic.com/v1/models*' => Http::response(['data' => [['id' => 'claude-opus-5-5'], ['id' => 'claude-fable-5-2']]]),
        'generativelanguage.googleapis.com/v1beta/models*' => Http::response(['models' => [
            ['name' => 'models/gemini-3.8-flash', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-3-flash', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/embedding-001', 'supportedGenerationMethods' => ['embedContent']],
        ]]),
    ]);
    $this->orgContext()->enter($this->alfa->id);
    $catalog = app(ModelCatalog::class);

    expect($catalog->refresh('openai', 'k'))->toBe(['gpt-5'])
        ->and($catalog->refresh('mistral', 'k'))->toBe(['open-mistral-nemo'])
        ->and($catalog->refresh('anthropic', 'k'))->toBe(['claude-fable-5-2'])
        ->and($catalog->refresh('gemini', 'k'))->toBe(['gemini-3-flash'])
        ->and($catalog->others('openai', 'k'))->toBe(['gpt-5'])
        ->and($catalog->others('openai', 'altra-chiave'))->toBe([])
        ->and($catalog->allowed('openai', 'gpt-5', 'k'))->toBeTrue()
        ->and($catalog->allowed('openai', 'gpt-6.1-terra', 'k'))->toBeTrue()
        ->and($catalog->allowed('openai', 'whisper-1', 'k'))->toBeFalse();
    Http::assertSent(fn ($r) => str_contains($r->url(), 'api.anthropic.com/v1/models') && $r->header('x-api-key') === ['k']);
});

it('se la chiamata fallisce o il formato cambia non si ferma nulla e si tiene quello che c\'era', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $catalog = app(ModelCatalog::class);
    Http::fake(['api.openai.com/*' => Http::sequence()
        ->push(['data' => [['id' => 'gpt-5']]])
        ->push([], 500)
        ->push(['risposta' => 'formato nuovo'])
        ->push(['data' => 'non una lista'])]);

    expect($catalog->refresh('openai', 'k'))->toBe(['gpt-5'])
        ->and($catalog->refresh('openai', 'k'))->toBe(['gpt-5'])
        ->and($catalog->refresh('openai', 'k'))->toBe(['gpt-5'])
        ->and($catalog->refresh('openai', 'k'))->toBe(['gpt-5']);

    Http::fake(['api.mistral.ai/*' => Http::response(['data' => [['nome' => 'x']]], 200)]);
    expect($catalog->refresh('mistral', 'k'))->toBe([])->and($catalog->refresh('sconosciuto', 'k'))->toBe([])->and($catalog->refresh('openai', ''))->toBe([]);
    expect(ModelCatalog::recommended('mistral'))->not->toBeEmpty();
});

it('dalla pagina: la prova prende gli altri modelli e un altro modello si può scegliere', function (): void {
    Http::fake([
        'api.openai.com/v1/models' => Http::response(['data' => [['id' => 'gpt-5'], ['id' => 'dall-e-3']]]),
        'api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'ok']]]]),
    ]);
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6-luna', 'api_key' => 'sk-1'])->assertRedirect();
    $this->actingAs($this->anna)->get('/gestionale/ai')->assertInertia(fn (Assert $p) => $p->where('providers.0.others', []));

    $this->actingAs($this->anna)->post('/gestionale/ai/prova')->assertSessionHas('status', 'Collegamento riuscito.');
    $this->actingAs($this->anna)->get('/gestionale/ai')->assertInertia(fn (Assert $p) => $p->where('providers.0.others', ['gpt-5'])->where('providers.0.models.0', 'gpt-6-luna'));

    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-5', 'api_key' => ''])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'dall-e-3', 'api_key' => ''])->assertSessionHasErrors('ai');
});

it('con l\'elenco dei modelli non raggiungibile la prova di collegamento riesce comunque', function (): void {
    Http::fake([
        'api.openai.com/v1/models' => Http::response([], 503),
        'api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'ok']]]]),
    ]);
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-6.1-terra', 'api_key' => 'sk-1'])->assertSessionHasNoErrors();

    $this->actingAs($this->anna)->post('/gestionale/ai/prova')->assertSessionHas('status', 'Collegamento riuscito.');
});
