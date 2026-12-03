<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Soci\Contracts\PersonDeleted;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

/**
 * Persona eliminata (dal plugin, MemberSession::forget_person e Privacy::scrub_copies): link e codici d'accesso, sessioni
 * e verifica in due passaggi dell'area soci si cancellano; nelle voci dei pagamenti online il suo nome diventa «Persona
 * anonimizzata» (importi, stati e ricevute restano).
 */
final readonly class ForgetDeletedMember
{
    public const ANONYMOUS = 'Persona anonimizzata';

    public function __construct(private DatabaseManager $db, private OrgContext $context) {}

    public function handle(PersonDeleted $event): void
    {
        $id = $event->personId;
        $this->connection()->table('app.member_login_tokens')->where('person_id', $id)->delete();
        $this->connection()->table('app.member_sessions')->where('person_id', $id)->delete();
        $this->connection()->table('app.member_two_factor')->where('person_id', $id)->delete();
        $this->connection()->table('app.push_subscriptions')->where('person_id', $id)->delete();
        $this->scrubPayments($id, trim($event->fullName));
    }

    /** Il nome nelle voci (e nell'eventuale errore) dei pagamenti online che la riguardano, come pagante o come persona di una voce. */
    private function scrubPayments(string $personId, string $name): void
    {
        if ($name === '') {
            return;
        }
        $rows = $this->connection()->table('app.online_payments')
            ->where(static function (Builder $q) use ($personId): void {
                $q->where('person_id', $personId)->orWhereRaw('items @> CAST(? AS jsonb)', [json_encode([['person_id' => $personId]], JSON_THROW_ON_ERROR)]);
            })
            ->get(['id', 'items', 'error']);
        foreach ($rows as $r) {
            $v = get_object_vars($r);
            $items = json_decode(is_string($v['items'] ?? null) ? $v['items'] : '[]', true);
            $changed = false;
            $clean = [];
            foreach (is_array($items) ? $items : [] as $item) {
                if (is_array($item) && is_string($item['label'] ?? null) && str_contains($item['label'], $name)) {
                    $item['label'] = str_replace($name, self::ANONYMOUS, $item['label']);
                    $changed = true;
                }
                $clean[] = $item;
            }
            $error = is_string($v['error'] ?? null) ? $v['error'] : null;
            if ($error !== null && str_contains($error, $name)) {
                $error = str_replace($name, self::ANONYMOUS, $error);
                $changed = true;
            }
            if ($changed && is_string($v['id'] ?? null)) {
                $json = json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $this->connection()->update('UPDATE app.online_payments SET items = CAST(? AS jsonb), error = ?, updated_at = now() WHERE id = ?', [$json, $error, $v['id']]);
            }
        }
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
