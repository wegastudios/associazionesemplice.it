<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Le regole fiscali di un modulo (soglie, percentuali, termini, regimi), con il valore di legge di partenza. Ogni modulo
 * le dichiara in una classe taggata FiscalRuleSet::TAG; FiscalRules le raccoglie tutte. Chiavi con il prefisso del
 * modulo (per esempio «sport.withholding_bp»), mai riusate per un significato diverso.
 */
interface FiscalRuleSet
{
    public const TAG = 'core.fiscal_rules';

    /** @return list<FiscalRule> */
    public function rules(): array;
}
