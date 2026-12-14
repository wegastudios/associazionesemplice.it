<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\MailLog;
use App\Modules\Core\Contracts\OrgRole;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;

// Registro della posta in uscita: dati inventati.

beforeEach(function (): void {
    $this->org = $this->createOrg('Circolo Posta');
    $this->owner = $this->createUser('own@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
});

it('annota i messaggi dell\'associazione con l\'indirizzo in parte nascosto, senza il testo', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        Mail::raw('Testo riservato', static function (Message $m): void {
            $m->to('mario.rossi@example.com')->subject('La tua ricevuta');
        });
        expect(MailLog::recent())->toHaveCount(1)->and(MailLog::recent()[0])->toMatchArray(['to' => 'ma…@example.com', 'subject' => 'La tua ricevuta', 'ok' => true])
            ->and(json_encode(MailLog::recent(), JSON_THROW_ON_ERROR))->not->toContain('riservato')->not->toContain('mario.rossi');
    });

    $this->actingAs($this->owner)->get('/gestionale/posta-inviata')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Comunicazioni/PostaInviata')->has('rows', 1));
});
