<?php

declare(strict_types=1);

use App\Modules\Sport\Rules\SportWorkRules as W;

// Soglie del lavoro sportivo dilettantistico (D.Lgs. 36/2021). Regole DA FAR CONTROLLARE AI CONSULENTI: i casi sono calcolati a mano.

function refusedWork(callable $fn): string
{
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }

    return '';
}

it('le soglie sono 5.000 e 15.000 euro', function (): void {
    expect(W::CONTRIBUTION_FREE_CENTS)->toBe(500_000)->and(W::TAX_FREE_CENTS)->toBe(1_500_000);
});

it('sotto i 5.000 euro non ci sono né contributi né imposte', function (): void {
    expect(W::split(0, 400_000))->toBe(['taxable' => 0, 'exemptTax' => 400_000, 'contributionBase' => 0, 'withholding' => 0, 'net' => 400_000]);
});

it('oltre i 5.000 euro i contributi si calcolano solo sulla parte eccedente', function (): void {
    expect(W::split(400_000, 300_000))->toBe(['taxable' => 0, 'exemptTax' => 300_000, 'contributionBase' => 200_000, 'withholding' => 0, 'net' => 300_000]);
});

it('oltre i 15.000 euro la ritenuta è solo sulla parte eccedente', function (): void {
    expect(W::split(1_400_000, 300_000))->toBe(['taxable' => 200_000, 'exemptTax' => 100_000, 'contributionBase' => 300_000, 'withholding' => 40_000, 'net' => 260_000])
        ->and(W::split(2_000_000, 100_000))->toBe(['taxable' => 100_000, 'exemptTax' => 0, 'contributionBase' => 100_000, 'withholding' => 20_000, 'net' => 80_000])
        ->and(W::split(0, 2_000_000))->toBe(['taxable' => 500_000, 'exemptTax' => 1_500_000, 'contributionBase' => 1_500_000, 'withholding' => 100_000, 'net' => 1_900_000]);
});

it('la ritenuta si arrotonda al centesimo, da mezzo in su', function (): void {
    expect(W::split(1_500_000, 3)['withholding'])->toBe(1)->and(W::split(1_500_000, 2)['withholding'])->toBe(0);
});

it('la somma dei pezzi di un compenso non cambia in nessuna fascia', function (): void {
    foreach ([0, 499_999, 500_000, 1_499_999, 1_500_000, 9_000_000] as $prior) {
        foreach ([1, 1_000, 600_000, 5_000_000] as $gross) {
            $s = W::split($prior, $gross);
            expect($s['taxable'] + $s['exemptTax'])->toBe($gross)->and($s['net'] + $s['withholding'])->toBe($gross)->and($s['contributionBase'])->toBeLessThanOrEqual($gross);
        }
    }
});

it('rifiuta importi non positivi', function (): void {
    expect(refusedWork(fn () => W::split(-1, 100)))->toContain('positivi')->and(refusedWork(fn () => W::split(0, 0)))->toContain('positivi');
});

it('la fascia dipende dal cumulato', function (): void {
    expect(W::band(500_000))->toBe(W::BAND_FREE)->and(W::band(500_001))->toBe(W::BAND_CONTRIBUTIONS)
        ->and(W::band(1_500_000))->toBe(W::BAND_CONTRIBUTIONS)->and(W::band(1_500_001))->toBe(W::BAND_TAXABLE);
});

it('quanto manca alla prossima soglia', function (): void {
    expect(W::nextThreshold(0))->toBe(['limit' => 500_000, 'left' => 500_000])
        ->and(W::nextThreshold(500_001))->toBe(['limit' => 1_500_000, 'left' => 999_999])
        ->and(W::nextThreshold(1_500_001))->toBeNull();
});

it('la comunicazione è dovuta il 30 del mese dopo l\'inizio', function (): void {
    expect(W::communicationDue('2026-03-10'))->toBe('2026-04-30')
        ->and(W::communicationDue('2026-01-15'))->toBe('2026-02-28')
        ->and(W::communicationDue('2028-01-31'))->toBe('2028-02-29')
        ->and(W::communicationDue('2026-12-20'))->toBe('2027-01-30')
        ->and(refusedWork(fn () => W::communicationDue('2026-02-30')))->toContain('non è valida');
});

it('controlla i dati di un contratto', function (): void {
    $c = W::cleanContract(['kind' => 'cococo', 'role' => 'coach', 'role_detail' => ' Under 14 ', 'starts_on' => '2026-09-01', 'ends_on' => '2027-06-30', 'fee_note' => '']);
    expect($c)->toBe(['kind' => 'cococo', 'role' => 'coach', 'role_detail' => 'Under 14', 'starts_on' => '2026-09-01', 'ends_on' => '2027-06-30', 'fee_note' => ''])
        ->and(W::cleanContract(['kind' => 'occasional', 'role' => 'referee', 'starts_on' => '2026-09-01'])['ends_on'])->toBeNull();
    $ok = ['kind' => 'cococo', 'role' => 'coach', 'starts_on' => '2026-09-01'];
    expect(refusedWork(fn () => W::cleanContract(['kind' => 'boh'] + $ok)))->toContain('tipo di rapporto')
        ->and(refusedWork(fn () => W::cleanContract(['role' => 'boh'] + $ok)))->toContain('figura')
        ->and(refusedWork(fn () => W::cleanContract(['starts_on' => ''] + $ok)))->toContain('data di inizio')
        ->and(refusedWork(fn () => W::cleanContract(['ends_on' => '2026-08-01'] + $ok)))->toContain('data di fine');
});

it('le soglie e la ritenuta si possono cambiare, e i valori di partenza restano quelli di legge', function (): void {
    // Soglie 2.000 e 4.000 euro, ritenuta 10%: 3.000 già percepiti + 2.000 nuovi → 1.000 oltre i 4.000.
    expect(W::split(300_000, 200_000, 200_000, 400_000, 1000))->toBe(['taxable' => 100_000, 'exemptTax' => 100_000, 'contributionBase' => 200_000, 'withholding' => 10_000, 'net' => 190_000])
        ->and(W::band(300_000, 200_000, 400_000))->toBe(W::BAND_CONTRIBUTIONS)->and(W::band(450_000, 200_000, 400_000))->toBe(W::BAND_TAXABLE)
        ->and(W::nextThreshold(300_000, 200_000, 400_000))->toBe(['limit' => 400_000, 'left' => 100_000])
        ->and(W::communicationDue('2026-01-15', 10))->toBe('2026-02-10')->and(W::communicationDue('2026-01-15'))->toBe('2026-02-28')
        ->and(W::split(1_400_000, 300_000, W::CONTRIBUTION_FREE_CENTS, W::TAX_FREE_CENTS, 2000))->toBe(W::split(1_400_000, 300_000));
});
