<?php

declare(strict_types=1);

use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\GuestInvites;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Models\Person;

// Ospiti da invitare ad associarsi (come GuestInvite e GuestInviteRules del plugin). Dati inventati.
it('le regole: soglia, invito e evento; chi lo ospita da solo non basta', function (): void {
    expect(GuestInvites::reasons(false, 9, 3, 'Anna', 'Festa'))->toBe([])
        ->and(GuestInvites::reasons(true, 1, 3, 'Anna Rossi', ''))->toBe([])
        ->and(array_column(GuestInvites::reasons(true, 3, 3, 'Anna Rossi', ''), 'code'))->toBe(['threshold', 'host'])
        ->and(array_column(GuestInvites::reasons(true, 1, 0, '', 'Festa'), 'code'))->toBe(['event'])
        ->and(GuestInvites::text('Ugo Neri', GuestInvites::reasons(true, 2, 2, '', '')))->toBe('Ugo Neri è da invitare ad associarsi: ha già 2 ingressi.');
});

it('all\'ingresso di un ospite a un evento nasce l\'avviso, uno per persona, finché non è fatto', function (): void {
    $org = $this->createOrg('Circolo Omicron');
    $this->orgContext()->run($org->id, function (): void {
        app(OrgSettings::class)->set(GuestInvites::LIMIT, 5);
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Rossi']);
        $ugo = Person::create(['type' => 'guest', 'first_name' => 'Ugo', 'last_name' => 'Neri', 'phone' => '333 1234567', 'host_person_id' => $anna->id]);
        $festa = app(ActivityService::class)->save(null, ['name' => 'Festa d\'estate', 'kind' => 'event', 'social_year' => '2026', 'fee_cents' => 0, 'starts_on' => now()->toDateString()]);
        $inv = app(GuestInvites::class);

        expect($inv->onEntry($festa->id, $anna->id))->toBeNull(); // socia: nessun avviso
        app(AttendanceService::class)->markOne($festa->id, now()->toDateString(), $ugo->id, true, null);
        expect($inv->onEntry($festa->id, $ugo->id))->toBe('Ugo Neri è qui su invito di Anna Rossi: puoi proporre l\'adesione. Ugo Neri è qui per «Festa d\'estate»: puoi proporre l\'adesione.')
            ->and($inv->onEntry($festa->id, $ugo->id))->not->toBeNull()
            ->and($inv->count())->toBe(1)
            ->and($inv->pending()[0]['reasons'])->toBe('su invito di Anna Rossi; evento «Festa d\'estate»');

        $inv->done($ugo->id);
        expect($inv->count())->toBe(0);
    });
});
