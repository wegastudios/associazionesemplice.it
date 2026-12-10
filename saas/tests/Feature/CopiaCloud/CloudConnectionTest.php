<?php

declare(strict_types=1);

use App\Modules\CopiaCloud\Home\CloudCopyHome;
use App\Modules\CopiaCloud\Models\CloudConnection;
use App\Modules\CopiaCloud\Models\CloudCopy;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgRole;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Pagina «Copia nel cloud» (docs/COPIA_CLOUD.md): tre dichiarazioni obbligatorie e registrate, permesso chiesto con state e
 * PKCE, ritorno valido una volta sola e per la stessa associazione, token mai al browser, scollega.
 */

const CLOUD_PAGE = '/gestionale/copia-nel-cloud';

beforeEach(function (): void {
    Http::preventStrayRequests();
    config([
        'saas.cloud_copy.enabled' => true,
        'saas.cloud_copy.google' => ['client_id' => 'app-g', 'client_secret' => 'segreto-g'],
        'saas.cloud_copy.microsoft' => ['client_id' => 'app-m', 'client_secret' => 'segreto-m'],
        'app.url' => 'http://localhost',
    ]);
    $this->org = $this->createOrg('Circolo Velico Lario');
    $this->anna = $this->createUser('anna@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->anna, OrgRole::Owner);
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $this->yes = ['org_account' => true, 'eu_data' => true, 'own_deletions' => true];
    $this->start = function (string $provider): array {
        $url = (string) $this->actingAs($this->anna)->post(CLOUD_PAGE.'/collega', ['provider' => $provider] + $this->yes)->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return [$url, $query];
    };
    $this->log = fn (string $action) => $this->orgContext()->run($this->org->id, fn () => DB::table('audit.log')->where('action', $action)->get());
    // Il permesso si decifra solo dentro la sua associazione.
    $this->token = fn () => $this->orgContext()->run($this->org->id, fn () => CloudConnection::query()->first()?->token);
    $this->connection = fn () => $this->orgContext()->run($this->org->id, fn () => CloudConnection::query()->first());
});

it('a funzione spenta la pagina non esiste, e chi non gestisce le impostazioni non la apre', function (): void {
    config(['saas.cloud_copy.enabled' => false]);
    $this->actingAs($this->anna)->get(CLOUD_PAGE)->assertNotFound();

    app()->forgetScopedInstances();
    config(['saas.cloud_copy.enabled' => true]);
    $other = $this->createUser('bruno@example.com', twoFactor: true);
    $this->addOperator($this->org, $other, OrgRole::Operator);
    $this->actingAs($other)->get(CLOUD_PAGE)->assertForbidden();
});

it('offre solo i servizi con l\'app registrata', function (): void {
    config(['saas.cloud_copy.microsoft' => ['client_id' => null, 'client_secret' => null]]);
    $this->actingAs($this->anna)->get(CLOUD_PAGE)->assertOk()->assertInertia(fn (Assert $p) => $p->component('CopiaCloud/Collega')
        ->where('connection', null)->has('providers', 1)->where('providers.0.id', 'google'));
    $this->actingAs($this->anna)->post(CLOUD_PAGE.'/collega', ['provider' => 'microsoft'] + $this->yes)->assertSessionHasErrors('provider');
});

it('senza una delle tre dichiarazioni non si parte e non si registra niente', function (string $missing): void {
    $this->actingAs($this->anna)->post(CLOUD_PAGE.'/collega', ['provider' => 'google', $missing => false] + $this->yes)->assertSessionHasErrors($missing);
    expect(($this->log)('cloud.declarations_accepted'))->toHaveCount(0);
})->with(['org_account', 'eu_data', 'own_deletions']);

it('collega Google: permesso minimo, dichiarazioni nel registro, token cifrato e mai al browser', function (): void {
    [$url, $query] = ($this->start)('google');
    expect($url)->toStartWith('https://accounts.google.com/')->not->toContain('segreto-g')
        ->and($query)->toMatchArray(['client_id' => 'app-g', 'scope' => 'https://www.googleapis.com/auth/drive.file', 'access_type' => 'offline',
            'code_challenge_method' => 'S256', 'redirect_uri' => 'http://localhost'.CLOUD_PAGE.'/ritorno/google']);
    $log = ($this->log)('cloud.declarations_accepted');
    expect($log)->toHaveCount(1)->and((string) $log->first()->details)->toContain('own_deletions')
        ->and($log->first()->actor_id)->toBe($this->anna->id);

    Http::fake(['oauth2.googleapis.com/token' => Http::response(['access_token' => 'accesso-x', 'refresh_token' => 'rinnovo-x', 'expires_in' => 3600, 'scope' => 'https://www.googleapis.com/auth/drive.file'])]);
    $this->get(CLOUD_PAGE.'/ritorno/google?'.http_build_query(['state' => $query['state'], 'code' => 'codice-1']))->assertRedirect()->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $r): bool => $r['code'] === 'codice-1' && $r['redirect_uri'] === $query['redirect_uri']
        && rtrim(strtr(base64_encode(hash('sha256', $r['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);

    expect(($this->connection)())->provider->toBe('google')->state->toBe('active')->include_sensitive->toBeFalse()
        ->and(($this->token)())->toMatchArray(['refresh_token' => 'rinnovo-x', 'access_token' => 'accesso-x'])
        ->and(($this->log)('cloud.connected'))->toHaveCount(1);
    $page = $this->get(CLOUD_PAGE)->assertOk()->assertInertia(fn (Assert $p) => $p->where('connection.label', 'Google Drive')->where('connection.copied', 0));
    expect($page->getContent())->not->toContain('rinnovo-x')->not->toContain('accesso-x');

    // Lo stesso ritorno non vale due volte.
    $this->get(CLOUD_PAGE.'/ritorno/google?'.http_build_query(['state' => $query['state'], 'code' => 'codice-1']))->assertSessionHasErrors('cloud');
    Http::assertSentCount(1);
});

it('collega OneDrive con la sola cartella dell\'app', function (): void {
    [$url, $query] = ($this->start)('microsoft');
    expect($url)->toStartWith('https://login.microsoftonline.com/common/')->and($query['scope'])->toBe('Files.ReadWrite.AppFolder offline_access');
    Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 'a', 'refresh_token' => 'r', 'expires_in' => 3600, 'scope' => 'https://graph.microsoft.com/Files.ReadWrite.AppFolder'])]);
    $this->get(CLOUD_PAGE.'/ritorno/microsoft?'.http_build_query(['state' => $query['state'], 'code' => 'c']))->assertSessionHasNoErrors();
    expect(($this->connection)()?->provider)->toBe('microsoft');
});

it('rifiuta un ritorno con state sbagliato, scaduto, di un altro servizio o di un\'altra associazione', function (string $case): void {
    [, $query] = ($this->start)('google');
    $state = $query['state'];
    $path = 'google';
    if ($case === 'state') {
        $state = 'altro';
    } elseif ($case === 'scaduto') {
        $this->travel(16)->minutes();
    } elseif ($case === 'servizio') {
        $path = 'microsoft';
    } else {
        $pending = session('cloud_copy_pending');
        $this->withSession(['cloud_copy_pending' => ['org' => $this->createOrg('Coro Beta')->id] + $pending]);
    }
    $this->get(CLOUD_PAGE.'/ritorno/'.$path.'?'.http_build_query(['state' => $state, 'code' => 'c']))->assertSessionHasErrors('cloud');
    Http::assertNothingSent();
    expect(($this->connection)())->toBeNull();
})->with(['state', 'scaduto', 'servizio', 'associazione']);

it('permesso negato, incompleto o servizio fermo: resta il collegamento di prima', function (array $query, array $answer, int $status): void {
    $this->orgContext()->run($this->org->id, fn () => (new CloudConnection(['provider' => 'google', 'state' => 'active', 'token' => ['refresh_token' => 'vecchio']]))->save());
    [, $sent] = ($this->start)('google');
    Http::fake(['*' => Http::response($answer, $status)]);
    $this->get(CLOUD_PAGE.'/ritorno/google?'.http_build_query(['state' => $sent['state']] + $query))->assertSessionHasErrors('cloud');
    expect(($this->token)())->toBe(['refresh_token' => 'vecchio']);
})->with([
    'negato' => [['error' => 'access_denied'], [], 200],
    'senza permesso sui file' => [['code' => 'c'], ['access_token' => 'a', 'refresh_token' => 'r', 'scope' => 'openid'], 200],
    'senza permesso che dura' => [['code' => 'c'], ['access_token' => 'a'], 200],
    'codice scaduto' => [['code' => 'c'], ['error' => 'invalid_grant'], 400],
    'servizio fermo' => [['code' => 'c'], [], 503],
]);

it('ricollegare riparte da un registro vuoto; scollegare toglie permesso e registro', function (): void {
    $old = $this->orgContext()->run($this->org->id, function (): string {
        $c = new CloudConnection(['provider' => 'google', 'state' => 'reconnect', 'token' => ['refresh_token' => 'vecchio']]);
        $c->save();
        (new CloudCopy(['connection_id' => $c->id, 'source' => 'prova', 'document_id' => 'a', 'sha256' => str_repeat('a', 64), 'copied_at' => now()]))->save();

        return $c->id;
    });
    [, $query] = ($this->start)('google');
    Http::fake(['*' => Http::response(['access_token' => 'a', 'refresh_token' => 'nuovo', 'expires_in' => 3600])]);
    $this->get(CLOUD_PAGE.'/ritorno/google?'.http_build_query(['state' => $query['state'], 'code' => 'c']))->assertSessionHasNoErrors();
    expect(($this->connection)())->id->not->toBe($old)->state->toBe('active')
        ->and($this->orgContext()->run($this->org->id, fn () => CloudCopy::query()->count()))->toBe(0);

    $this->delete(CLOUD_PAGE)->assertRedirect();
    expect(($this->connection)())->toBeNull()->and(($this->log)('cloud.disconnected'))->toHaveCount(1);
    Http::assertSentCount(1);
});

it('collegare e scollegare chiedono la password', function (): void {
    $this->withSession(['auth.password_confirmed_at' => 0]);
    $this->actingAs($this->anna)->post(CLOUD_PAGE.'/collega', ['provider' => 'google'] + $this->yes)->assertRedirect(route('password.confirm'));
    $this->actingAs($this->anna)->delete(CLOUD_PAGE)->assertRedirect(route('password.confirm'));
});

it('in Home avvisa quando la copia è ferma', function (string $state, ?string $text): void {
    $this->orgContext()->run($this->org->id, fn () => (new CloudConnection(['provider' => 'google', 'state' => $state]))->save());
    $operator = new Operator($this->anna->id, $this->org->id, $this->org->name, OrgRole::Owner);
    $items = $this->orgContext()->run($this->org->id, fn (): array => app(CloudCopyHome::class)->items($operator));
    expect(array_map(fn ($i): string => $i->title, $items))->toBe($text === null ? [] : [$text]);
})->with([['active', null], ['reconnect', 'Copia nel cloud ferma: ricollega l\'account'], ['full', 'Copia nel cloud ferma: spazio finito']]);
