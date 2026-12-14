<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\Age;

/**
 * Soci con la scheda incompleta (dall'IncompleteCards del plugin): alla segreteria ricordano cosa manca. Codice fiscale,
 * data e luogo di nascita, residenza, recapiti; per i minori il genitore o tutore, la sua email e i codici fiscali dei
 * tutori. Solo i soci in carica (non ospiti né tutori, non usciti né anonimizzati). Gli enti non hanno nascita.
 */
final readonly class IncompleteCards
{
    /** Soci letti per volta: la memoria non cresce con l'anagrafica. */
    private const CHUNK = 500;

    /**
     * Cosa manca nella scheda; vuoto = completa.
     *
     * @param  list<Person>  $guardians  i genitori o tutori, l'operativo per primo
     * @return list<string>
     */
    public static function missing(Person $p, array $guardians, string $today): array
    {
        $has = static fn (?string $v): bool => $v !== null && trim($v) !== '';
        $out = [];
        if (! $has($p->tax_code)) {
            $out[] = 'codice fiscale';
        }
        if (! $p->is_entity) {
            if ($p->birth_date === null) {
                $out[] = 'data di nascita';
            }
            if (! $has($p->birth_place)) {
                $out[] = 'luogo di nascita';
            }
        }
        $address = is_string($p->address['text'] ?? null) ? $p->address['text'] : null;
        if (! $has($address)) {
            $out[] = $p->is_entity ? 'sede' : 'residenza';
        }
        $minor = ! $p->is_entity && $p->birth_date !== null && Age::isMinor($p->birth_date->format('Y-m-d'), $today);
        if ($minor) {
            if ($guardians === []) {
                $out[] = 'genitore o tutore';
            } else {
                if (! $has($guardians[0]->email)) {
                    $out[] = 'email del genitore o tutore che opera';
                }
                foreach ($guardians as $g) {
                    if (! $has($g->tax_code)) {
                        $out[] = 'codice fiscale di '.$g->fullName();
                    }
                }
            }
        } elseif (! $has($p->email) && ! $has($p->phone)) {
            $out[] = 'email o telefono';
        }

        return $out;
    }

    /**
     * Il conto delle schede incomplete e le prime $keep (tutte con -1), in ordine di cognome.
     *
     * @return array{count: int, items: list<array{id: string, name: string, missing: list<string>}>}
     */
    public function scan(int $keep = -1): array
    {
        $today = now('Europe/Rome')->toDateString();
        $count = 0;
        $items = [];
        for ($offset = 0; ; $offset += self::CHUNK) {
            $rows = Person::query()->whereNull('left_on')->whereNull('anonymized_at')->whereNotIn('type', ['guest', 'guardian'])
                
                ->orderBy('last_name')->orderBy('first_name')->orderBy('id')->offset($offset)->limit(self::CHUNK)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $guardians = $this->guardiansOf(array_values($rows->pluck('id')->filter(static fn (mixed $v): bool => is_string($v))->all()));
            foreach ($rows as $p) {
                $m = self::missing($p, $guardians[$p->id] ?? [], $today);
                if ($m !== []) {
                    $count++;
                    if ($keep < 0 || count($items) < $keep) {
                        $items[] = ['id' => $p->id, 'name' => $p->last_name.' '.$p->first_name, 'missing' => $m];
                    }
                }
            }
            if ($rows->count() < self::CHUNK) {
                break;
            }
        }

        return ['count' => $count, 'items' => $items];
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, list<Person>> per minore, i tutori con l'operativo per primo
     */
    private function guardiansOf(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $links = (new Person)->getConnection()->table('app.guardians')->whereIn('person_id', $ids)
            ->orderByDesc('is_operative')->get(['person_id', 'guardian_person_id']);
        $people = Person::query()->whereIn('id', $links->pluck('guardian_person_id')->all())->get()->keyBy('id');
        $out = [];
        foreach ($links as $l) {
            $g = is_string($l->guardian_person_id ?? null) ? $people->get($l->guardian_person_id) : null;
            if ($g instanceof Person && is_string($l->person_id ?? null)) {
                $out[$l->person_id][] = $g;
            }
        }

        return $out;
    }
}
