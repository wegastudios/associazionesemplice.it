<?php

declare(strict_types=1);

use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OwnerExportFailed;
use App\Modules\Core\Contracts\OwnerExports;
use App\Modules\Core\Export\FullExports;
use App\Modules\Core\Export\OwnerExportReadyNotification;
use App\Modules\Core\Jobs\BuildFullExport;
use App\Modules\Core\Jobs\PrepareAllOwnerExports;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/*
 * Copia completa per il titolare chiesta dalla piattaforma (risposta dei consulenti del 2/12/2026: se chiudiamo il
 * servizio, esportazione completa per tutti): stessa copia di sicurezza, a nome del titolare, scaricabile per giorni,
 * con l'email quando è pronta; dal comando per tutte le associazioni. Dati inventati.
 */

beforeEach(function (): void {
    $this->org = $this->createOrg('Polisportiva Alfa');
    $this->orgContext()->run($this->org->id, function (): void {
        $p = Person::create(['first_name' => 'Mario', 'last_name' => 'Rossi']);
        app(MembershipService::class)->renewWithPayment($p->id, Account::query()->sole()->id, 3000);
    });
});

it('prepara la copia per il titolare, scaricabile per i giorni scelti, e gli manda l\'email quando è pronta', function (): void {
    Notification::fake();
    Queue::fake();
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);

    $id = app(OwnerExports::class)->prepareForOwner($this->org->id, 30, null);
    Queue::assertPushed(BuildFullExport::class, 1);

    $this->orgContext()->run($this->org->id, function () use ($id, $owner): void {
        app(FullExports::class)->run($id);
        $row = DB::table('app.full_exports')->where('id', $id)->first();
        expect($row->status)->toBe('ready')
            ->and($row->user_id)->toBe($owner->id)
            ->and($row->with_certificates)->toBeTrue()
            ->and(now()->addDays(29)->lt((string) $row->expires_at))->toBeTrue();
    });
    Notification::assertSentTo($owner, OwnerExportReadyNotification::class);

    // Il promemoria ha la scadenza scritta: la pulizia delle copie di qualche ora non la tocca.
    expect(app(FullExports::class)->purgeExpired())->toBe(0);
    $marker = FullExports::marker($this->org->id, $id);
    touch($marker, time() - 7 * 86400);
    expect(app(FullExports::class)->purgeExpired())->toBe(0)
        ->and(is_file($marker))->toBeTrue();
});

it('senza titolare la copia non si prepara e lo dice', function (): void {
    expect(fn () => app(OwnerExports::class)->prepareForOwner($this->org->id, 30, null))->toThrow(OwnerExportFailed::class);
});

it('il comando prepara le copie di tutte le associazioni attive e dice quante', function (): void {
    Queue::fake();
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $this->createOrg('Circolo senza titolare');

    $this->artisan('saas:export:owners', ['--all' => true, '--days' => 15])
        ->expectsOutputToContain('Copie in coda: 1. Non preparate: 1.')
        ->assertFailed();
    Queue::assertPushed(BuildFullExport::class, 1);

    $this->artisan('saas:export:owners')->assertFailed();
    $this->artisan('saas:export:owners', ['--all' => true, '--days' => 99])->assertFailed();
});

it('il registro dello staff segue la copia: in coda, in preparazione, pronta con la scadenza, poi scaduta', function (): void {
    Notification::fake();
    Queue::fake();
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);

    $id = app(OwnerExports::class)->prepareForOwner($this->org->id, 10, null);
    $copies = app(OwnerExports::class)->copies();
    expect($copies)->toHaveCount(1)
        ->and($copies[0])->toMatchArray(['org_id' => $this->org->id, 'org_name' => 'Polisportiva Alfa', 'days' => 10, 'status' => 'queued', 'expires_at' => null]);

    $this->orgContext()->run($this->org->id, fn () => app(FullExports::class)->run($id));
    $copy = app(OwnerExports::class)->copies()[0];
    expect($copy['status'])->toBe('ready')->and($copy['expires_at'])->not->toBeNull();

    $this->travel(11)->days();
    expect(app(OwnerExports::class)->copies()[0]['status'])->toBe('expired');
});

it('la copia che non si prepara resta nel registro con il motivo; quella interrotta risulta non riuscita', function (): void {
    Queue::fake();
    expect(fn () => app(OwnerExports::class)->prepareForOwner($this->org->id, 30, null))->toThrow(OwnerExportFailed::class);
    $copy = app(OwnerExports::class)->copies()[0];
    expect($copy['status'])->toBe('not_prepared')->and($copy['reason'])->toContain('titolare');

    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $id = app(OwnerExports::class)->prepareForOwner($this->org->id, 30, null);
    app(FullExports::class)->failedInQueue($this->org->id, $id);
    expect(array_column(app(OwnerExports::class)->copies(), 'status'))->toBe(['failed', 'not_prepared']);
});

it('la richiesta per tutte va in coda e il lavoro chiede la copia di ogni associazione attiva, una volta sola', function (): void {
    Queue::fake();
    $owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $owner, OrgRole::Owner);
    $this->createOrg('Circolo senza titolare');

    $batch = app(OwnerExports::class)->prepareForAll(20, null);
    Queue::assertPushed(PrepareAllOwnerExports::class, fn (PrepareAllOwnerExports $job): bool => $job->batchId === $batch);
    expect(app(OwnerExports::class)->batches()[0])->toMatchArray(['id' => $batch, 'status' => 'queued', 'days' => 20]);

    app(FullExports::class)->runBatch($batch);
    app(FullExports::class)->runBatch($batch);
    Queue::assertPushed(BuildFullExport::class, 1);
    expect(app(OwnerExports::class)->batches()[0])->toMatchArray(['status' => 'done', 'orgs' => 2, 'queued' => 1, 'not_prepared' => 1])
        ->and(array_column(app(OwnerExports::class)->copies($batch), 'status'))->toEqualCanonicalizing(['queued', 'not_prepared'])
        ->and(array_column(app(OwnerExports::class)->copies($batch), 'days'))->toBe([20, 20]);
});
