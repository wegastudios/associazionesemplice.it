<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use InvalidArgumentException;

/**
 * Una voce del menu del gestionale dichiarata da un modulo ({@see MenuSection}): così i moduli nuovi non toccano il layout.
 * La voce compare solo a chi ha il permesso $ability e solo se la funzione $feature lavora per l'associazione
 * ({@see AddOns}). Con $create la voce va nel foglio «Nuovo» (con $hint come riga sotto), non nel menu.
 */
final readonly class MenuLink
{
    /** Icone ammesse: quelle importate da AppLayout.vue (resources/js/components/ui/icons.js). */
    public const ICONS = ['BookOpen', 'CalendarDays', 'ClipboardList', 'FileText', 'Globe', 'Inbox', 'Landmark', 'ListChecks', 'Mail', 'Megaphone', 'Receipt', 'Trophy', 'Users', 'Vote'];

    public function __construct(
        public string $group,
        public string $href,
        public string $label,
        public string $icon,
        public ?Ability $ability = null,
        public ?Feature $feature = null,
        public bool $create = false,
        public ?string $hint = null,
    ) {
        if (! in_array($icon, self::ICONS, true)) {
            throw new InvalidArgumentException("Icona del menu non ammessa: {$icon}.");
        }
        if (! str_starts_with($href, '/gestionale/')) {
            throw new InvalidArgumentException("Voce del menu fuori dal gestionale: {$href}.");
        }
    }

    /** @return array{group: string, href: string, label: string, icon: string, create: bool, hint: string|null} */
    public function toArray(): array
    {
        return ['group' => $this->group, 'href' => $this->href, 'label' => $this->label, 'icon' => $this->icon, 'create' => $this->create, 'hint' => $this->hint];
    }
}
