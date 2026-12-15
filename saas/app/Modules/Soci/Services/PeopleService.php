<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Core\Contracts\Iban;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Models\MemberLevel;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\Age;
use App\Modules\Soci\Rules\PersonRules;
use App\Modules\Soci\Rules\TaxCode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

/**
 * Schede dell'anagrafica (dal PeopleService del plugin). I dati sensibili si cifrano da soli (Person); qui si
 * controllano i dati, i collegamenti (ospitante, livello) e l'unicità di tessera e codice fiscale.
 */
final readonly class PeopleService
{
    /** Campi che l'operatore può scrivere. */
    private const FIELDS = [
        'type', 'is_entity', 'entity_same_section', 'first_name', 'last_name', 'email', 'phone', 'card_number', 'tax_code', 'birth_date', 'birth_place',
        'address', 'iban', 'notes', 'level_id', 'host_person_id', 'family_head_id', 'joined_on',
    ];

    public function __construct(private MemberLimit $limit) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $limitChecked  il limite del piano l'ha già controllato chi chiama (gli import, con MemberLimit::allowance)
     * @param  string|null  $importId  l'importazione che crea la scheda (people.import_id): da lì si risale al registro
     * @param  bool  $viaSite  ospite registrato dal sito (richiesta di posto di un non socio): non serve il socio ospitante
     */
    public function create(array $data, bool $limitChecked = false, ?string $importId = null, bool $viaSite = false): Person
    {
        $clean = $this->clean($data, null, $viaSite);
        // Oltre il limite del piano (e la tolleranza) non si aggiungono nuovi soci; chi c'è già resta com'è.
        $type = MemberType::tryFrom(is_string($clean['type'] ?? null) ? $clean['type'] : '');
        if (! $limitChecked && $type?->isMember() === true && ($blocked = $this->limit->blockMessage()) !== null) {
            throw new PeopleError([$blocked]);
        }
        $person = new Person($clean);
        if ($importId !== null) {
            $person->setAttribute('import_id', $importId);
        }
        if ($viaSite) {
            $person->setAttribute('via_site', true);
        }

        return $this->save($person);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $limitChecked  come in create()
     */
    public function update(string|Person $person, array $data, bool $limitChecked = false): Person
    {
        $person = $person instanceof Person ? $person : Person::query()->findOrFail($person);
        $clean = $this->clean($data, $person);
        // Passare da non socio a socio conta nel limite del piano come un nuovo socio: stesso blocco di create().
        $type = MemberType::tryFrom(is_string($clean['type'] ?? null) ? $clean['type'] : '');
        if (! $limitChecked && $type?->isMember() === true && ! $person->type->isMember() && ($blocked = $this->limit->blockMessage()) !== null) {
            throw new PeopleError([$blocked]);
        }
        $person->fill($clean);

        return $this->save($person);
    }

    /** Uscita dall'associazione: la scheda resta (storico e prima nota), con data e motivo. */
    public function leave(string $id, string $date, string $reason): Person
    {
        if (! Age::isValidDate($date)) {
            throw new PeopleError(['La data di uscita non è valida.']);
        }
        if ($date > now()->toDateString()) {
            throw new PeopleError(['L\'uscita non può essere nel futuro.']);
        }
        $person = Person::query()->findOrFail($id);
        $joined = $person->joined_on?->format('Y-m-d');
        if ($joined !== null && $date < $joined) {
            throw new PeopleError(['L\'uscita non può essere prima dell\'ingresso ('.$person->joined_on?->format('d/m/Y').').']);
        }
        $person->fill(['left_on' => $date, 'left_reason' => mb_substr(trim($reason), 0, 190)])->save();

        return $person;
    }

    /**
     * Il numero di tessera libero più basso (riempie anche i buchi), come il pulsante «primo numero libero» del plugin.
     * Si considerano solo i numeri interi; le tessere con lettere restano a mano.
     */
    public function firstFreeCard(): string
    {
        // Un'unica query: il numero 1 se è libero, altrimenti il primo numero che segue una serie occupata e non ha il successivo.
        $person = new Person;
        $row = $person->getConnection()->selectOne(
            "WITH used AS (SELECT DISTINCT card_number::bigint AS n FROM app.people WHERE deleted_at IS NULL AND card_number ~ '^[0-9]{1,15}$')
             SELECT CASE WHEN NOT EXISTS (SELECT 1 FROM used WHERE n = 1) THEN 1
                         ELSE (SELECT min(u.n) + 1 FROM used u WHERE u.n >= 1 AND NOT EXISTS (SELECT 1 FROM used v WHERE v.n = u.n + 1)) END AS free",
        );

        return (string) (is_object($row) && is_numeric($row->free ?? null) ? (int) $row->free : 1);
    }

    /**
     * Ricerca per l'elenco: nome e cognome (anche parziali), numero di tessera esatto, codice fiscale esatto, email.
     *
     * @return Builder<Person>
     */
    public function search(string $query): Builder
    {
        $q = trim($query);
        $builder = Person::query()->whereNull('anonymized_at');
        if ($q === '') {
            return $builder;
        }

        if (TaxCode::isValid($q)) {
            return $builder->whereEncrypted('tax_code', $q);
        }

        return $builder->where(static function (Builder $w) use ($q): void {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($q)).'%';
            $w->whereRaw("lower(first_name || ' ' || last_name) LIKE ?", [$like])
                ->orWhereRaw("lower(last_name || ' ' || first_name) LIKE ?", [$like])
                ->orWhere('card_number', $q)
                ->orWhere('email', $q);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(array $data, ?Person $current, bool $viaSite = false): array
    {
        $values = [];
        foreach (self::FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $value = $data[$field];
                $values[$field] = is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
            }
        }
        $values['type'] ??= $current?->type->value ?? MemberType::Ordinary->value;
        $isEntity = array_key_exists('is_entity', $values) ? filter_var($values['is_entity'], FILTER_VALIDATE_BOOLEAN) : ($current !== null && $current->is_entity);
        if ($isEntity) {
            // Un ente non ha nome né data di nascita: la denominazione sta nel cognome.
            $values['is_entity'] = true;
            $values['first_name'] = '';
            $values['birth_date'] = null;
            $values['birth_place'] = null;
        } else {
            $values['is_entity'] = false;
            $values['entity_same_section'] = null;
        }

        $hostType = null;
        if (is_string($values['host_person_id'] ?? null)) {
            $host = Str::isUuid($values['host_person_id']) ? Person::query()->find($values['host_person_id']) : null;
            $hostType = $host?->type;
            if ($host !== null && $current !== null && $host->id === $current->id) {
                $hostType = null;
            }
        }

        $check = $values + ($current === null ? [] : [
            'first_name' => $current->first_name,
            'last_name' => $current->last_name,
        ]);
        // Ospite registrato dal sito: resta valido senza socio ospitante anche quando la segreteria salva la scheda.
        $check['via_site'] = $viaSite || $current?->via_site === true;
        $errors = PersonRules::validate($check, $hostType);

        if (is_string($values['level_id'] ?? null)) {
            // Si assegnano solo livelli attivi; chi ha già un livello non più attivo lo conserva anche salvando la scheda.
            $level = Str::isUuid($values['level_id'])
                ? MemberLevel::query()->where(static fn (Builder $q) => $q->where('active', true)->orWhere('id', $current?->level_id))->find($values['level_id'])
                : null;
            if ($level === null) {
                $errors[] = 'Livello di socio non valido.';
            }
        }
        $isMember = MemberType::tryFrom(is_string($values['type']) ? $values['type'] : '')?->isMember() === true;
        if (! $isMember && array_key_exists('family_head_id', $values)) {
            $values['family_head_id'] = null; // ospiti e tutori non hanno nucleo familiare
        }
        if ($isMember && is_string($values['family_head_id'] ?? null)) {
            $errors = [...$errors, ...$this->familyErrors($values['family_head_id'], $current)];
        }
        if ($errors !== []) {
            throw new PeopleError($errors);
        }

        if (is_string($values['tax_code'] ?? null)) {
            $values['tax_code'] = TaxCode::normalize($values['tax_code']);
        }
        if (is_string($values['iban'] ?? null)) {
            $values['iban'] = Iban::normalize($values['iban']);
        }
        if (is_string($values['email'] ?? null)) {
            $values['email'] = Str::lower($values['email']);
        }
        if ($values['type'] !== MemberType::Guest->value) {
            $values['host_person_id'] = null;
        }

        return $values;
    }

    /**
     * Il capofamiglia scelto va bene? Come il plugin: è un socio, non è la persona stessa, non è a sua volta familiare di
     * qualcuno, e la persona non è già capofamiglia di altri.
     *
     * @return list<string>
     */
    private function familyErrors(string $headId, ?Person $current): array
    {
        $head = Str::isUuid($headId) ? Person::query()->find($headId) : null;
        if ($head === null || ! $head->type->isMember()) {
            return ['Il capofamiglia deve essere un socio.'];
        }
        if ($current !== null && $head->id === $current->id) {
            return ['Una persona non può essere capofamiglia di se stessa.'];
        }
        if ($head->family_head_id !== null) {
            return ['Il capofamiglia scelto è a sua volta familiare di qualcun altro: scegli il capofamiglia del nucleo.'];
        }
        if ($current !== null && Person::query()->where('family_head_id', $current->id)->exists()) {
            return ['Questo socio è già capofamiglia di altri soci: togli prima loro dal nucleo.'];
        }

        return [];
    }

    private function save(Person $person): Person
    {
        try {
            // In una transazione propria: un doppione annulla solo questo salvataggio, non il lavoro di chi chiama.
            $person->getConnection()->transaction(static fn (): bool => $person->save());
        } catch (UniqueConstraintViolationException $e) {
            $message = str_contains($e->getMessage(), 'tax_code')
                ? 'Esiste già una scheda con questo codice fiscale.'
                : (str_contains($e->getMessage(), 'card_number') ? 'Questo numero di tessera è già usato.' : 'Scheda già presente.');
            throw new PeopleError([$message]);
        }

        return $person;
    }
}
