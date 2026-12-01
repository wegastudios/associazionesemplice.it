<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\Contabilita\Contracts\VolunteerRefunds;
use App\Modules\Core\Contracts\DonationInvites;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Risorse\Contracts\MemberResources;

/** I dati comuni a tutte le pagine del socio: associazione, schede, sezioni attive. */
final readonly class MemberPage
{
    public function __construct(
        private CurrentMember $current,
        private MemberResources $resources,
        private OrgContacts $contacts,
        private DonationInvites $invites,
        private VolunteerRefunds $refunds,
    ) {}

    /** @return array{org: string, active: string, profiles: list<array{id: string, name: string, own: bool}>, resources: bool, refunds: bool, contacts: array{email: string, phone: string}|null, invite: array{event: bool, area: bool}} */
    public function props(): array
    {
        $m = $this->current->require();

        return ['org' => $m['org_name'], 'active' => $m['active'], 'profiles' => $m['profiles'], 'resources' => $this->resources->available() !== [],
            // Rimborsi spese (E8b): solo per la scheda di un volontario e con l'interruttore acceso.
            'refunds' => $this->refunds->availableTo($m['active']),
            'contacts' => $this->contacts->all(),
            'invite' => ['event' => $this->invites->enabled(DonationInvites::EVENT), 'area' => $this->invites->enabled(DonationInvites::AREA)]];
    }
}
