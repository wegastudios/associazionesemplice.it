<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\ConsentSource;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\SiteGuests;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Rules\Age;
use App\Modules\Soci\Rules\Phone;
use App\Modules\Soci\Rules\PostalAddress;
use App\Modules\Soci\Rules\TaxCode;
use Illuminate\Support\Str;

/**
 * Vedi SiteGuests. L'ospite nasce come nel plugin (new_guest): tipo ospite, nessun socio ospitante, ingresso oggi; il registro
 * dice solo che è nato dal sito, senza dati personali.
 *
 * @phpstan-import-type SiteApplicant from SiteGuests
 */
final readonly class SiteGuestService implements SiteGuests
{
    public function __construct(private PeopleService $people, private ConsentService $consents, private AuditLog $audit) {}

    public function check(array $applicant): array
    {
        $text = static fn (string $key, int $max): string => is_scalar($applicant[$key] ?? null) ? mb_substr(trim((string) $applicant[$key]), 0, $max) : '';
        $today = now('Europe/Rome')->toDateString();
        $clean = [
            'first_name' => $text('first_name', 120),
            'last_name' => $text('last_name', 120),
            'email' => Str::lower($text('email', 190)),
            'phone' => $text('phone', 60),
            'tax_code' => TaxCode::normalize($text('tax_code', 32)),
            'birth_date' => Age::parse($text('birth_date', 20)) ?? '',
            // Facoltativi, con le lunghezze del plugin (ApplicationRules).
            'birth_place' => $text('birth_place', 120),
            'address' => $text('address', 190),
            'zip' => $text('zip', 12),
            'city' => $text('city', 100),
            'province' => mb_strtoupper($text('province', 5)),
        ];
        $errors = [];
        if ($clean['first_name'] === '' || $clean['last_name'] === '') {
            $errors[] = 'Nome e cognome sono obbligatori.';
        }
        if (filter_var($clean['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = 'Indica un indirizzo email valido.';
        }
        if (! Phone::isValid($clean['phone'])) {
            $errors[] = 'Indica un numero di cellulare valido.';
        }
        if (! TaxCode::isValid($clean['tax_code'])) {
            $errors[] = 'Il codice fiscale non è valido.';
        }
        if ($clean['birth_date'] === '' || $clean['birth_date'] > $today) {
            $errors[] = 'La data di nascita non è valida.';
        } elseif (Age::isMinor($clean['birth_date'], $today)) {
            $errors = ['Chi prenota deve essere maggiorenne: per un minorenne rivolgiti alla segreteria.'];
        }

        return ['errors' => $errors, 'applicant' => $clean];
    }

    public function checkCompanion(array $person): array
    {
        $text = static fn (string $key, int $max): string => is_scalar($person[$key] ?? null) ? mb_substr(trim((string) $person[$key]), 0, $max) : '';
        $today = now('Europe/Rome')->toDateString();
        $birth = Age::parse($text('birth_date', 20)) ?? '';
        $clean = [
            'first_name' => $text('first_name', 120),
            'last_name' => $text('last_name', 120),
            'email' => '',
            'phone' => '',
            'tax_code' => TaxCode::normalize($text('tax_code', 32)),
            'birth_date' => $birth,
        ];
        $born = $birth !== '' && $birth <= $today;

        return [
            'valid' => $clean['first_name'] !== '' && $clean['last_name'] !== '' && $born && TaxCode::isValid($clean['tax_code']),
            'minor' => $born && Age::isMinor($birth, $today),
            'applicant' => $clean,
        ];
    }

    public function byTaxCode(string $taxCode): ?array
    {
        $taxCode = TaxCode::normalize($taxCode);
        if (! TaxCode::isValid($taxCode)) {
            return null;
        }
        $p = Person::query()->whereEncrypted('tax_code', $taxCode)->whereNull('anonymized_at')->first();
        if ($p === null) {
            return null;
        }

        return [
            'id' => $p->id,
            'type' => $p->type->value,
            'first_name' => $p->first_name,
            'last_name' => $p->last_name,
            'birth_date' => $p->birth_date?->format('Y-m-d'),
            'email' => $p->email,
        ];
    }

    public function create(array $applicant, ?string $givenBy = null): string
    {
        $email = Str::lower(trim($applicant['email']));
        if ($email !== '' && Person::query()->where('email', $email)->exists()) {
            $email = ''; // già usata da un'altra persona: resta solo nella richiesta
        }
        $address = PostalAddress::line($applicant['address'] ?? '', $applicant['zip'] ?? '', $applicant['city'] ?? '', $applicant['province'] ?? '');
        $data = [
            'type' => MemberType::Guest->value,
            'first_name' => $applicant['first_name'],
            'last_name' => $applicant['last_name'],
            'email' => $email === '' ? null : $email,
            'phone' => $applicant['phone'],
            'tax_code' => $applicant['tax_code'],
            'birth_date' => $applicant['birth_date'],
            'birth_place' => $applicant['birth_place'] ?? null,
            'address' => $address === '' ? null : ['text' => $address],
            'joined_on' => now('Europe/Rome')->toDateString(),
        ];
        $person = Person::withoutAudit(fn (): Person => $this->people->create($data, viaSite: true));
        $this->audit->record('person.created', 'app.people', $person->id, ['type' => MemberType::Guest->value, 'via' => 'site']);
        // Chi ha scritto ha spuntato la presa visione per sé e per i minorenni di cui risponde (come il plugin, set_consent).
        if ($givenBy === null || Age::isMinor($applicant['birth_date'], now('Europe/Rome')->toDateString())) {
            $this->consents->set($person->id, ConsentChannel::Privacy, true, ConsentSource::Web, $givenBy);
        }

        return $person->id;
    }
}
