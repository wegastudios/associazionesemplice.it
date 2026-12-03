<?php

declare(strict_types=1);

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Contracts\ImageGeneration;
use App\Modules\Ai\Models\AiUsage;
use App\Modules\Ai\Services\AiKeys;
use App\Modules\Cifratura\Contracts\StorageFull;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Illuminate\Support\Facades\Http;

// Immagini e loghi con la chiave propria: solo OpenAI e Gemini, tetto mensile «image», spazio del piano.
const PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

function useProvider(object $test, string $provider, string $model): void
{
    app(OrgContext::class)->enter($test->alfa->id);
    app(AiKeys::class)->save($provider, $model, 'chiave-prova');
}

beforeEach(function (): void {
    config(['saas.ai_byok.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['ai_byok' => []], null, null, 'media');
        }
    });
});

it('con OpenAI produce un\'immagine e conta una richiesta del tetto «image»', function (): void {
    useProvider($this, 'openai', 'gpt-4o-mini');
    Http::fake(['api.openai.com/v1/images/generations' => Http::response(['data' => [['b64_json' => PNG_1X1]]])]);

    $ai = app(ImageGeneration::class);
    $image = $ai->generate('Un logo semplice con una quercia');

    expect($ai->available())->toBeTrue()
        ->and($image->mime)->toBe('image/png')
        ->and(getimagesizefromstring($image->bytes)[0] ?? 0)->toBe(1)
        ->and(AiUsage::query()->where('purpose', 'image')->sole()->used)->toBe(1);
    Http::assertSent(fn ($r) => $r->header('Authorization') === ['Bearer chiave-prova'] && ($r['model'] ?? '') === 'gpt-image-1');
});

it('con Gemini legge l\'immagine dalla risposta', function (): void {
    useProvider($this, 'gemini', 'gemini-2.5-flash');
    Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [
        ['text' => 'ecco'],
        ['inlineData' => ['mimeType' => 'image/png', 'data' => PNG_1X1]],
    ]]]]])]);

    $image = app(ImageGeneration::class)->generate('Un logo');

    expect($image->mime)->toBe('image/png')->and(strlen($image->bytes))->toBeGreaterThan(10);
    Http::assertSent(fn ($r) => str_contains($r->url(), 'gemini-2.5-flash-image') && $r->header('x-goog-api-key') === ['chiave-prova']);
});

it('con Anthropic o Mistral le immagini non sono disponibili e non si chiama nessuno', function (): void {
    Http::fake();
    foreach ([['anthropic', 'claude-haiku-5-5'], ['mistral', 'mistral-small-latest']] as [$provider, $model]) {
        useProvider($this, $provider, $model);
        $ai = app(ImageGeneration::class);

        expect($ai->available())->toBeFalse()
            ->and(fn () => $ai->generate('Un logo'))->toThrow(AiError::class, 'non è disponibile per le immagini');
    }
    Http::assertNothingSent();
    expect(AiUsage::query()->count())->toBe(0);
});

it('senza chiave o senza il pacchetto non è disponibile', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    expect(app(ImageGeneration::class)->available())->toBeFalse()
        ->and(fn () => app(ImageGeneration::class)->generate('Un logo'))->toThrow(AiError::class);
});

it('il tetto mensile vale e una richiesta che fallisce o non è un\'immagine non conta', function (): void {
    useProvider($this, 'openai', 'gpt-4o');
    config(['saas.ai.caps.image' => 1]);
    Http::fake(['api.openai.com/v1/images/generations' => Http::sequence()
        ->push([], 500)
        ->push(['data' => [['b64_json' => base64_encode('non sono un\'immagine')]]])
        ->push(['data' => [['url' => 'https://esempio.test/x.png']]])
        ->push(['data' => [['b64_json' => PNG_1X1]]])
        ->push(['data' => [['b64_json' => PNG_1X1]]])]);
    $ai = app(ImageGeneration::class);

    expect(fn () => $ai->generate('uno'))->toThrow(AiError::class)
        ->and(fn () => $ai->generate('due'))->toThrow(AiError::class, 'immagine valida')
        ->and(fn () => $ai->generate('tre'))->toThrow(AiError::class)
        ->and(AiUsage::query()->where('purpose', 'image')->sole()->used)->toBe(0);

    $ai->generate('quattro');
    expect(fn () => $ai->generate('cinque'))->toThrow(AiError::class, 'limite tecnico di 1 immagini');
});

it('con lo spazio del piano esaurito non consegna e non conta', function (): void {
    useProvider($this, 'openai', 'gpt-4o');
    Http::fake(['api.openai.com/*' => Http::response(['data' => [['b64_json' => PNG_1X1]]])]);
    app()->instance(StorageQuota::class, new class implements StorageQuota
    {
        public function assertRoom(string $orgId, int $incomingBytes): void
        {
            throw new StorageFull('Lo spazio del piano è esaurito.');
        }
    });
    app()->forgetScopedInstances();

    expect(fn () => app(ImageGeneration::class)->generate('Un logo'))->toThrow(AiError::class, 'spazio del piano')
        ->and(AiUsage::query()->where('purpose', 'image')->sole()->used)->toBe(0);
});

it('rifiuta una descrizione vuota o troppo lunga', function (): void {
    useProvider($this, 'openai', 'gpt-4o');
    Http::fake();
    $ai = app(ImageGeneration::class);

    expect(fn () => $ai->generate('   '))->toThrow(AiError::class)
        ->and(fn () => $ai->generate(str_repeat('a', 1001)))->toThrow(AiError::class);
    Http::assertNothingSent();
});
