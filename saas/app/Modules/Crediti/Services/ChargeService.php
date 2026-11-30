<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use App\Modules\Attivita\Contracts\Activities;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Crediti\Contracts\LiveCharges;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Addebito dal vivo nella moneta interna con un QR (dal plugin, Credits::create_charge / pay_charge, CreditRules::charge_state).
 * Lo staff crea l'addebito (5 minuti), il socio lo apre dal QR e conferma: si incassa una sola volta, sotto il blocco del
 * socio e nella stessa transazione del movimento. Non chiude le mensilità dei corsi.
 *
 * @phpstan-type Charge array{id: string, code: string, credits: int, label: string, status: string, expires_at: string, payer_person_id: string|null, staff_user_id: string}
 */
final readonly class ChargeService implements LiveCharges
{
    public const MINUTES = 5;

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private CreditService $credits,
        private Activities $activities,
        private AuditLog $audit,
        private Entitlements $entitlements,
    ) {}

    /** @return Charge */
    public function create(int $credits, string $label, ?string $activityId, string $staffUserId): array
    {
        $label = trim($label);
        if ($activityId !== null && $activityId !== '') {
            $found = null;
            foreach ($this->activities->creditPrices() as $a) {
                if ($a['id'] === $activityId) {
                    $found = $a;
                }
            }
            if ($found === null) {
                throw new CreditError('Questa attività non prevede il pagamento in '.$this->credits->coinName()->plural.'.');
            }
            $credits = $found['credits'];
            $label = $label !== '' ? $label : $found['name'];
        } else {
            $activityId = null;
        }
        if ($credits < 1 || $credits > Credits::MAX) {
            throw new CreditError('Indica la quantità da addebitare.');
        }
        if ($label === '') {
            throw new CreditError('Scrivi per cosa è l\'addebito.');
        }
        $id = Str::uuid7()->toString();
        $code = bin2hex(random_bytes(12));
        $this->connection()->table('app.credit_charges')->insert([
            'org_id' => $this->context->require()->id, 'id' => $id, 'code' => $code, 'credits' => $credits, 'label' => mb_substr($label, 0, 190),
            'activity_id' => $activityId, 'staff_user_id' => $staffUserId, 'expires_at' => now()->addMinutes(self::MINUTES),
        ]);
        $this->audit->record('credits.charge_created', 'app.credit_charges', $id, ['credits' => $credits]);

        return $this->byId($id) ?? throw new CreditError('Addebito non riuscito: riprova.');
    }

    /** @return Charge|null */
    public function byId(string $id): ?array
    {
        return Str::isUuid($id) ? self::row($this->connection()->table('app.credit_charges')->where('id', $id)->first()) : null;
    }

    /** @return Charge|null */
    public function byCode(string $code): ?array
    {
        return preg_match('/^[a-f0-9]{24}$/', $code) === 1 ? self::row($this->connection()->table('app.credit_charges')->where('code', $code)->first()) : null;
    }

    /**
     * Lo stato per chi paga: ok, paid, cancelled, expired.
     *
     * @param  Charge  $c
     */
    public static function state(array $c): string
    {
        return match ($c['status']) {
            'paid' => 'paid',
            'cancelled' => 'cancelled',
            default => strtotime($c['expires_at']) >= now()->getTimestamp() ? 'ok' : 'expired',
        };
    }

    /** Il messaggio per chi prova a pagare un addebito che non si può più pagare. */
    public static function message(string $state): string
    {
        return match ($state) {
            'paid' => 'Questo addebito è già stato pagato.',
            'cancelled' => 'Questo addebito è stato annullato.',
            'expired' => 'Questo QR è scaduto: chiedi allo staff di mostrarne uno nuovo.',
            default => '',
        };
    }

    public function cancel(string $id): void
    {
        $c = $this->byId($id) ?? throw new CreditError('Addebito non trovato.');
        if ($this->connection()->table('app.credit_charges')->where('id', $c['id'])->where('status', 'pending')->update(['status' => 'cancelled']) !== 1) {
            throw new CreditError('L\'addebito è già stato pagato o annullato.');
        }
        $this->audit->record('credits.charge_cancelled', 'app.credit_charges', $c['id'], []);
    }

    /** Il socio conferma: una sola volta, entro la scadenza, con la tessera valida e il saldo sufficiente. Restituisce il saldo dopo. */
    public function pay(string $code, string $personId): int
    {
        $c = $this->byCode($code) ?? throw new CreditError('Questo QR non corrisponde a nessun pagamento in '.$this->credits->coinName()->plural.'.');
        $this->connection()->transaction(function () use ($c, $personId): void {
            $now = $this->connection()->table('app.credit_charges')->where('id', $c['id'])->lockForUpdate()->first();
            $fresh = self::row($now) ?? throw new CreditError('Questo addebito non è più disponibile.');
            $state = self::state($fresh);
            if ($state !== 'ok') {
                throw new CreditError(self::message($state));
            }
            $entry = $this->credits->spend($personId, $fresh['credits'], $fresh['label'], 'charge', $fresh['id']);
            if ($this->connection()->table('app.credit_charges')->where('id', $fresh['id'])->where('status', 'pending')->where('expires_at', '>=', now())
                ->update(['status' => 'paid', 'payer_person_id' => $personId, 'entry_id' => $entry, 'paid_at' => now()]) !== 1) {
                throw new CreditError('Questo addebito non è più disponibile.');
            }
        });
        $this->audit->record('credits.charge_paid', 'app.credit_charges', $c['id'], ['credits' => $c['credits']]);

        return $this->credits->balance($personId);
    }

    /**
     * L'indirizzo del QR: la pagina di conferma nell'area soci dell'associazione (sul suo dominio, come gli altri link
     * dell'area soci; decisione D11 dell'Audit). Null se l'associazione non ha l'area soci.
     */
    public function qrUrl(string $code): ?string
    {
        $orgId = $this->context->require()->id;
        $slug = $this->db->connection('pgsql')->table('core.orgs')->where('id', $orgId)->value('slug');
        if (! is_string($slug) || $slug === '' || ! $this->entitlements->for($orgId)->has(Package::MemberArea)) {
            return null;
        }
        $custom = $this->db->connection('pgsql')->table('core.org_domains')->where('org_id', $orgId)->where('state', 'active')->value('domain');
        $app = config('app.url');
        $scheme = is_string($app) ? parse_url($app, PHP_URL_SCHEME) : null;
        $members = config('saas.members_domain');
        $host = is_string($custom) && $custom !== '' ? $custom : $slug.'.'.(is_string($members) ? $members : 'associazionesemplice.it');

        return (is_string($scheme) ? $scheme : 'https').'://'.$host.'/area/crediti/qr/'.$code;
    }

    public function forMember(string $code, string $personId): ?array
    {
        $c = $this->byCode($code);
        if ($c === null || ! $this->credits->enabled()) {
            return null;
        }
        $name = $this->credits->coinName();
        $state = self::state($c);

        return ['state' => $state, 'message' => self::message($state), 'amount' => $name->n($c['credits']), 'label' => $c['label'],
            'balance' => $name->n($this->credits->balance($personId)), 'plural' => $name->plural, 'paid_by_me' => $state === 'paid' && $c['payer_person_id'] === $personId];
    }

    public function payAsMember(string $code, string $personId): string
    {
        if (! $this->credits->enabled()) {
            throw new CreditError('Questo QR non corrisponde a nessun pagamento in '.$this->credits->coinName()->plural.'.');
        }
        $c = $this->byCode($code);
        $this->pay($code, $personId);

        return 'Pagamento di '.$this->credits->coinName()->n($c['credits'] ?? 0).' riuscito.';
    }

    /** Il nome di chi ha pagato (per lo schermo dello staff), o ''. */
    public function payerName(?string $personId): string
    {
        if ($personId === null) {
            return '';
        }
        $p = $this->connection()->table('app.people')->where('id', $personId)->first(['first_name', 'last_name']);
        $v = $p === null ? [] : get_object_vars($p);

        return trim((is_string($v['first_name'] ?? null) ? $v['first_name'] : '').' '.(is_string($v['last_name'] ?? null) ? $v['last_name'] : ''));
    }

    /** @return Charge|null */
    private static function row(?object $r): ?array
    {
        if ($r === null) {
            return null;
        }
        $v = get_object_vars($r);
        $s = static fn (string $k): string => is_string($v[$k] ?? null) ? $v[$k] : '';

        return ['id' => $s('id'), 'code' => $s('code'), 'credits' => is_numeric($v['credits'] ?? null) ? (int) $v['credits'] : 0, 'label' => $s('label'),
            'status' => $s('status'), 'expires_at' => $s('expires_at'), 'payer_person_id' => is_string($v['payer_person_id'] ?? null) ? $v['payer_person_id'] : null,
            'staff_user_id' => $s('staff_user_id')];
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
