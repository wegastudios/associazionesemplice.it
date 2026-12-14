<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Contracts\SiteSupportTickets;
use App\Modules\Sito\Mail\SiteModuleNotice;
use App\Modules\Sito\Services\SiteError;
use App\Modules\Sito\Services\SiteModules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// Moduli script: solo ciò che lo staff approva va sul sito; la modifica non toglie il modulo approvato finché non è decisa.
beforeEach(function (): void {
    $this->alpha = $this->createOrg('Circolo Alfa');
    $this->beta = $this->createOrg('Circolo Beta');
    $this->site = (string) Str::uuid7();
    $this->user = (string) Str::uuid7();
    $this->staff = (string) Str::uuid7();
    $this->tickets = new class implements SiteSupportTickets
    {
        /** @var list<string> */
        public array $opened = [];

        /** @var list<string> */
        public array $closed = [];

        public function open(string $requestUuid, string $orgId, string $siteId, string $moduleId, string $moduleName): void
        {
            $this->opened[] = $moduleName;
        }

        public function close(string $requestUuid, string $note): void
        {
            $this->closed[] = $note;
        }
    };
    app()->instance(SiteSupportTickets::class, $this->tickets);
    $this->modules = app(SiteModules::class);
    $this->send = fn (string $code = 'window.x = 1;', ?string $replaces = null, ?string $name = 'Chat'): string => $this->modules->submit(
        $this->alpha->id, $this->site, $name, 'marketing', $code, ['https://cdn.example.org/chat.js'], ['api.example.org'], Responsibility::VERSION, $this->user, $replaces
    );
});

it('invia, apre il ticket, e solo dopo l\'approvazione il modulo è attivo', function (): void {
    $id = ($this->send)();

    expect($this->modules->active($this->alpha->id, $this->site))->toBe([])
        ->and($this->tickets->opened)->toBe(['Chat'])
        ->and($this->modules->pending())->toHaveCount(1);

    $this->modules->approve($id, $this->staff);
    $active = $this->modules->active($this->alpha->id, $this->site);

    expect($active)->toHaveCount(1)
        ->and($active[0]['hosts'])->toBe(['cdn.example.org', 'api.example.org'])
        ->and($this->tickets->closed)->toBe(['Modulo approvato.'])
        ->and($this->modules->active($this->beta->id, $this->site))->toBe([])
        ->and(fn () => $this->modules->approve($id, $this->staff))->toThrow(SiteError::class, 'non è più in attesa');
});

it('la modifica lascia attivo il modulo approvato finché non è decisa', function (): void {
    $first = ($this->send)();
    $this->modules->approve($first, $this->staff);
    $second = ($this->send)('window.x = 2;', $first);

    expect($this->modules->active($this->alpha->id, $this->site)[0]['code'])->toBe('window.x = 1;')
        ->and(fn () => ($this->send)('window.x = 3;', $first))->toThrow(SiteError::class, 'già una modifica in attesa');

    $this->modules->reject($second, $this->staff, 'Contiene un tracciamento non dichiarato.');
    expect($this->modules->active($this->alpha->id, $this->site)[0]['code'])->toBe('window.x = 1;');

    $third = ($this->send)('window.x = 3;', $first);
    $this->modules->approve($third, $this->staff);

    expect(array_column($this->modules->active($this->alpha->id, $this->site), 'code'))->toBe(['window.x = 3;']);
});

it('un ente non tocca i moduli di un altro; spegnere e riaccendere non chiede lo staff', function (): void {
    $id = ($this->send)();
    $this->modules->withdraw($this->beta->id, $id, $this->user);
    expect($this->modules->pending())->toHaveCount(1);
    $this->modules->approve($id, $this->staff);

    $this->modules->setActive($this->beta->id, $id, false, $this->user);
    expect($this->modules->active($this->alpha->id, $this->site))->toHaveCount(1);
    $this->modules->setActive($this->alpha->id, $id, false, $this->user);
    expect($this->modules->active($this->alpha->id, $this->site))->toBe([]);
    $this->modules->setActive($this->alpha->id, $id, true, $this->user);
    expect($this->modules->disableAll($this->alpha->id, $this->site, $this->staff))->toBe(1)
        ->and($this->modules->active($this->alpha->id, $this->site))->toBe([]);
});

it('rifiuta senza presa visione, tag, host non pubblici, troppi moduli e codice troppo lungo', function (): void {
    $submit = fn (string $code, array $sources = [], array $hosts = [], ?int $version = Responsibility::VERSION, string $category = 'marketing') => $this->modules->submit($this->alpha->id, $this->site, 'M', $category, $code, $sources, $hosts, $version, $this->user);

    expect(fn () => $submit('a()', version: null))->toThrow(SiteError::class, 'accettare')
        ->and(fn () => $submit('<script src="x"></script>'))->toThrow(SiteError::class, 'senza i tag')
        ->and(fn () => $submit('', ['http://example.org/a.js']))->toThrow(SiteError::class, 'https')
        ->and(fn () => $submit('', ['https://127.0.0.1/a.js']))->toThrow(SiteError::class, 'dominio pubblico')
        ->and(fn () => $submit('a()', hosts: ['localhost']))->toThrow(SiteError::class, 'Host non valido')
        ->and(fn () => $submit(str_repeat('a', SiteModules::MAX_BYTES + 1)))->toThrow(SiteError::class, 'troppo lungo')
        ->and(fn () => $submit('a()', category: 'media'))->toThrow(SiteError::class, 'tipologia')
        ->and(fn () => $submit(''))->toThrow(SiteError::class, 'Scrivi il codice');

    foreach (range(1, SiteModules::MAX_PER_SITE) as $n) {
        $submit('a'.$n.'()');
    }
    expect(fn () => $submit('b()'))->toThrow(SiteError::class, 'Hai già 8 moduli');
});

it('il registro si scrive e si legge soltanto, e la cancellazione del sito lo conserva', function (): void {
    $id = ($this->send)();
    $this->modules->approve($id, $this->staff);
    $this->modules->purgeSite($this->alpha->id, $this->site);

    expect(DB::connection('pgsql')->table('core.site_modules')->count())->toBe(0)
        ->and(DB::connection('pgsql')->table('core.site_module_log')->orderBy('at')->pluck('action')->sort()->values()->all())->toBe(['approved', 'submitted'])
        ->and(fn () => DB::connection('pgsql')->transaction(fn () => DB::connection('pgsql')->table('core.site_module_log')->delete()))->toThrow(QueryException::class);
});

// Le tabelle dei moduli sono centrali, senza RLS: l'isolamento tra associazioni sta nel filtro per org_id del codice.
it('un ente non vede, non carica, non modifica i moduli di un altro né lascia righe nel suo registro', function (): void {
    $id = ($this->send)();
    $this->modules->approve($id, $this->staff);
    $log = fn (): array => DB::connection('pgsql')->table('core.site_module_log')->orderBy('at')->get(['org_id', 'action'])->map(fn (object $r): string => $r->org_id.' '.$r->action)->sort()->values()->all();
    $before = $log();

    expect($this->modules->forSite($this->beta->id, $this->site))->toBe([])
        ->and($this->modules->active($this->beta->id, $this->site))->toBe([])
        ->and($this->modules->disableAll($this->beta->id, $this->site, $this->staff))->toBe(0)
        ->and(fn () => $this->modules->submit($this->beta->id, $this->site, 'Copia', 'marketing', 'b()', [], [], Responsibility::VERSION, $this->user, $id))->toThrow(SiteError::class, 'non è più quello approvato');
    $this->modules->setActive($this->beta->id, $id, false, $this->user);
    $this->modules->withdraw($this->beta->id, $id, $this->user);
    $this->modules->purgeSite($this->beta->id, $this->site);

    expect($this->modules->forSite($this->alpha->id, $this->site))->toHaveCount(1)
        ->and($this->modules->active($this->alpha->id, $this->site))->toHaveCount(1)
        ->and($log())->toBe($before)
        ->and(array_values(array_filter($before, fn (string $row): bool => ! str_starts_with($row, $this->alpha->id))))->toBe([]);
});

it('non si sostituisce da un sito il modulo di un altro sito dello stesso ente', function (): void {
    $id = ($this->send)();
    $this->modules->approve($id, $this->staff);

    expect(fn () => $this->modules->submit($this->alpha->id, (string) Str::uuid7(), 'Altro', 'marketing', 'b()', [], [], Responsibility::VERSION, $this->user, $id))
        ->toThrow(SiteError::class, 'non è più quello approvato');
});

it('avvisa titolare e amministratori a ogni cambio, non gli altri operatori né gli altri enti', function (): void {
    Notification::fake();
    foreach ([['titolare@example.com', OrgRole::Owner], ['admin@example.com', OrgRole::Admin], ['operatore@example.com', OrgRole::Operator]] as [$email, $role]) {
        $this->addOperator($this->alpha, $this->createUser($email, twoFactor: true), $role);
    }
    $this->addOperator($this->beta, $this->createUser('altro@example.com', twoFactor: true), OrgRole::Owner);
    $sent = function (): array {
        $out = [];
        Notification::assertSentOnDemand(SiteModuleNotice::class, function (SiteModuleNotice $n, array $channels, object $to) use (&$out): bool {
            $out[] = $n->action.' '.$to->routes['mail'];

            return true;
        });
        sort($out);

        return $out;
    };

    $id = ($this->send)();
    expect($sent())->toBe(['submitted admin@example.com', 'submitted titolare@example.com']);

    $this->modules->approve($id, $this->staff);
    $this->modules->setActive($this->alpha->id, $id, false, $this->user);
    $this->modules->setActive($this->alpha->id, $id, true, $this->user);
    $this->modules->disableAll($this->alpha->id, $this->site, $this->staff);
    $second = ($this->send)('b()', name: 'Altro');
    $this->modules->reject($second, $this->staff, 'Non va.');
    $third = ($this->send)('c()', name: 'Terzo');
    $this->modules->withdraw($this->alpha->id, $third, $this->user);

    $actions = array_values(array_unique(array_map(static fn (string $line): string => explode(' ', $line)[0], $sent())));
    expect($actions)->toBe(['approved', 'disabled', 'disabled_by_staff', 'enabled', 'rejected', 'submitted', 'withdrawn'])
        ->and(implode(' ', $sent()))->not->toContain('operatore@')->not->toContain('altro@');
});
