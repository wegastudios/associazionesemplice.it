<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\AreaSoci\Push\MemberPush;
use App\Modules\AreaSoci\Pwa\AreaApp;
use App\Modules\Attivita\Contracts\EventStaffDesk;
use App\Modules\Contabilita\Contracts\VolunteerRefunds;
use App\Modules\Core\Contracts\DonationInvites;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Risorse\Contracts\MemberResources;
use App\Modules\VitaAssociativa\Contracts\MemberLife;

/** I dati comuni a tutte le pagine del socio: associazione, schede, sezioni attive. */
final readonly class MemberPage
{
    public function __construct(
        private CurrentMember $current,
        private MemberResources $resources,
        private OrgContacts $contacts,
        private DonationInvites $invites,
        private VolunteerRefunds $refunds,
        private AreaApp $app,
        private MemberPush $push,
        private MemberLife $life,
        private EventStaffDesk $eventStaff,
    ) {}

    /** @return array{org: string, active: string, profiles: list<array{id: string, name: string, own: bool}>, resources: bool, refunds: bool, life: bool, eventStaff: bool, contacts: array{email: string, phone: string}|null, invite: array{event: bool, area: bool}, pwa: array{short: string}|null, push: array{key: string, devices: int}|null} */
    public function props(): array
    {
        $m = $this->current->require();

        return ['org' => $m['org_name'], 'active' => $m['active'], 'profiles' => $m['profiles'], 'resources' => $this->resources->available() !== [] || $this->resources->seasonal($m['active']) !== [],
            // Rimborsi spese (E8b): solo per la scheda di un volontario e con l'interruttore acceso.
            'refunds' => $this->refunds->availableTo($m['active']),
            // Vita associativa: assemblee, votazioni, convenzioni e documenti, solo con l'add-on acceso.
            'life' => $this->life->enabled(),
            // Eventi che gestisci (staff dell'evento): solo per chi è referente o staff di un evento con le date, con l'interruttore acceso.
            'eventStaff' => $this->eventStaff->manages($m['person']),
            'contacts' => $this->contacts->all(),
            'invite' => ['event' => $this->invites->enabled(DonationInvites::EVENT), 'area' => $this->invites->enabled(DonationInvites::AREA)],
            // App installabile: solo se l'associazione l'ha accesa (nome corto per l'icona sulla schermata Home).
            'pwa' => $this->app->enabled() ? ['short' => $this->app->shortName($m['org_name'])] : null,
            // Notifiche push: solo con l'app e le notifiche accese dall'associazione (chiave pubblica per il browser, dispositivi di chi è entrato).
            'push' => $this->push->enabled() ? ['key' => $this->push->publicKey(), 'devices' => $this->push->devices($m['person'])] : null];
    }
}
