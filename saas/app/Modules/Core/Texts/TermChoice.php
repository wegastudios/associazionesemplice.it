<?php

declare(strict_types=1);

namespace App\Modules\Core\Texts;

use App\Modules\Core\Contracts\OrgSettings;

/**
 * Il tipo di ente e il termine scelti dall'associazione (impostazioni «testi.*»), con quelli aggiunti da lei. Una scelta
 * che non c'è più nell'elenco torna a quella di serie.
 *
 * @phpstan-import-type Gender from Terms
 */
final readonly class TermChoice
{
    public const ENTITY = 'testi.tipo_ente';

    public const MEMBER = 'testi.termine';

    /** Aggiunti dall'associazione, una riga ciascuno come nel plugin: «nome;f» e «singolare;plurale;f». */
    public const CUSTOM_ENTITIES = 'testi.tipi_ente_aggiunti';

    public const CUSTOM_MEMBERS = 'testi.termini_aggiunti';

    /** @var array<string, string> */
    private array $map;

    public function __construct(
        public string $entity,
        public string $member,
        public string $customEntities = '',
        public string $customMembers = '',
    ) {
        $entities = Terms::entities($customEntities);
        $members = Terms::members($customMembers);
        $name = isset($entities[$entity]) ? $entity : Terms::DEFAULT_ENTITY;
        [$many, $gender] = $members[$member] ?? Terms::MEMBERS[Terms::DEFAULT_MEMBER];
        $this->map = Terms::map($name, $entities[$name] ?? 'f', isset($members[$member]) ? $member : Terms::DEFAULT_MEMBER, $many, $gender);
    }

    public static function current(OrgSettings $settings): self
    {
        $text = static function (string $key, string $default) use ($settings): string {
            $v = $settings->get($key);

            return is_string($v) && $v !== '' ? $v : $default;
        };

        return new self($text(self::ENTITY, Terms::DEFAULT_ENTITY), $text(self::MEMBER, Terms::DEFAULT_MEMBER), $text(self::CUSTOM_ENTITIES, ''), $text(self::CUSTOM_MEMBERS, ''));
    }

    public function apply(string $text): string
    {
        return Terms::apply($text, $this->map);
    }
}
