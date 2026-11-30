<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Soci\Contracts\GroupPeople;
use App\Modules\Soci\Contracts\Members;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\PeopleError;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\Age;
use App\Modules\Soci\Rules\Phone;
use Illuminate\Support\Str;

/** Vedi GroupPeople. I dati cifrati si aprono solo per la persona trovata o per gli ospiti di chi prenota. */
final readonly class GroupPeopleService implements GroupPeople
{
    public function __construct(
        private Members $members,
        private PeopleService $people,
    ) {}

    public function otherMember(string $lastName, string $card, string $actorId, string $date): ?array
    {
        $card = trim($card);
        if ($card === '' || mb_strlen($card) > 40 || trim($lastName) === '') {
            return null;
        }
        $p = Person::query()->where('card_number', $card)->whereNull('deleted_at')->first();
        if ($p === null || $p->id === $actorId || self::surname($p->last_name) !== self::surname($lastName) || ! $p->type->isMember()
            || $p->getAttribute('no_booking_by_others') === true) {
            return null;
        }
        // La data di nascita è cifrata e arriva come data: senza data vale come maggiorenne (come nel plugin).
        if ($p->birth_date !== null && Age::isMinor($p->birth_date->format('Y-m-d'), $date)) {
            return null;
        }
        $email = is_string($p->email) ? trim($p->email) : '';
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false || ! $this->members->isActive($p->id, $date)) {
            return null;
        }

        return ['id' => $p->id, 'name' => $p->fullName(), 'email' => $email, 'card' => $card];
    }

    public function guestErrors(string $hostId, string $first, string $last, string $phone): array
    {
        if (trim($first) === '' || trim($last) === '') {
            return ['Per ogni ospite nuovo servono nome e cognome.'];
        }
        if (! Phone::isValid($phone)) {
            return ['Per gli ospiti il cellulare è obbligatorio: serve a riconoscerli, evitare doppioni e contattarli su WhatsApp.'];
        }
        $key = Phone::key($phone);
        $name = self::norm($first.' '.$last);
        foreach (Person::query()->where('host_person_id', $hostId)->where('type', MemberType::Guest->value)->whereNull('deleted_at')->get() as $g) {
            $gp = is_string($g->phone) ? Phone::key($g->phone) : '';
            if (($gp !== '' && $gp === $key) || self::norm($g->first_name.' '.$g->last_name) === $name) {
                return ['Hai già questo ospite tra i tuoi.'];
            }
        }

        return [];
    }

    public function createGuest(string $hostId, string $first, string $last, string $phone, ?string $email): string
    {
        $errors = $this->guestErrors($hostId, $first, $last, $phone);
        if ($errors !== []) {
            throw new PeopleError($errors);
        }

        return $this->people->create([
            'type' => MemberType::Guest->value, 'first_name' => trim($first), 'last_name' => trim($last), 'phone' => trim($phone),
            'email' => $email !== null && trim($email) !== '' ? trim($email) : null, 'host_person_id' => $hostId,
        ])->id;
    }

    public function bookableByOthers(string $personId): bool
    {
        return Person::query()->whereKey($personId)->value('no_booking_by_others') !== true;
    }

    public function setBookableByOthers(string $personId, bool $allowed): void
    {
        Person::query()->whereKey($personId)->update(['no_booking_by_others' => ! $allowed]);
    }

    public function cardOf(string $personId): ?string
    {
        $card = Person::query()->whereKey($personId)->value('card_number');

        return is_string($card) && $card !== '' ? $card : null;
    }

    /** @return list<array{id: string, name: string}> */
    public function guestsOf(string $hostId): array
    {
        return array_values(Person::query()->where('host_person_id', $hostId)->where('type', MemberType::Guest->value)->whereNull('deleted_at')
            ->orderBy('last_name')->orderBy('first_name')->get(['id', 'first_name', 'last_name'])
            ->map(static fn (Person $g): array => ['id' => $g->id, 'name' => $g->fullName()])->all());
    }

    /** Minuscole, senza accenti e senza spazi doppi: «D'Amico» = «d amico» no, «dàmico» = «damico» sì. */
    private static function norm(string $v): string
    {
        return (string) preg_replace('/\s+/', ' ', mb_strtolower(trim(Str::ascii($v))));
    }

    /** Il cognome per riconoscere un altro socio (dal plugin, Text::normalize): solo lettere e cifre, «D'Àmico» = «damico». */
    private static function surname(string $v): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower(Str::ascii($v)));
    }
}
