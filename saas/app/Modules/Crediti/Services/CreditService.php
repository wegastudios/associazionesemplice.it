<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Crediti\Contracts\CoinName;
use App\Modules\Crediti\Contracts\CreditError;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Crediti\Rules\CreditRules;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\Package;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Str;

/**
 * Vedi Credits (dal plugin, Credits). Il saldo è la somma dei movimenti; ogni scrittura prende, dentro la sua transazione, un
 * blocco della persona (pg_advisory_xact_lock): la spesa e la rettifica in meno rileggono il saldo sotto il blocco.
 *
 * La funzione si accende con l'interruttore della piattaforma (saas.credits.enabled, spento finché tutti i passi non sono
 * pronti) e con il pacchetto area soci; il piano definitivo lo decide il titolare.
 */
final readonly class CreditService implements Credits
{
    public const NAME_SINGULAR = 'crediti.coin_singular';

    public const NAME_PLURAL = 'crediti.coin_plural';

    public function __construct(
        private DatabaseManager $db,
        private OrgContext $context,
        private OrgSettings $settings,
        private Entitlements $entitlements,
        private AuditLog $audit,
        private Members $members,
    ) {}

    public function enabled(): bool
    {
        $org = $this->context->current();

        return config('saas.credits.enabled') === true && $org !== null && $this->entitlements->for($org->id)->has(Package::MemberArea);
    }

    public function coinName(): CoinName
    {
        $s = $this->settings->get(self::NAME_SINGULAR);
        $p = $this->settings->get(self::NAME_PLURAL);
        $s = is_string($s) ? $s : '';
        $p = is_string($p) ? $p : '';

        // Scritto uno solo dei due: vale per entrambi.
        return new CoinName($s !== '' ? $s : ($p !== '' ? $p : CoinName::SINGULAR), $p !== '' ? $p : ($s !== '' ? $s : CoinName::PLURAL));
    }

    public function balance(string $personId): int
    {
        $sum = $this->connection()->table('app.credit_entries')->where('person_id', $personId)->sum('delta');

        return is_numeric($sum) ? (int) $sum : 0;
    }

    public function spend(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string
    {
        $this->assertQuantity($credits);
        // Per spendere serve la tessera valida, ovunque (decisione dell'Audit del 30/11/2026).
        if (! $this->members->isActive($personId)) {
            throw new CreditError('La tua tessera non è valida: per spendere '.$this->coinName()->plural.' rinnova la quota associativa in segreteria o dalla tua area soci.');
        }

        return $this->write($personId, -$credits, 'spend', $label, $refType, $refId, null, true);
    }

    public function refund(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string
    {
        $this->assertQuantity($credits);

        return $this->write($personId, $credits, 'refund', $label, $refType, $refId, null, false);
    }

    public function buy(string $personId, int $credits, string $label, string $refType, ?string $refId = null): string
    {
        $this->assertQuantity($credits);

        return $this->write($personId, $credits, 'buy', $label, $refType, $refId, null, false);
    }

    /** Rettifica a mano: si aggiunge o si toglie una quantità con il motivo; il saldo non scende sotto zero. */
    public function adjust(string $personId, int $delta, string $note, ?string $userId): string
    {
        $note = trim($note);
        if ($delta === 0 || abs($delta) > self::MAX) {
            throw new CreditError('Indica la quantità da aggiungere o togliere.');
        }
        if ($note === '') {
            throw new CreditError('Scrivi il motivo della rettifica.');
        }

        return $this->write($personId, $delta, 'adjust', mb_substr($note, 0, 190), 'adjust', null, $userId, $delta < 0);
    }

    /** @return list<array{credits: int, price_cents: int}> */
    public function packs(): array
    {
        return array_values($this->connection()->table('app.credit_packs')->orderBy('credits')->get(['credits', 'price_cents'])
            ->map(static fn (object $r): array => ['credits' => self::int($r, 'credits'), 'price_cents' => self::int($r, 'price_cents')])->all());
    }

    /** Sostituisce il listino con quello scritto nel modulo («10 = 10,00», una riga per pacchetto). */
    public function savePacks(string $text): void
    {
        $packs = CreditRules::parsePacks($text);
        $org = $this->context->require()->id;
        $this->connection()->transaction(function () use ($packs, $org): void {
            $this->connection()->table('app.credit_packs')->delete();
            foreach ($packs as $p) {
                $this->connection()->table('app.credit_packs')->insert(['org_id' => $org, 'id' => Str::uuid7()->toString()] + $p);
            }
        });
        $this->audit->record('credits.packs', null, null, ['packs' => count($packs)]);
    }

    /** Salva il nome della moneta e restituisce l'avviso se somiglia a una valuta ('' se no). */
    public function saveName(string $singular, string $plural): string
    {
        $singular = CreditRules::cleanName($singular);
        $plural = CreditRules::cleanName($plural);
        $this->settings->set(self::NAME_SINGULAR, $singular);
        $this->settings->set(self::NAME_PLURAL, $plural);
        $this->audit->record('credits.name', null, null, []);
        $name = $this->coinName();

        return CreditRules::nameWarning($name->singular) !== '' ? CreditRules::nameWarning($name->singular) : CreditRules::nameWarning($name->plural);
    }

    /** Quanto è in circolazione: la somma di tutti i saldi. */
    public function outstanding(): int
    {
        $sum = $this->connection()->table('app.credit_entries')->sum('delta');

        return is_numeric($sum) ? (int) $sum : 0;
    }

    /**
     * Gli ultimi movimenti, con il nome del socio.
     *
     * @return list<array{date: string, person_id: string, name: string, kind: string, delta: int, label: string}>
     */
    public function movements(int $limit = 40): array
    {
        return array_values($this->connection()->table('app.credit_entries as e')->join('app.people as p', 'p.id', '=', 'e.person_id')
            ->orderByDesc('e.created_at')->orderByDesc('e.id')->limit($limit)
            ->get(['e.created_at', 'e.person_id', 'p.first_name', 'p.last_name', 'e.kind', 'e.delta', 'e.label'])
            ->map(static fn (object $r): array => [
                'date' => self::str($r, 'created_at'),
                'person_id' => self::str($r, 'person_id'),
                'name' => trim(self::str($r, 'last_name').' '.self::str($r, 'first_name')),
                'kind' => self::str($r, 'kind'),
                'delta' => self::int($r, 'delta'),
                'label' => self::str($r, 'label'),
            ])->all());
    }

    /** La moneta è solo dei soci: gli ospiti non hanno saldo. @throws CreditError */
    public function assertMember(string $personId): void
    {
        $type = $this->connection()->table('app.people')->where('id', $personId)->whereNull('deleted_at')->value('type');
        if (! is_string($type) || MemberType::tryFrom($type)?->isMember() !== true) {
            throw new CreditError($this->coinName()->plural.': solo per i soci.');
        }
    }

    private function write(string $personId, int $delta, string $kind, string $label, string $refType, ?string $refId, ?string $userId, bool $check): string
    {
        $this->assertMember($personId);
        $org = $this->context->require()->id;
        $id = Str::uuid7()->toString();
        $this->connection()->transaction(function () use ($org, $id, $personId, $delta, $kind, $label, $refType, $refId, $userId, $check): void {
            // Il blocco della persona: due scritture insieme si mettono in fila, il saldo letto qui è quello vero.
            $this->connection()->select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['credits:'.$org.':'.$personId]);
            if ($check) {
                $balance = $this->balance($personId);
                if ($balance + $delta < 0) {
                    $name = $this->coinName();
                    throw new CreditError($kind === 'adjust' ? 'Il saldo non può scendere sotto zero.' : 'Saldo insufficiente: '.$name->n($balance).', ne servono '.(-$delta).'.');
                }
            }
            $this->connection()->table('app.credit_entries')->insert([
                'org_id' => $org, 'id' => $id, 'person_id' => $personId, 'delta' => $delta, 'kind' => $kind,
                'label' => mb_substr($label, 0, 190), 'ref_type' => mb_substr($refType, 0, 16), 'ref_id' => $refId !== null && Str::isUuid($refId) ? $refId : null,
                'created_by' => $userId,
            ]);
        });
        $this->audit->record(match ($kind) {
            'buy' => 'credits.bought', 'spend' => 'credits.spent', 'refund' => 'credits.refunded', default => 'credits.adjusted',
        }, 'app.credit_entries', $id, ['delta' => $delta, 'ref' => $refType]);

        return $id;
    }

    private function assertQuantity(int $credits): void
    {
        if ($credits < 1 || $credits > self::MAX) {
            throw new CreditError('Quantità non valida.');
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }

    private static function str(object $row, string $key): string
    {
        $v = get_object_vars($row)[$key] ?? null;

        return is_string($v) ? $v : '';
    }

    private static function int(object $row, string $key): int
    {
        $v = get_object_vars($row)[$key] ?? null;

        return is_numeric($v) ? (int) $v : 0;
    }
}
