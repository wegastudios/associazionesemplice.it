<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Le funzioni che si accendono e si spengono per singola associazione (decisione del titolare del 1/12/2026). Il valore
 * di partenza per tutte è la variabile d'ambiente (configurazione saas.<valore>.enabled); l'impostazione
 * dell'associazione, se c'è, la sostituisce. Si leggono solo da {@see Features}: un interruttore futuro si aggiunge qui.
 */
enum Feature: string
{
    case Credits = 'credits';
    case LessonsBilling = 'lessons_billing';
    case Refunds = 'refunds';
    case Funds = 'funds';
    case VolunteerRefunds = 'volunteer_refunds';
    case LedgerAttachments = 'ledger_attachments';
    case FundWatch = 'fund_watch';
    case PersonDelete = 'person_delete';

    public function label(): string
    {
        return match ($this) {
            self::Credits => 'AssoCrediti (moneta interna)',
            self::LessonsBilling => 'Corsi a lezioni effettive',
            self::Refunds => 'Cancellazioni e rimborsi delle attività',
            self::Funds => 'Fondi per i rimborsi',
            self::VolunteerRefunds => 'Rimborsi spese dei volontari',
            self::LedgerAttachments => 'Allegati della prima nota',
            self::FundWatch => 'Spese ai fondi e quadratura',
            self::PersonDelete => 'Elimina persona e conservazione dei certificati',
        };
    }

    /**
     * Le funzioni che devono essere accese perché questa lavori (senza i fondi le spese ai fondi restano spente, come prima).
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::FundWatch => [self::Funds],
            default => [],
        };
    }

    /** La chiave della configurazione con il valore di partenza: la legge solo l'implementazione di Features. */
    public function configKey(): string
    {
        return 'saas.'.$this->value.'.enabled';
    }
}
