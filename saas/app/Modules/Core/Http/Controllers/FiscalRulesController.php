<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Contracts\FiscalRule;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Models\User;
use App\Modules\Core\Org\OrgFiscalRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Pagina «Regole fiscali» (titolare 9/12/2026): soglie, percentuali, termini e regimi dei moduli, con il valore di legge
 * di partenza, la fonte e le scelte dell'ente con «valido dal». La vede chi vede la contabilità; le cambiano titolare,
 * amministratore e commercialista (fiscal.rules). Le rotte stanno dietro `addon:fiscal_rules`.
 *
 * @phpstan-import-type Item from FiscalRule
 */
final readonly class FiscalRulesController
{
    public function __construct(private OrgFiscalRules $rules) {}

    public function index(Request $request): Response
    {
        $choices = $this->rules->choices();
        $ids = array_values(array_unique(array_filter(array_column($choices, 'set_by'), is_string(...))));
        $names = $ids === [] ? [] : User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
        $today = now('Europe/Rome')->toDateString();
        $sections = [];
        foreach ($this->rules->all() as $rule) {
            $history = array_values(array_filter($choices, static fn (array $c): bool => $c['key'] === $rule->key));
            $default = $this->rules->defaultOf($rule);
            $current = self::current($rule, $history, $today, $default);
            $sections[$rule->section][] = [
                'key' => $rule->key, 'label' => $rule->label, 'type' => $rule->type, 'source' => $rule->source,
                'default' => self::show($rule, $default),
                'current' => self::show($rule, $current),
                'input' => self::input($rule, $current),
                'choices' => $rule->choices,
                // Un elenco si cambia dall'ultima scelta in avanti, anche se è da venire.
                'items' => $rule->type === 'list' ? OrgFiscalRules::withDefaults($rule, $history === [] ? [] : FiscalRule::items($history[0]['value']) ?? []) : [],
                'history' => array_map(static fn (array $c): array => [
                    'id' => $c['id'], 'valid_from' => date('d/m/Y', (int) strtotime($c['valid_from'])), 'future' => $c['valid_from'] > $today,
                    'value' => self::show($rule, $c['value']), 'by' => is_string($c['set_by']) && is_string($names[$c['set_by']] ?? null) ? $names[$c['set_by']] : '',
                    'at' => $c['created_at'] === '' ? '' : date('d/m/Y H:i', (int) strtotime($c['created_at'])),
                ], $history),
            ];
        }
        ksort($sections);

        return Inertia::render('RegoleFiscali', [
            'sections' => array_map(static fn (string $name, array $rules): array => ['name' => $name, 'rules' => $rules], array_keys($sections), array_values($sections)),
            'today' => $today,
            'canEdit' => $request->user()?->can('fiscal.rules') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'key' => ['required', 'string', 'max:80'], 'value' => ['required_without:items', 'nullable', 'string', 'max:40'], 'valid_from' => ['required', 'date_format:Y-m-d'],
            'items' => ['sometimes', 'array', 'max:'.FiscalRule::MAX_ITEMS], 'items.*.key' => ['nullable', 'string', 'max:40'],
            'items.*.label' => ['required', 'string', 'max:'.FiscalRule::MAX_LABEL], 'items.*.active' => ['required', 'boolean'],
        ], ['items.*.label.required' => 'Scrivi il nome di ogni voce.']));
        try {
            $rule = $this->rules->rule(Input::string($data, 'key'));
            if ($rule->type === 'list') {
                $this->rules->setItems($rule->key, array_map(static fn (array $row): array => [
                    'key' => Input::optionalString($row, 'key') ?? '', 'label' => Input::string($row, 'label'), 'active' => Input::bool($row, 'active', false),
                ], Input::rows($data, 'items')), Input::string($data, 'valid_from'));

                return back()->with('success', 'Regola salvata.');
            }
            $this->rules->set($rule->key, self::parse($rule, Input::string($data, 'value')), Input::string($data, 'valid_from'));
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['value' => $e->getMessage()]);
        }

        return back()->with('success', 'Regola salvata.');
    }

    public function destroy(string $choice): RedirectResponse
    {
        try {
            $this->rules->remove($choice);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['value' => $e->getMessage()]);
        }

        return back()->with('success', 'Scelta tolta: vale di nuovo la regola precedente.');
    }

    /** Il valore scritto nella pagina, nel tipo della regola. */
    public static function parse(FiscalRule $rule, string $input): int|bool|string
    {
        $input = trim($input);
        if ($rule->type === 'bool') {
            return in_array($input, ['1', 'true', 'si', 'sì'], true);
        }
        if ($rule->type === 'choice') {
            return $input;
        }
        if (in_array($rule->type, ['days', 'months'], true)) {
            return preg_match('/^\d{1,5}$/', $input) === 1 ? (int) $input : throw new InvalidArgumentException('Scrivi un numero intero.');
        }
        // cents (euro) e bp (percentuale): due decimali al massimo, virgola o punto.
        $plain = str_replace(['€', '%', ' '], '', $input);
        $plain = str_contains($plain, ',') ? str_replace(['.', ','], ['', '.'], $plain) : $plain;
        if (preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $plain, $m) !== 1) {
            throw new InvalidArgumentException($rule->type === 'bp' ? 'Scrivi una percentuale, per esempio 3 o 3,5.' : 'Scrivi un importo, per esempio 150 o 10,50.');
        }

        return (int) $m[1] * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
    }

    /**
     * Il valore come si legge.
     *
     * @param  int|bool|string|list<Item>  $value
     */
    public static function show(FiscalRule $rule, int|bool|string|array $value): string
    {
        return match ($rule->type) {
            'bool' => $value === true ? 'Sì' : 'No',
            'choice' => is_string($value) ? ($rule->choices[$value] ?? $value) : '',
            'cents' => is_int($value) ? number_format($value / 100, 2, ',', '.').' €' : '',
            'bp' => is_int($value) ? rtrim(rtrim(number_format($value / 100, 2, ',', '.'), '0'), ',').'%' : '',
            'days' => is_int($value) ? $value.($value === 1 ? ' giorno' : ' giorni') : '',
            'months' => is_int($value) ? $value.($value === 1 ? ' mese' : ' mesi') : '',
            'list' => $value === [] ? 'nessuna voce' : implode(', ', array_map(static fn (array $i): string => $i['label'].($i['active'] ? '' : ' (spenta)'), FiscalRule::items($value) ?? [])),
            default => '',
        };
    }

    /**
     * Il valore da proporre nel campo; un elenco ha le sue voci a parte.
     *
     * @param  int|bool|string|list<Item>  $value
     */
    private static function input(FiscalRule $rule, int|bool|string|array $value): string
    {
        return match (true) {
            is_array($value) => '',
            is_bool($value) => $value ? '1' : '0',
            is_int($value) && in_array($rule->type, ['cents', 'bp'], true) => rtrim(rtrim(number_format($value / 100, 2, ',', ''), '0'), ','),
            default => (string) $value,
        };
    }

    /**
     * @param  list<array{id: string, key: string, valid_from: string, value: int|bool|string|list<Item>, set_by: ?string, created_at: string}>  $history
     * @param  int|bool|string|list<Item>  $default
     * @return int|bool|string|list<Item>
     */
    private static function current(FiscalRule $rule, array $history, string $today, int|bool|string|array $default): int|bool|string|array
    {
        foreach ($history as $c) {
            if ($c['valid_from'] <= $today && $rule->accepts($c['value'])) {
                return is_array($c['value']) ? OrgFiscalRules::withDefaults($rule, $c['value']) : $c['value'];
            }
        }

        return $default;
    }
}
