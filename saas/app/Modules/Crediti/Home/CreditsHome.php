<?php

declare(strict_types=1);

namespace App\Modules\Crediti\Home;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\HomeItem;
use App\Modules\Core\Contracts\HomeWidget;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Crediti\Services\CourseCoinService;
use App\Modules\Crediti\Services\CreditService;

/** Bacheca: le restituzioni in moneta non riuscite e gli euro da restituire, per chi registra i rimborsi. */
final readonly class CreditsHome implements HomeWidget
{
    public function __construct(
        private CreditService $credits,
        private CourseCoinService $courseCoins,
    ) {}

    public function items(Operator $operator): array
    {
        if (! $operator->can(Ability::IssueRefunds) || ! $operator->can(Ability::ViewPeople) || ! $this->credits->enabled()) {
            return [];
        }
        $out = [];
        $name = $this->credits->coinName()->plural;
        $failed = count($this->courseCoins->failedRefunds());
        if ($failed > 0) {
            $out[] = HomeItem::todo(($failed === 1 ? '1 restituzione in ' : $failed.' restituzioni in ').$name.' non riuscita'.($failed === 1 ? '' : 'e').': da sistemare a mano',
                '/gestionale/crediti', 'danger', null, 20);
        }
        $euro = count($this->courseCoins->euroToReturn());
        if ($euro > 0) {
            $out[] = HomeItem::todo(($euro === 1 ? '1 mese pagato in ' : $euro.' mesi pagati in ').$name.' da restituire in euro', '/gestionale/crediti', 'warn', null, 40);
        }

        return $out;
    }
}
