<?php

declare(strict_types=1);

namespace App\Modules\Core\Texts;

use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Documenti\Contracts\SheetReader;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/**
 * La pagina «Testi personalizzati»: elenco, salvataggio, ripristino, file da esportare e reimportare (dal plugin,
 * TextsPage e TextsEngine). Si cambiano solo i testi del catalogo. Nel registro vanno le chiavi, mai i testi.
 *
 * @phpstan-type Row array{key: string, group: string, text: string, now: string, custom: string, note: string}
 */
final readonly class TextEditor
{
    public const MAX_LENGTH = 600;

    /** Tipi di ente e termini che l'associazione può aggiungere, per elenco. */
    public const MAX_ADDED = 20;

    public function __construct(
        private OrgTexts $texts,
        private OrgSettings $settings,
        private OrgContext $context,
        private DatabaseManager $db,
        private CurrentOperator $operator,
        private AuditLog $audit,
    ) {}

    public function terms(): TermChoice
    {
        return TermChoice::current($this->settings);
    }

    /** @return list<Row> «now» è il testo con tipo di ente e termini, senza la personalizzazione */
    public function rows(): array
    {
        $custom = $this->texts->custom();
        $terms = $this->terms();

        return array_values(array_map(static fn (array $e): array => [
            'key' => $e['key'], 'group' => $e['group'], 'text' => $e['text'], 'now' => $terms->apply($e['text']), 'custom' => $custom[$e['key']] ?? '', 'note' => $e['note'],
        ], TextCatalog::all()));
    }

    /** Perché un testo non va bene, o null. $custom è già su una riga. */
    public static function problem(string $original, string $custom): ?string
    {
        if (mb_strlen($custom) > self::MAX_LENGTH) {
            return 'Al massimo '.self::MAX_LENGTH.' caratteri.';
        }
        if (preg_match('/[<>\[\]`]/', $custom) === 1) {
            return 'Solo testo semplice: togli i caratteri < > [ ] e `.';
        }
        if (preg_match('/\p{L}/u', $custom) !== 1) {
            return 'Scrivi almeno una parola.';
        }
        $missing = TextCatalog::missing($original, $custom);
        if ($missing !== []) {
            return 'Manca '.implode(', ', $missing).': al suo posto va un dato, lascialo nel testo.';
        }
        $unknown = array_diff(TextCatalog::placeholders($custom), TextCatalog::placeholders($original));

        return $unknown === [] ? null : 'Qui non si può usare '.implode(', ', $unknown).'.';
    }

    /** Il testo scritto, su una riga sola e senza spazi attorno. */
    public static function oneLine(string $text): string
    {
        return trim(preg_replace('/[\s\p{Cc}]+/u', ' ', $text) ?? '');
    }

    /**
     * Salva i testi indicati: vuoto (o uguale a quello che si vedrebbe comunque) toglie la personalizzazione.
     *
     * @param  array<string, string>  $texts  per chiave del catalogo
     * @return array{set: int, removed: int}
     *
     * @throws InvalidArgumentException il primo testo che non va bene
     */
    public function save(array $texts): array
    {
        $catalog = TextCatalog::all();
        $terms = $this->terms();
        $set = [];
        $removed = [];
        foreach ($texts as $key => $text) {
            $entry = $catalog[$key] ?? throw new InvalidArgumentException('Testo non modificabile: ricarica la pagina.');
            $text = self::oneLine($text);
            if ($text === '' || $text === $terms->apply($entry['text'])) {
                $removed[] = $key;

                continue;
            }
            $problem = self::problem($entry['text'], $text);
            if ($problem !== null) {
                throw new InvalidArgumentException('«'.$entry['text'].'»: '.$problem);
            }
            $set[$key] = $text;
        }

        $org = $this->context->require()->id;
        $by = $this->operator->get()?->userId;
        $result = $this->connection()->transaction(function () use ($org, $by, $set, $removed): array {
            $before = $this->texts->custom();
            $set = array_filter($set, static fn (string $text, string $key): bool => ($before[$key] ?? null) !== $text, ARRAY_FILTER_USE_BOTH);
            $removed = array_values(array_filter($removed, static fn (string $key): bool => isset($before[$key])));
            if ($set !== []) {
                $this->connection()->table('app.custom_texts')->upsert(
                    array_map(static fn (string $key, string $text): array => ['org_id' => $org, 'key' => $key, 'text' => $text, 'updated_by' => $by, 'updated_at' => now()], array_keys($set), array_values($set)),
                    ['org_id', 'key'],
                    ['text', 'updated_by', 'updated_at'],
                );
                $this->audit->record('custom_text.saved', 'app.custom_texts', null, ['keys' => array_keys($set)]);
            }
            if ($removed !== []) {
                $this->connection()->table('app.custom_texts')->whereIn('key', $removed)->delete();
                $this->audit->record('custom_text.removed', 'app.custom_texts', null, ['keys' => $removed]);
            }

            return ['set' => count($set), 'removed' => count($removed)];
        });
        $this->texts->flush();

        return $result;
    }

    /** Toglie tutte le personalizzazioni (tipo di ente e termini restano). Restituisce quante erano. */
    public function reset(): int
    {
        $count = $this->connection()->transaction(function (): int {
            $count = $this->connection()->table('app.custom_texts')->delete();
            if ($count > 0) {
                $this->audit->record('custom_text.reset', 'app.custom_texts', null, ['count' => $count]);
            }

            return $count;
        });
        $this->texts->flush();

        return $count;
    }

    /**
     * Salva tipo di ente e termine, con quelli aggiunti dall'associazione.
     *
     * @param  list<array{name: string, gender: string}>  $entities
     * @param  list<array{one: string, many: string, gender: string}>  $members
     */
    public function saveTerms(string $entity, string $member, array $entities, array $members): void
    {
        $entityLines = self::lines(array_map(static fn (array $e): array => [$e['name'], $e['gender']], $entities));
        $memberLines = self::lines(array_map(static fn (array $m): array => [$m['one'], $m['many'], $m['gender']], $members));
        if (! isset(Terms::entities($entityLines)[$entity])) {
            throw new InvalidArgumentException('Scegli il tipo di ente dall\'elenco.');
        }
        if (! isset(Terms::members($memberLines)[$member])) {
            throw new InvalidArgumentException('Scegli dall\'elenco come si chiama chi partecipa.');
        }
        $this->connection()->transaction(function () use ($entity, $member, $entityLines, $memberLines): void {
            $this->settings->set(TermChoice::ENTITY, $entity);
            $this->settings->set(TermChoice::MEMBER, $member);
            $this->settings->set(TermChoice::CUSTOM_ENTITIES, $entityLines);
            $this->settings->set(TermChoice::CUSTOM_MEMBERS, $memberLines);
            $this->audit->record('custom_text.terms_saved', 'app.settings', null, ['keys' => [TermChoice::ENTITY, TermChoice::MEMBER]]);
        });
        $this->texts->flush();
    }

    /** Il file da aprire in Excel: si cambia la colonna «Personalizzato» e si reimporta. */
    public function csv(bool $onlyCustom): string
    {
        $rows = [];
        foreach ($this->rows() as $r) {
            if (! $onlyCustom || $r['custom'] !== '') {
                $rows[] = [$r['key'], $r['group'], $r['text'], $r['now'], $r['custom']];
            }
        }

        return Csv::build(['Chiave', 'Gruppo', 'Originale', 'Versione in uso', 'Personalizzato'], $rows);
    }

    /**
     * Applica un file esportato da qui: «Personalizzato» vuoto toglie la personalizzazione; le righe che non si possono
     * usare (testo fuori dal catalogo o non valido) si saltano e si contano.
     *
     * @return array{set: int, removed: int, ignored: int}
     *
     * @throws InvalidArgumentException
     */
    public function import(string $path, string $name): array
    {
        $table = SheetReader::read($path, $name)[0]['rows'] ?? [];
        $header = SheetReader::findHeader($table, static fn (array $h): bool => SheetReader::col($h, ['originale']) >= 0 && SheetReader::col($h, ['personalizzato']) >= 0);
        if ($header === null) {
            throw new InvalidArgumentException('Il file non ha le colonne «Originale» e «Personalizzato»: usa il file esportato da qui.');
        }
        $columns = SheetReader::normalizeHeader($table[$header] ?? []);
        $keyAt = SheetReader::col($columns, ['chiave']);
        $textAt = SheetReader::col($columns, ['originale']);
        $customAt = SheetReader::col($columns, ['personalizzato']);
        $catalog = TextCatalog::all();
        $byText = array_column($catalog, 'key', 'text');
        $texts = [];
        $ignored = 0;
        foreach (array_slice($table, $header + 1) as $cells) {
            $original = self::unquote($cells[$textAt] ?? '');
            $key = $keyAt >= 0 && isset($catalog[$cells[$keyAt] ?? '']) ? $cells[$keyAt] : ($byText[$original] ?? null);
            $custom = self::oneLine(self::unquote($cells[$customAt] ?? ''));
            if ($key === null || ($custom !== '' && self::problem($catalog[$key]['text'], $custom) !== null)) {
                $ignored += implode('', $cells) === '' ? 0 : 1;

                continue;
            }
            $texts[$key] = $custom;
        }

        return [...$this->save($texts), 'ignored' => $ignored];
    }

    /** L'apostrofo che l'esportazione mette davanti a una cella che Excel leggerebbe come formula. */
    private static function unquote(string $cell): string
    {
        $cell = trim($cell);

        return preg_match('/^\'[=+\-@]/', $cell) === 1 ? substr($cell, 1) : $cell;
    }

    /**
     * @param  list<list<string>>  $rows  nomi e, per ultimo, il genere
     */
    private static function lines(array $rows): string
    {
        if (count($rows) > self::MAX_ADDED) {
            throw new InvalidArgumentException('Se ne possono aggiungere al massimo '.self::MAX_ADDED.'.');
        }
        $out = [];
        foreach ($rows as $row) {
            $gender = array_pop($row);
            $names = array_map(static fn (string $n): string => mb_strtolower(str_replace('’', "'", self::oneLine($n))), $row);
            foreach ($names as $n) {
                if (preg_match(Terms::NAME, $n) !== 1) {
                    throw new InvalidArgumentException('Scrivi il nome con sole lettere e spazi, da 3 a 40 caratteri.');
                }
            }
            if (! in_array($gender, ['f', 'm'], true)) {
                throw new InvalidArgumentException('Scegli il genere: femminile o maschile.');
            }
            $out[] = implode(';', [...$names, $gender]);
        }

        return implode("\n", $out);
    }

    private function connection(): ConnectionInterface
    {
        return $this->db->connection($this->context->require()->connection);
    }
}
