<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\AreaSoci\Payments\OnlinePayments;
use App\Modules\Core\Contracts\DonationInvites;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgDonations;
use Illuminate\Database\DatabaseManager;

/** L'invito a donare si mostra solo se il posto è acceso e i soci hanno un modo per donare (la spunta al pagamento online). */
final readonly class MemberDonationInvites implements DonationInvites
{
    public function __construct(private OrgDonations $donations, private OnlinePayments $payments, private OrgContext $context, private DatabaseManager $db) {}

    public function enabled(string $spot): bool
    {
        return in_array($spot, self::SPOTS, true) && $this->donations->invite($spot) && $this->donations->checkout() && $this->payments->providers() !== [];
    }

    public function forPublic(string $spot): ?array
    {
        if (! $this->enabled($spot)) {
            return null;
        }
        $org = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->first(['name', 'slug']);
        if ($org === null || ! is_string($org->slug ?? null) || $org->slug === '') {
            return null;
        }
        $name = is_string($org->name ?? null) ? trim($org->name) : '';

        return [
            'before' => 'Vuoi sostenere '.($name !== '' ? $name : 'la nostra associazione').'?',
            'link' => 'Fai una donazione',
            'url' => url('/dona/'.$org->slug),
            'after' => $this->donations->deductible() ? 'È anche detraibile.' : '',
        ];
    }
}
