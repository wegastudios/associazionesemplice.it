<?php

declare(strict_types=1);

namespace App\Modules\Sito\Spec;

/** Tipi di campo ammessi nella specifica di una sezione (saas/docs/SITI.md §1). */
enum FieldKind: string
{
    case Text = 'text';
    case Long = 'long';
    case Image = 'image';
    case Link = 'link';
    case Flag = 'flag';
    case Choice = 'choice';
    case Items = 'items';
}
