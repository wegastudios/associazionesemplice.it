<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\PublicContributions;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Sito\Models\Site;
use App\Modules\Sito\Spec\SpecValidator;
use Inertia\Testing\AssertableInertia as Assert;

// Trasparenza: la bozza si precompila dai contributi in contabilità; non pubblica niente da sola.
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
    $this->contributions = new class implements PublicContributions
    {
        public bool $on = true;

        /** @var list<array{date: string, description: string, amount: int}> */
        public array $rows = [['date' => '2027-03-05', 'description' => 'Comune di Prova, centro estivo', 'amount' => 1_234_567], ['date' => '2027-04-01', 'description' => 'Restituzione', 'amount' => -5000]];

        public function enabled(): bool
        {
            return $this->on;
        }

        public function year(int $year): array
        {
            return ['year' => $year, 'rows' => $this->rows, 'total' => 1_229_567, 'threshold' => 1_000_000, 'must_publish' => true, 'due' => ($year + 1).'-06-30', 'published_on' => null];
        }
    };
    app()->instance(PublicContributions::class, $this->contributions);
    $this->actingAs($this->anna)->post('/gestionale/sito', ['label' => 'T', 'profile' => 'aps', 'subdomain' => 'alfa-trasparenza']);
    $this->id = $this->orgContext()->run($this->alfa->id, fn () => Site::query()->sole()->id);
    $this->url = "/gestionale/sito/{$this->id}/trasparenza";
    $this->draft = fn (): array => $this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($this->id)->draft_spec ?? []);
});

it('prepara la pagina nella bozza, la aggiorna senza doppioni e la toglie; il sito resta non pubblicato', function (): void {
    $this->actingAs($this->anna)->put($this->url, ['year' => 2027])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->put($this->url, ['year' => 2027])->assertSessionHasNoErrors();

    $spec = ($this->draft)();
    $pages = array_values(array_filter($spec['pages'], static fn (array $p): bool => $p['slug'] === 'trasparenza'));
    expect(SpecValidator::validate($spec))->toBe([])
        ->and($pages)->toHaveCount(1)
        ->and($pages[0]['sections'])->toHaveCount(1)
        ->and($pages[0]['sections'][0]['locked'])->toBeTrue()
        ->and($pages[0]['sections'][0]['props']['items'][0])->toEqual(['grantor' => 'Comune di Prova, centro estivo', 'amount' => '€ 12.345,67', 'date' => '05/03/2027'])
        ->and($pages[0]['sections'][0]['props']['items'][1]['amount'])->toBe('-€ 50,00')
        ->and($this->orgContext()->run($this->alfa->id, fn () => Site::query()->findOrFail($this->id)->published_version_id))->toBeNull();

    $this->actingAs($this->anna)->delete($this->url)->assertRedirect();
    expect(array_column(($this->draft)()['pages'], 'slug'))->not->toContain('trasparenza');
});

it('a funzione spenta la scheda non c\'è e non si scrive; senza voci lo dice', function (): void {
    $this->contributions->rows = [];
    $this->actingAs($this->anna)->put($this->url, ['year' => 2027])->assertSessionHasErrors('transparency');

    $this->contributions->on = false;
    $this->actingAs($this->anna)->put($this->url, ['year' => 2027])->assertSessionHasErrors('transparency');
    $this->actingAs($this->anna)->get("/gestionale/sito/{$this->id}")->assertInertia(fn (Assert $page) => $page->where('transparency', null));
});
