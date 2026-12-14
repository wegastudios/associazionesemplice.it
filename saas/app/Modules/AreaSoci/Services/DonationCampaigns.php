<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Services;

use App\Modules\Core\Contracts\OrgDonations;
use App\Modules\Core\Contracts\OrgSettings;
use InvalidArgumentException;

/**
 * Le raccolte di donazioni (dal plugin): ognuna con nome, scopo, importi proposti e due righe di spiegazione, sulla
 * pagina pubblica /dona/{indirizzo}?raccolta=N. Senza raccolte vale la donazione generale.
 */
final readonly class DonationCampaigns
{
    public const SETTING = 'donations.campaigns';

    public const MAX = 20;

    public function __construct(private OrgSettings $settings) {}

    /** @return array<int, array{id: int, name: string, purpose: string, amounts: list<int>, note: string, active: bool}> */
    public function all(): array
    {
        $out = [];
        $raw = $this->settings->get(self::SETTING);
        $stored = is_string($raw) ? json_decode($raw, true) : null; // le impostazioni tengono solo valori semplici
        foreach (is_array($stored) ? $stored : [] as $c) {
            if (! is_array($c) || ! is_int($c['id'] ?? null) || ! is_string($c['name'] ?? null)) {
                continue;
            }
            $amounts = $c['amounts'] ?? [];
            $out[$c['id']] = ['id' => $c['id'], 'name' => $c['name'], 'purpose' => is_string($c['purpose'] ?? null) ? $c['purpose'] : '',
                'amounts' => array_values(array_filter(is_array($amounts) ? $amounts : [], is_int(...))), 'note' => is_string($c['note'] ?? null) ? $c['note'] : '',
                'active' => ($c['active'] ?? false) === true];
        }

        return $out;
    }

    /** @return array{id: int, name: string, purpose: string, amounts: list<int>, note: string, active: bool}|null solo se aperta */
    public function open(int $id): ?array
    {
        $c = $this->all()[$id] ?? null;

        return $c !== null && $c['active'] ? $c : null;
    }

    /** Crea (id null) o aggiorna una raccolta. $amounts è il testo scritto, ad esempio «5; 10; 25». */
    public function save(?int $id, string $name, string $purpose, string $amounts, string $note, bool $active): int
    {
        $name = mb_substr(trim($name), 0, 80);
        if ($name === '') {
            throw new InvalidArgumentException('Dai un nome alla raccolta: serve a riconoscerla nell\'elenco.');
        }
        $all = $this->all();
        if ($id !== null && ! isset($all[$id])) {
            throw new InvalidArgumentException('Raccolta non trovata.');
        }
        if ($id === null) {
            if (count($all) >= self::MAX) {
                throw new InvalidArgumentException('Hai già '.self::MAX.' raccolte: eliminane una.');
            }
            // I numeri non si riusano: il collegamento di una raccolta eliminata non ne apre un'altra.
            $next = $this->settings->get('donations.campaign_next');
            $id = max(is_int($next) ? $next : 1, $all === [] ? 1 : max(array_keys($all)) + 1);
            $this->settings->set('donations.campaign_next', $id + 1);
        }
        $all[$id] = ['id' => $id, 'name' => $name, 'purpose' => mb_substr(trim($purpose), 0, 120), 'amounts' => self::parseAmounts($amounts),
            'note' => mb_substr(trim($note), 0, 400), 'active' => $active];
        $this->settings->set(self::SETTING, json_encode(array_values($all), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $id;
    }

    public function delete(int $id): void
    {
        $all = $this->all();
        unset($all[$id]);
        $this->settings->set(self::SETTING, json_encode(array_values($all), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return list<int> centesimi: al massimo sei importi validi, separati da punto e virgola o spazio */
    public static function parseAmounts(string $text): array
    {
        $out = [];
        foreach (preg_split('/[;\s]+/', trim($text)) ?: [] as $part) {
            $raw = str_replace(',', '.', $part);
            $cents = is_numeric($raw) ? (int) round((float) $raw * 100) : 0;
            if ($cents >= OrgDonations::MIN_CENTS && $cents <= OrgDonations::MAX_CENTS && ! in_array($cents, $out, true)) {
                $out[] = $cents;
            }
        }

        return array_slice($out, 0, 6);
    }
}
