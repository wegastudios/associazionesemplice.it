<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Mail\LoginLink;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\VitaAssociativa\Services\AssemblyService;
use App\Modules\VitaAssociativa\Services\ConventionService;
use App\Modules\VitaAssociativa\Services\DocumentService;
use App\Modules\VitaAssociativa\Services\PollService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Vita associativa nell'area soci: assemblee con delega, votazioni, convenzioni, documenti. Dati inventati.

/** Votanti scelti dal test (la regola vera sta in Soci). */
final class LifeFakeVoters implements VotingMembers
{
    /** @param  list<string>  $ids */
    public function __construct(public array $ids = []) {}

    public function ids(?string $date = null): array
    {
        return $this->ids;
    }

    public function isVoter(string $personId, ?string $date = null): bool
    {
        return in_array($personId, $this->ids, true);
    }
}

function lifeEntitlements(bool $life): void
{
    app()->instance(Entitlements::class, new class($life) implements Entitlements
    {
        public function __construct(private bool $life) {}

        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []] + ($this->life ? ['association_life' => []] : []), null, null, 'media');
        }
    });
}

beforeEach(function (): void {
    $this->travelTo(new DateTimeImmutable('2026-11-15 10:00:00'));
    config(['saas.association_life.enabled' => true]);
    lifeEntitlements(true);
    $this->org = $this->createOrg('Circolo Alfa');
    $this->base = 'http://'.$this->org->slug.'.associazionesemplice.it/area';
    [$this->mario, $this->anna] = $this->orgContext()->run($this->org->id, function (): array {
        $mario = Person::create(['first_name' => 'Mario', 'last_name' => 'Rossi', 'email' => 'mario@example.com', 'card_number' => '7', 'tax_code' => 'RSSMRA80A01H501U', 'birth_date' => '1980-01-01']);
        app(MembershipService::class)->renewWithPayment($mario->id, Account::query()->sole()->id, 3000);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com']);
        app()->instance(VotingMembers::class, new LifeFakeVoters([$mario->id, $anna->id]));

        return [$mario, $anna];
    });
});

afterEach(function (): void {
    Storage::disk('org_files')->deleteDirectory('/');
});

/** Entra come Mario con email e codice: restituisce il cookie di sessione. */
function lifeLogin(object $test): string
{
    Mail::fake();
    $test->post($test->base.'/accesso', ['email' => 'mario@example.com'])->assertRedirect('/area/accesso');
    $code = '';
    Mail::assertSent(LoginLink::class, function (LoginLink $m) use (&$code): bool {
        $code = $m->code;

        return true;
    });
    $r = $test->post($test->base.'/accesso/codice', ['email' => 'mario@example.com', 'code' => $code])->assertRedirect('/area');

    return (string) $r->getCookie('as_socio', false)?->getValue();
}

it('senza add-on la pagina non esiste e il menu non la mostra', function (): void {
    lifeEntitlements(false);
    $cookie = lifeLogin($this);
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->base.'/vita')->assertNotFound();
    $this->withUnencryptedCookie('as_socio', $cookie)->get($this->base)->assertOk()->assertInertia(fn (Assert $p) => $p->where('member.life', false));
});

it('delega un socio a un\'assemblea convocata e la revoca', function (): void {
    $assembly = $this->orgContext()->run($this->org->id, function (): string {
        $a = app(AssemblyService::class)->save(null, ['title' => 'Assemblea di dicembre', 'kind' => 'ordinary', 'first_call_at' => '2026-12-20T18:00', 'second_call_at' => '2026-12-21T18:00', 'place' => 'Sede', 'agenda' => '1. Rendiconto']);
        app(AssemblyService::class)->convene($a->id, false);

        return $a->id;
    });
    $cookie = lifeLogin($this);
    $as = fn () => $this->withUnencryptedCookie('as_socio', $cookie);

    $as()->get($this->base.'/vita')->assertOk()->assertInertia(fn (Assert $p) => $p->component('AreaSoci/Vita')->where('member.life', true)->has('assemblies', 1)->where('assemblies.0.can_delegate', true)->missing('delegates'));
    // Nome non riconosciuto (e quello di se stesso): resta da verificare, stessa risposta, nessun nome rivelato.
    $as()->post($this->base."/vita/assemblee/{$assembly}/delega", ['delegate' => 'Luca Sconosciuto'])->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $s): bool => str_contains($s, 'la segreteria controlla'));
    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->where('assemblies.0.pending_delegate', 'Luca Sconosciuto')->where('assemblies.0.delegated_to', null)->where('assemblies.0.can_delegate', false));
    $as()->post($this->base."/vita/assemblee/{$assembly}/delega/revoca")->assertSessionHasNoErrors();
    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->where('assemblies.0.pending_delegate', null)->where('assemblies.0.can_delegate', true));
    $as()->post($this->base."/vita/assemblee/{$assembly}/delega", ['delegate' => 'mario rossi'])->assertSessionHas('status', fn (string $s): bool => str_contains($s, 'la segreteria controlla')); // a se stesso: mai
    $as()->post($this->base."/vita/assemblee/{$assembly}/delega/revoca");
    // Nome esatto (anche «Cognome Nome», maiuscole e spazi a parte): delega registrata.
    $as()->post($this->base."/vita/assemblee/{$assembly}/delega", ['delegate' => '  VERDI   anna '])->assertSessionHas('status', 'Delega registrata.');
    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->where('assemblies.0.delegated_to', $this->anna->id)->where('assemblies.0.pending_delegate', null)->where('assemblies.0.can_delegate', false));
    $as()->post($this->base."/vita/assemblee/{$assembly}/delega/revoca")->assertSessionHasNoErrors();
    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->where('assemblies.0.delegated_to', null));
});

it('vota una volta sola; i risultati si vedono a votazione chiusa se la segreteria lo ha deciso', function (): void {
    $poll = $this->orgContext()->run($this->org->id, fn (): string => app(PollService::class)->save(null, [
        'kind' => 'vote', 'title' => 'Quota associativa', 'question' => 'Aumentare la quota?', 'opens_at' => now('Europe/Rome')->subHour()->format('Y-m-d\TH:i'),
        'closes_at' => now('Europe/Rome')->addDay()->format('Y-m-d\TH:i'), 'options' => "Sì\nNo", 'secret' => true, 'show_results' => true,
    ])->id);
    $opt = $this->orgContext()->run($this->org->id, fn (): string => app(PollService::class)->options($poll)[0]['id']);
    $cookie = lifeLogin($this);
    $as = fn () => $this->withUnencryptedCookie('as_socio', $cookie);

    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->has('polls', 1)->where('polls.0.can_vote', true)->where('polls.0.results', false));
    $as()->post($this->base."/vita/votazioni/{$poll}/voto", ['choices' => [$opt]])->assertSessionHasNoErrors();
    $as()->post($this->base."/vita/votazioni/{$poll}/voto", ['choices' => [$opt]])->assertSessionHasErrors('life');
    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->where('polls.0.voted', true)->where('polls.0.can_vote', false));

    $this->travel(2)->days();
    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->where('polls.0.results', true)->where('polls.0.voters', 1)->where('polls.0.options.0.count', 1));
});

it('convenzioni valide per il socio in regola e documenti per i soci', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        app(ConventionService::class)->save(null, ['name' => 'Bar Centrale', 'benefit' => 'Sconto del 10%', 'audience' => 'all']);
        app(ConventionService::class)->save(null, ['name' => 'Palestra', 'benefit' => 'Mese gratis', 'audience' => 'types', 'types' => ['volunteer']]);
        app(DocumentService::class)->save(null, ['title' => 'Statuto', 'visibility' => 'members'], UploadedFile::fake()->createWithContent('statuto.pdf', '%PDF-1.4 statuto'));
        app(DocumentService::class)->save(null, ['title' => 'Interno', 'visibility' => 'staff'], UploadedFile::fake()->createWithContent('interno.pdf', '%PDF-1.4 interno'));
    });
    $cookie = lifeLogin($this);
    $as = fn () => $this->withUnencryptedCookie('as_socio', $cookie);

    $as()->get($this->base.'/vita')->assertInertia(fn (Assert $p) => $p->has('conventions', 1)->where('conventions.0.name', 'Bar Centrale')->has('documents', 1)->where('documents.0.title', 'Statuto'));
    $docId = $this->orgContext()->run($this->org->id, fn (): string => app(DocumentService::class)->all('', 'members')[0]['id']);
    $staffId = $this->orgContext()->run($this->org->id, fn (): string => app(DocumentService::class)->all('', 'staff')[0]['id']);
    $as()->get($this->base."/vita/documenti/{$docId}")->assertOk();
    $as()->get($this->base."/vita/documenti/{$staffId}")->assertNotFound();
});
