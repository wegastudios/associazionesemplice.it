<?php

declare(strict_types=1);

use App\Modules\Contabilita\Contracts\CategoryKind;
use App\Modules\Contabilita\Contracts\Income;
use App\Modules\Contabilita\Contracts\IncomeLine;
use App\Modules\Contabilita\Contracts\Ledger;
use App\Modules\Contabilita\Export\ContabilitaPersonData;
use App\Modules\Contabilita\Models\Account;
use App\Modules\Contabilita\Models\Category;
use App\Modules\Soci\Models\Person;

// Fascicolo dei dati di una persona, parte della contabilità (come il Privacy::export del plugin). Dati inventati.

it('mette i pagamenti in cui la persona è persona o pagante, senza gli annullati né quelli degli altri', function (): void {
    $this->travelTo(new DateTimeImmutable('2027-02-10 10:00:00'));
    $org = $this->createOrg('APS Prova');
    $this->orgContext()->run($org->id, function (): void {
        $mum = Person::create(['first_name' => 'Anna', 'last_name' => 'Bianchi'])->id;
        $kid = Person::create(['first_name' => 'Leo', 'last_name' => 'Bianchi'])->id;
        $other = Person::create(['first_name' => 'Ugo', 'last_name' => 'Verdi'])->id;
        $cash = Account::query()->where('type', 'cash')->sole()->id;
        $fee = Category::query()->where('kind', CategoryKind::ActivityFee)->sole()->id;
        $l = app(Ledger::class);
        $l->recordIncome(new Income('2027-01-10', $cash, [new IncomeLine($fee, 1000, 'Corso Anna')], personId: $mum, receipt: false));
        $l->recordIncome(new Income('2027-01-11', $cash, [new IncomeLine($fee, 2000, 'Corso Leo')], personId: $kid, receipt: false, payerId: $mum));
        $l->recordIncome(new Income('2027-01-12', $cash, [new IncomeLine($fee, 3000, 'Ugo')], personId: $other, receipt: false));
        $gone = $l->recordIncome(new Income('2027-01-13', $cash, [new IncomeLine($fee, 4000, 'Sbagliato')], personId: $mum, receipt: false));
        $l->void($gone['transactions'][0], 'Prova');

        $data = app(ContabilitaPersonData::class)->sections($mum);
        expect($data)->toHaveKeys(['pagamenti', 'rimborsi_volontario'])
            ->and(array_column($data['pagamenti'], 'descrizione'))->toBe(['Corso Anna', 'Corso Leo'])
            ->and($data['pagamenti'][0])->toMatchArray(['data' => '2027-01-10', 'tipo' => 'entrata', 'importo_centesimi' => 1000, 'modalita' => 'Contanti'])
            ->and($data['rimborsi_volontario'])->toBe([])
            ->and(array_column(app(ContabilitaPersonData::class)->sections($kid)['pagamenti'], 'descrizione'))->toBe(['Corso Leo']);
    });
});
