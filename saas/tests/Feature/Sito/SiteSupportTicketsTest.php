<?php

declare(strict_types=1);

use App\Modules\Sito\Consent\Responsibility;
use App\Modules\Sito\Mail\SiteModuleStaffNotice;
use App\Modules\Sito\Services\SiteModules;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

// Il ticket per lo staff: firmato come chiede il supporto; se non si apre, parte un'email e la richiesta resta in coda.
beforeEach(function (): void {
    Notification::fake();
    Http::preventStrayRequests();
    config(['app.url' => 'https://app.example.test', 'saas.staff_issuer.super_admins' => 'staff@example.com']);
    $this->org = $this->createOrg('Circolo Alfa');
    $this->site = (string) Str::uuid7();
    $this->send = fn (): string => app(SiteModules::class)->submit($this->org->id, $this->site, 'Chat', 'marketing', 'a()', [], [], Responsibility::VERSION, (string) Str::uuid7());
});

it('apre il ticket con la firma e lo chiude quando lo staff decide', function (): void {
    $secret = str_repeat('s', 40);
    config(['services.support_tickets.secret' => $secret, 'services.support_tickets.url' => 'https://supporto.example.test']);
    Http::fake(['supporto.example.test/*' => Http::response(['data' => ['status' => 'open']], 201)]);

    $id = ($this->send)();
    app(SiteModules::class)->approve($id, (string) Str::uuid7());

    $sent = Http::recorded()->map(fn (array $pair): Request => $pair[0])->all();
    expect($sent)->toHaveCount(2)
        ->and($sent[0]->method())->toBe('POST')
        ->and($sent[0]->url())->toBe('https://supporto.example.test/api/v1/saas/tickets')
        ->and($sent[0]->data()['module_id'])->toBe($id)
        ->and($sent[0]->data()['priority'])->toBe(3)
        ->and($sent[0]->data()['staff_url'])->toBe('https://app.example.test/saas/admin/moderazione-siti/script')
        ->and($sent[1]->method())->toBe('PATCH')
        ->and($sent[1]->url())->toBe('https://supporto.example.test/api/v1/saas/tickets/'.$sent[0]->data()['request_uuid'])
        ->and($sent[1]->data()['status'])->toBe('solved');
    foreach ($sent as $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $expected = hash_hmac('sha256', $request->header('X-Timestamp')[0]."\n".$request->method()."\n".$path."\n".hash('sha256', $request->body()), $secret);
        expect($request->header('X-Signature')[0])->toBe($expected);
    }
    Notification::assertSentOnDemandTimes(SiteModuleStaffNotice::class, 0);
});

it('senza segreto o con il supporto giù avvisa lo staff per email e la richiesta resta in coda', function (): void {
    ($this->send)();
    Notification::assertSentOnDemandTimes(SiteModuleStaffNotice::class, 1);

    config(['services.support_tickets.secret' => str_repeat('s', 40), 'services.support_tickets.url' => 'https://supporto.example.test']);
    Http::fake(['supporto.example.test/*' => Http::response([], 503)]);
    ($this->send)();

    Notification::assertSentOnDemandTimes(SiteModuleStaffNotice::class, 2);
    expect(app(SiteModules::class)->pending())->toHaveCount(2);
});
