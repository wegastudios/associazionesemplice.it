<?php

declare(strict_types=1);

use App\Modules\Ai\Contracts\DefinedMetric;
use App\Modules\Ai\Contracts\MetricQuery;
use App\Modules\Ai\Contracts\MetricSource;
use App\Modules\Ai\Contracts\MetricTable;
use App\Modules\Ai\Models\AiQuestion;
use App\Modules\Ai\Questions\DataQuestions;
use App\Modules\Ai\Questions\MetricCatalog;
use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// Domande sui dati: l'AI sceglie una metrica del catalogo, il gestionale la esegue e scrive i numeri; mai righe all'AI.
/** @param  list<string>  $packages */
function questionPackages(array $packages): void
{
    app()->forgetScopedInstances();
    app()->instance(Entitlements::class, new readonly class($packages) implements Entitlements
    {
        /** @param  list<string>  $packages */
        public function __construct(private array $packages) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, array_fill_keys($this->packages, []), null, null, 'media');
        }
    });
}

/** La risposta finta del fornitore (OpenAI) con la scelta dell'AI. @param  array<string, mixed>  $choice */
function aiChooses(array $choice): void
{
    Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode($choice)]]]])]);
}

beforeEach(function (): void {
    config(['saas.ai_byok.enabled' => true, 'saas.ai_questions.enabled' => true]);
    $this->alfa = $this->createOrg('Circolo Alfa');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $this->anna, OrgRole::Owner);
    $this->withSession(['auth.password_confirmed_at' => time()]); // salvare e togliere la chiave chiedono la password
    questionPackages(['ai_byok']);
    $this->actingAs($this->anna)->put('/gestionale/ai', ['provider' => 'openai', 'model' => 'gpt-4o-mini', 'api_key' => 'sk-domande'])->assertSessionHasNoErrors();

    // Una metrica di prova: serie di anni e una suddivisione di persone.
    app()->instance('test.metrics', new readonly class implements MetricSource
    {
        public function metrics(): array
        {
            return [
                new DefinedMetric('test.series', 'Serie di prova', 'Valori per anno.', Ability::ViewPeople, ['years'], static fn (MetricQuery $q): MetricTable => new MetricTable(
                    'Anno', ['Valore'], array_map(static fn (int $y): array => ['label' => (string) $y, 'values' => [($y - 2020) * 100]], $q->years), MetricTable::COUNT, series: true,
                )),
                new DefinedMetric('test.people', 'Persone di prova', 'Persone per gruppo.', Ability::ViewPeople, ['date'], static fn (MetricQuery $q): MetricTable => new MetricTable(
                    'Gruppo', ['Persone'], [['label' => 'A', 'values' => [3]], ['label' => 'B', 'values' => [12]]], MetricTable::COUNT, people: true,
                )),
            ];
        }
    });
    app()->tag(['test.metrics'], MetricSource::TAG);
});

it('senza la funzione accesa la pagina non esiste', function (): void {
    config(['saas.ai_questions.enabled' => false]);
    questionPackages(['ai_byok']);
    $this->actingAs($this->anna)->get('/gestionale/domande-sui-dati')->assertNotFound();
});

it('risponde con i numeri del gestionale, la media e senza mandare dati al fornitore', function (): void {
    aiChooses(['metric' => 'test.series', 'years' => [2022, 2023, 2024], 'aggregate' => 'avg']);

    $this->actingAs($this->anna)->post('/gestionale/domande-sui-dati', ['question' => 'Media degli ultimi tre anni?'])->assertSessionHasNoErrors();

    $this->actingAs($this->anna)->get('/gestionale/domande-sui-dati')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Ai/Domande')
        ->where('ready', true)
        ->where('history.0.question', 'Media degli ultimi tre anni?')
        ->where('history.0.answer.rows', [['2022', '200'], ['2023', '300'], ['2024', '400']])
        ->where('history.0.answer.extra', ['Media', '300']));

    // Al fornitore vanno la domanda e il catalogo, mai i risultati.
    Http::assertSent(fn ($r) => str_contains((string) json_encode($r->data()), 'test.series') && ! str_contains((string) json_encode($r->data()), '"400"'));

    // La domanda è cifrata e il registro ha la metrica, non il testo.
    $raw = (array) $this->orgContext()->run($this->alfa->id, fn () => DB::table('app.ai_questions')->first());
    expect(str_contains(print_r($raw, true), 'Media degli ultimi'))->toBeFalse();
    $log = $this->orgContext()->run($this->alfa->id, fn () => DB::table('audit.log')->where('action', 'ai.question_asked')->first());
    expect($log)->not->toBeNull()->and(str_contains(print_r($log, true), 'Media degli ultimi'))->toBeFalse();
});

it('nelle suddivisioni di persone i valori sotto 5 diventano «meno di 5» e non si fanno medie', function (): void {
    aiChooses(['metric' => 'test.people', 'date' => '2020-01-01', 'aggregate' => 'sum']);

    $this->actingAs($this->anna)->post('/gestionale/domande-sui-dati', ['question' => 'Persone per gruppo?'])->assertSessionHasNoErrors();

    $answer = $this->orgContext()->run($this->alfa->id, fn () => AiQuestion::query()->sole()->answer);
    expect($answer['rows'])->toBe([['A', 'meno di 5'], ['B', '12']])->and($answer['extra'])->toBeNull();
});

it('una metrica inventata o fuori dai permessi non si esegue', function (): void {
    aiChooses(['metric' => 'soci.elenco_completo', 'reason' => 'Posso dirti quanti soci ci sono, non chi sono.']);
    $this->actingAs($this->anna)->post('/gestionale/domande-sui-dati', ['question' => 'Dammi i nomi dei soci'])->assertSessionHasNoErrors();

    $answer = $this->orgContext()->run($this->alfa->id, fn () => AiQuestion::query()->sole()->answer);
    expect($answer['found'])->toBeFalse()->and($answer['reason'])->toBe('Posso dirti quanti soci ci sono, non chi sono.');

    // Il preventivo esiste solo con la sua funzione accesa.
    $op = new Operator($this->anna->id, $this->alfa->id, 'Circolo Alfa', OrgRole::Owner);
    $this->orgContext()->enter($this->alfa->id);
    expect(array_keys(app(MetricCatalog::class)->forOperator($op)))->not->toContain('budget.compare');
});

it('una risposta del fornitore che non è JSON dà un messaggio e non salva nulla', function (): void {
    Http::fake(['api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => 'Sono 143 soci']]]])]);

    $this->actingAs($this->anna)->post('/gestionale/domande-sui-dati', ['question' => 'Quanti soci?'])->assertSessionHasErrors('question');
    expect($this->orgContext()->run($this->alfa->id, fn () => AiQuestion::query()->count()))->toBe(0);
});

it('ognuno vede e cancella solo le sue domande; dopo i giorni di conservazione si cancellano', function (): void {
    aiChooses(['metric' => 'test.series', 'years' => [2024]]);
    $this->actingAs($this->anna)->post('/gestionale/domande-sui-dati', ['question' => 'Uno'])->assertSessionHasNoErrors();
    $this->actingAs($this->anna)->post('/gestionale/domande-sui-dati', ['question' => 'Due'])->assertSessionHasNoErrors();

    $bruno = $this->createUser('bruno@example.com', twoFactor: true);
    $this->addOperator($this->alfa, $bruno, OrgRole::Admin);
    $this->actingAs($bruno)->get('/gestionale/domande-sui-dati')->assertInertia(fn (Assert $p) => $p->has('history', 0));

    $this->orgContext()->enter($this->alfa->id);
    $first = AiQuestion::query()->orderBy('created_at')->firstOrFail();
    $this->actingAs($bruno)->delete('/gestionale/domande-sui-dati/'.$first->id);
    $this->orgContext()->enter($this->alfa->id);
    expect(AiQuestion::query()->count())->toBe(2);

    $this->actingAs($this->anna)->delete('/gestionale/domande-sui-dati/'.$first->id);
    $this->orgContext()->enter($this->alfa->id);
    expect(AiQuestion::query()->count())->toBe(1);

    // La tabella non ha UPDATE: si va avanti nel tempo invece di retrodatare.
    expect(app(DataQuestions::class)->purge(90))->toBe(0);
    $this->travel(91)->days();
    expect(app(DataQuestions::class)->purge(90))->toBe(1);
});

it('tutte le metriche dei moduli girano su un\'associazione vuota', function (): void {
    $this->orgContext()->enter($this->alfa->id);
    $year = (int) date('Y');
    $q = new MetricQuery([$year - 1, $year], $year, date('Y-m-d'), null, 1);
    $ids = [];
    foreach (app(MetricCatalog::class)->all() as $id => $metric) {
        $kinds = array_keys($metric->kinds());
        $table = $metric->run(new MetricQuery($q->years, $q->year, $q->date, $kinds[0] ?? null, 1));
        expect($table)->toBeInstanceOf(MetricTable::class);
        $ids[] = $id;
    }
    expect($ids)->toContain('members.active', 'members.new', 'members.by_type', 'ledger.totals', 'ledger.monthly', 'ledger.by_category', 'statement.sections',
        'accounts.balances', 'ledger.membership_fees', 'ledger.donations', 'activities.results', 'budget.compare', 'activities.count', 'activities.participants');
});
