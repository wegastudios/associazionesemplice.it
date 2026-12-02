<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

/**
 * Ogni modulo nuovo dichiara le sue voci di menu con il tag MenuSection::TAG; il layout le aggiunge ai gruppi esistenti
 * (stesso nome) o in gruppi nuovi prima di «Gestione». Le voci dei moduli di prima restano scritte in AppLayout.vue.
 */
interface MenuSection
{
    public const TAG = 'saas.menu-sections';

    /** @return list<MenuLink> */
    public function links(): array;
}
