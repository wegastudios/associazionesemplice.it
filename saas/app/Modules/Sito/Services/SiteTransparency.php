<?php

declare(strict_types=1);

namespace App\Modules\Sito\Services;

use App\Modules\Contabilita\Contracts\PublicContributions;
use App\Modules\Sito\Models\Site;
use Carbon\CarbonImmutable;

/**
 * La pagina «Trasparenza» precompilata con i contributi pubblici registrati in contabilità (L. 124/2017). Scrive solo la
 * bozza: che cosa pubblicare lo decide l'associazione con il suo commercialista, e pubblica lei.
 */
final readonly class SiteTransparency
{
    private const MAX_ROWS = 40;

    public function __construct(private PublicContributions $contributions, private SiteEditor $editor) {}

    /**
     * I dati della scheda: null se la funzione è spenta per l'associazione.
     *
     * @return list<array{year: int, rows: int, total: string, threshold: string, mustPublish: bool, due: string}>|null
     */
    public function panel(): ?array
    {
        if (! $this->contributions->enabled()) {
            return null;
        }
        $now = (int) now()->format('Y');
        $out = [];
        foreach ([$now - 1, $now] as $year) {
            $data = $this->contributions->year($year);
            $out[] = [
                'year' => $year, 'rows' => count($data['rows']), 'total' => self::euro($data['total']), 'threshold' => self::euro($data['threshold']),
                'mustPublish' => $data['must_publish'], 'due' => self::date($data['due']),
            ];
        }

        return $out;
    }

    /**
     * Mette (o rifà) nella bozza la pagina «Trasparenza» con i contributi dell'anno.
     *
     * @return int quante voci non sono entrate perché oltre il massimo della sezione
     *
     * @throws SiteError
     */
    public function prepare(Site $site, string $orgName, int $year): int
    {
        if (! $this->contributions->enabled()) {
            throw new SiteError('La funzione Trasparenza non è accesa.');
        }
        $data = $this->contributions->year($year);
        $items = [];
        foreach ($data['rows'] as $row) {
            $description = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $row['description']));
            $items[] = [
                'grantor' => $description !== '' ? mb_substr($description, 0, 120) : 'Contributo pubblico',
                'amount' => self::euro($row['amount']), 'date' => self::date($row['date']),
            ];
        }
        if ($items === []) {
            throw new SiteError('Nel '.$year.' non risultano contributi pubblici registrati in contabilità.');
        }
        $this->editor->setTransparency($site, $orgName, [
            'title' => 'Contributi pubblici '.$year,
            'body' => 'Contributi pubblici ricevuti nel '.$year.' (legge 124/2017).',
            'items' => array_slice($items, 0, self::MAX_ROWS),
        ]);

        return max(0, count($items) - self::MAX_ROWS);
    }

    private static function euro(int $cents): string
    {
        return ($cents < 0 ? '-' : '').'€ '.number_format(abs($cents) / 100, 2, ',', '.');
    }

    private static function date(string $iso): string
    {
        return $iso === '' ? '' : CarbonImmutable::parse($iso)->format('d/m/Y');
    }
}
