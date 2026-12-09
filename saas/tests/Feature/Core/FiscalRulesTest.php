<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\FiscalRules;
use App\Modules\Core\Contracts\FiscalRuleSet;
use App\Modules\Core\Org\DefaultFiscalRules;
use App\Modules\Core\Org\OrgFiscalRules;

// Regole fiscali impostabili (principio del titolare 9/12/2026): per ora i valori di legge dei moduli.

function fiscalRulesWith(FiscalRule ...$rules): FiscalRules
{
    app()->instance('test.fiscal_rules', new readonly class($rules) implements FiscalRuleSet
    {
        /** @param  list<FiscalRule>  $list */
        public function __construct(private array $list) {}

        public function rules(): array
        {
            return $this->list;
        }
    });
    app()->tag(['test.fiscal_rules'], FiscalRuleSet::TAG);

    return new DefaultFiscalRules(app());
}

it('restituisce il valore di legge dichiarato dal modulo, per tipo', function (): void {
    $rules = fiscalRulesWith(
        new FiscalRule('prova.soglia_cents', 'Prova', 'Soglia', 'cents', 500_000, 'Norma di prova', 0),
        new FiscalRule('prova.attivo', 'Prova', 'Regime', 'bool', false, 'Norma di prova'),
        new FiscalRule('prova.modo', 'Prova', 'Modo', 'choice', 'incasso', 'Norma di prova', choices: ['incasso' => 'Dal giorno dell\'incasso', 'mese' => 'Dal mese dell\'attività']),
    );

    expect($rules->int('prova.soglia_cents'))->toBe(500_000)
        ->and($rules->int('prova.soglia_cents', '2027-01-01'))->toBe(500_000)
        ->and($rules->bool('prova.attivo'))->toBeFalse()
        ->and($rules->choice('prova.modo'))->toBe('incasso')
        ->and(array_keys($rules->all()))->toContain('prova.soglia_cents', 'prova.attivo', 'prova.modo');
});

it('una chiave non dichiarata, un tipo sbagliato o una chiave doppia sono errori di programma', function (): void {
    $rules = fiscalRulesWith(new FiscalRule('prova.soglia_cents', 'Prova', 'Soglia', 'cents', 1, 'Norma di prova'));
    expect(fn () => $rules->int('prova.altro'))->toThrow(LogicException::class, 'non dichiarata')
        ->and(fn () => $rules->bool('prova.soglia_cents'))->toThrow(LogicException::class, 'di tipo cents');

    $double = fiscalRulesWith(new FiscalRule('prova.x', 'Prova', 'X', 'bool', true, 'N'), new FiscalRule('prova.x', 'Prova', 'X', 'bool', true, 'N'));
    expect(fn () => $double->all())->toThrow(LogicException::class, 'due volte');
});

it('rifiuta valori di partenza fuori tipo o fuori limiti', function (): void {
    expect(fn () => new FiscalRule('prova.p', 'Prova', 'P', 'bp', 20_000, 'N', 0, 10_000))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new FiscalRule('prova.c', 'Prova', 'C', 'choice', 'no', 'N', choices: ['si' => 'Sì']))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new FiscalRule('senza_modulo', 'Prova', 'K', 'bool', true, 'N'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new FiscalRule('prova.t', 'Prova', 'T', 'altro', true, 'N'))->toThrow(InvalidArgumentException::class);
});

it('il servizio è registrato e nessun modulo dichiara una chiave due volte', function (): void {
    expect(app(FiscalRules::class))->toBeInstanceOf(OrgFiscalRules::class)
        ->and(app(FiscalRules::class)->all())->toBeArray();
});
