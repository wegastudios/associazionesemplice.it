<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Services;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\Members;
use App\Modules\VitaAssociativa\Models\Convention;
use App\Modules\VitaAssociativa\Rules\ConventionRules;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * Convenzioni per i soci (dal plugin, Conventions): sconti e vantaggi di esercenti ed enti partner. La segreteria le
 * gestisce; i soci in regola vedranno quelle valide oggi nell'area soci. Le regole pure stanno in Rules\ConventionRules.
 *
 * @phpstan-type ConventionRow array{id: string, name: string, category: string, benefit: string, terms: string, valid_from: string, valid_to: string, address: string, phone: string, email: string, website: string, audience: string, types: list<string>, is_public: bool, code: string, announced: bool, has_image: bool, status: string, status_label: string, expiring: bool}
 */
final readonly class ConventionService
{
    public const SETTING_CATEGORIES = 'vita.convention_categories';

    public function __construct(private OrgContext $context, private DatabaseManager $db, private AuditLog $audit, private OrgSettings $settings, private Members $members, private ImageStore $images) {}

    // ---------- Registro ----------

    /**
     * @param  array<string, mixed>  $in
     *
     * @throws InvalidArgumentException
     */
    public function save(?string $id, array $in): Convention
    {
        $name = mb_substr(self::text($in, 'name'), 0, 190);
        if ($name === '') {
            throw new InvalidArgumentException('Scrivi il nome dell\'esercente o dell\'ente.');
        }
        $benefit = mb_substr(self::text($in, 'benefit'), 0, 500);
        if ($benefit === '') {
            throw new InvalidArgumentException('Descrivi il vantaggio (per esempio «sconto del 10%»).');
        }
        $from = self::text($in, 'valid_from');
        $to = self::text($in, 'valid_to');
        $err = ConventionRules::checkPeriod($from, $to);
        if ($err !== null) {
            throw new InvalidArgumentException($err);
        }
        $audience = self::text($in, 'audience');
        $audience = $audience === '' ? ConventionRules::AUDIENCE_ALL : $audience;
        if (! ConventionRules::isAudience($audience)) {
            throw new InvalidArgumentException('Scegli a chi spetta la convenzione.');
        }
        $rawTypes = $in['types'] ?? [];
        $types = ConventionRules::cleanTypes(is_array($rawTypes) ? $rawTypes : []);
        if ($audience === ConventionRules::AUDIENCE_TYPES && $types === []) {
            throw new InvalidArgumentException('Scegli almeno un tipo di socio, oppure «Tutti i soci in regola».');
        }
        $email = self::text($in, 'email');
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('L\'indirizzo email non è valido.');
        }
        $site = self::text($in, 'website');
        $url = ConventionRules::normalizeWebsite($site);
        if ($site !== '' && $url === '') {
            throw new InvalidArgumentException('L\'indirizzo del sito non è valido: deve iniziare con https:// o http://.');
        }
        $d = [
            'name' => $name, 'category' => mb_substr(self::text($in, 'category'), 0, 80), 'benefit' => $benefit, 'terms' => mb_substr(self::text($in, 'terms'), 0, 3000),
            'valid_from' => $from === '' ? null : $from, 'valid_to' => $to === '' ? null : $to, 'address' => mb_substr(self::text($in, 'address'), 0, 190),
            'phone' => mb_substr(self::text($in, 'phone'), 0, 40), 'email' => mb_substr($email, 0, 190), 'website' => $url, 'audience' => $audience,
            'types' => $audience === ConventionRules::AUDIENCE_TYPES ? ConventionRules::typesToString($types) : '', 'is_public' => ($in['is_public'] ?? false) === true,
            'code' => mb_substr(self::text($in, 'code'), 0, 60),
        ];
        if ($id !== null) {
            $c = $this->need($id);
            $c->update($d);
            $this->audit->record('convention.updated', 'app.conventions', $c->id);

            return $c;
        }
        $c = Convention::query()->create($d);
        $this->audit->record('convention.created', 'app.conventions', $c->id);

        return $c;
    }

    /** Archivia (esce dall'area soci, resta in amministrazione) o riporta in elenco. @throws InvalidArgumentException */
    public function setArchived(string $id, bool $archived): void
    {
        $c = $this->need($id);
        $c->update(['archived_at' => $archived ? now() : null]);
        $this->audit->record($archived ? 'convention.archived' : 'convention.restored', 'app.conventions', $c->id);
    }

    /** @throws InvalidArgumentException */
    public function delete(string $id): void
    {
        $c = $this->need($id);
        $c->update(['deleted_at' => now()]);
        $this->audit->record('convention.deleted', 'app.conventions', $c->id);
        $this->images->remove($c); // il logo non resta sul disco
    }

    public function find(string $id): ?Convention
    {
        return Convention::query()->whereNull('deleted_at')->find($id);
    }

    /**
     * Tutte le convenzioni (anche scadute e archiviate), per categoria e nome.
     *
     * @return list<ConventionRow>
     */
    public function all(string $category = ''): array
    {
        $q = Convention::query()->whereNull('deleted_at');
        if ($category !== '') {
            $q->where('category', $category);
        }

        return array_values($q->orderBy('category')->orderBy('name')->orderBy('id')->get()->map(fn (Convention $c): array => $this->row($c))->all());
    }

    /**
     * Quelle valide oggi (non scadute, non archiviate), eventualmente di una categoria.
     *
     * @return list<ConventionRow>
     */
    public function valid(string $category = ''): array
    {
        return array_values(array_filter($this->all($category), static fn (array $c): bool => $c['status'] === ConventionRules::STATUS_ACTIVE));
    }

    /**
     * Convenzioni che scadono entro 30 giorni, la più vicina per prima.
     *
     * @return list<ConventionRow>
     */
    public function expiring(int $days = ConventionRules::EXPIRING_DAYS): array
    {
        $today = $this->today();
        $out = array_values(array_filter($this->all(), static fn (array $c): bool => ConventionRules::isExpiring($c['valid_from'], $c['valid_to'], $c['status'] === ConventionRules::STATUS_ARCHIVED, $today, $days)));
        usort($out, static fn (array $a, array $b): int => strcmp($a['valid_to'], $b['valid_to']));

        return $out;
    }

    /** @return ConventionRow */
    public function row(Convention $c): array
    {
        $from = $c->valid_from?->format('Y-m-d') ?? '';
        $to = $c->valid_to?->format('Y-m-d') ?? '';
        $archived = $c->archived_at !== null;
        $status = ConventionRules::status($from, $to, $archived, $this->today());

        return [
            'id' => $c->id, 'name' => $c->name, 'category' => $c->category, 'benefit' => $c->benefit, 'terms' => $c->terms, 'valid_from' => $from, 'valid_to' => $to,
            'address' => $c->address, 'phone' => $c->phone, 'email' => $c->email, 'website' => $c->website, 'audience' => $c->audience,
            'types' => ConventionRules::typesFromString($c->types), 'is_public' => $c->is_public, 'code' => $c->code, 'announced' => $c->announced_at !== null, 'has_image' => $c->image_path !== null,
            'status' => $status, 'status_label' => ConventionRules::statusLabels()[$status] ?? $status,
            'expiring' => ConventionRules::isExpiring($from, $to, $archived, $this->today()),
        ];
    }

    // ---------- Categorie ----------

    /**
     * Le categorie scelte dalla segreteria (o quelle proposte), più quelle in uso.
     *
     * @return list<string>
     */
    public function categories(): array
    {
        $saved = $this->settings->get(self::SETTING_CATEGORIES);
        $list = is_string($saved) ? ConventionRules::parseCategories($saved) : ConventionRules::defaultCategories();
        $used = array_values(array_filter(Convention::query()->whereNull('deleted_at')->where('category', '<>', '')->distinct()->pluck('category')->all(), is_string(...)));

        return ConventionRules::mergeCategories($list === [] ? ConventionRules::defaultCategories() : $list, $used);
    }

    /** Salva l'elenco delle categorie proposte (una per riga). */
    public function saveCategories(string $text): void
    {
        $list = ConventionRules::parseCategories($text);
        $this->settings->set(self::SETTING_CATEGORIES, implode("\n", $list));
        $this->audit->record('convention.categories', 'app.settings', null);
    }

    // ---------- A chi spetta ----------

    /**
     * I soci a cui spetta oggi (con la tessera valida e, se serve, del tipo previsto).
     *
     * @return list<string>
     */
    public function entitledIds(Convention $c): array
    {
        $active = $this->members->activeIds($this->today());
        if ($active === []) {
            return [];
        }
        $types = $c->audience === ConventionRules::AUDIENCE_TYPES ? ConventionRules::typesFromString($c->types) : array_keys(ConventionRules::memberTypes());
        $ids = $this->connection()->table('app.people')->whereIn('id', $active)->whereIn('type', $types)->whereNull('deleted_at')->whereNull('anonymized_at')->pluck('id')->all();

        return array_values(array_filter($ids, is_string(...)));
    }

    // ---------- Interni ----------

    /** @throws InvalidArgumentException */
    private function need(string $id): Convention
    {
        return $this->find($id) ?? throw new InvalidArgumentException('Convenzione non trovata.');
    }

    /** @param  array<string, mixed>  $in */
    private static function text(array $in, string $key): string
    {
        $v = $in[$key] ?? '';

        return is_string($v) ? trim($v) : '';
    }

    private function today(): string
    {
        return now('Europe/Rome')->toDateString();
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
