<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Models;

use App\Modules\Core\Contracts\OrgModel;
use Carbon\CarbonImmutable;

/**
 * Prenotazione di una persona a una data. Il dovuto si fissa alla prenotazione: contributo (soci o ospiti) o listino;
 * un listino a pacchetto copre più ingressi, che si usano con le prenotazioni successive ($package_of).
 *
 * Prenotata da un socio per un'altra persona (dal plugin): $booked_by è chi ha prenotato e ne paga il contributo; un altro
 * socio adulto può togliersi ($declined_at) o confermarla ($confirmed_at: diventa sua, il contributo resta a chi l'ha fatta).
 *
 * @property string $id
 * @property string $session_id
 * @property string $person_id
 * @property string $status booked|cancelled
 * @property int $fee_due_cents
 * @property string|null $price_list
 * @property int $package_entries
 * @property string|null $package_of
 * @property string|null $created_by
 * @property string|null $booked_by
 * @property CarbonImmutable|null $declined_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $transferred_to con «annullata»: la persona a cui è stato ceduto il posto
 */
final class SessionBooking extends OrgModel
{
    protected $table = 'app.session_bookings';

    /** @var list<string> */
    protected $fillable = ['session_id', 'person_id', 'status', 'fee_due_cents', 'price_list', 'package_entries', 'package_of', 'created_by', 'booked_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['fee_due_cents' => 'integer', 'package_entries' => 'integer', 'cancelled_at' => 'immutable_datetime',
            'declined_at' => 'immutable_datetime', 'confirmed_at' => 'immutable_datetime'];
    }

    /** Chi paga il contributo: chi ha prenotato per la persona, altrimenti la persona stessa. */
    public function debtor(): string
    {
        return $this->booked_by ?? $this->person_id;
    }
}
