<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Rules\AttestatoRules;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\AttestatoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Attestati di partecipazione di un'attività: impostazioni e chi ne ha diritto nel periodo. */
final readonly class AttestatiController
{
    public function __construct(private ActivityService $activities, private AttendanceService $attendance, private AttestatoService $attestati) {}

    public function show(Request $request, string $activity): Response
    {
        $a = $this->find($activity);
        $settings = $this->attestati->settings($a->id);
        $year = preg_match('/^\d{4}$/', $a->social_year) === 1 ? $a->social_year : now('Europe/Rome')->format('Y');
        [$from, $to] = AttestatoRules::coursePeriod($year.'-01-01', $year.'-12-31', $a->starts_on?->toDateString() ?? '', $a->ends_on?->toDateString() ?? '');
        $custom = [$request->string('dal')->toString(), $request->string('al')->toString()];
        if (AttestatoRules::isDate($custom[0]) && AttestatoRules::isDate($custom[1]) && $custom[1] >= $custom[0]) {
            [$from, $to] = $custom;
        }
        $today = now('Europe/Rome')->toDateString();
        $issued = [];
        foreach ($this->attestati->issuedFor($a->id) as $r) {
            if ($r['period_from'] === $from && $r['period_to'] === $to) {
                $issued[$r['person_id']] = ['year' => $r['year'], 'numero' => $r['numero']];
            }
        }
        $summary = $this->attendance->summary($a->id, $from, $to);
        $people = array_map(static fn (array $p): array => [
            'id' => $p['id'], 'name' => $p['name'], 'issued' => $issued[$p['id']] ?? null,
        ] + AttestatoRules::outcome($p['present'], $p['total'], $settings['min_pct'], $to, $today), $summary['people']);

        return Inertia::render('Attivita/Attestati', [
            'activity' => ['id' => $a->id, 'name' => $a->name],
            'settings' => $settings,
            'signerName' => $settings['signer_person_id'] !== '' ? $this->signerName($settings['signer_person_id']) : null,
            'signers' => AttestatoRules::signerChoices(),
            'period' => ['from' => $from, 'to' => $to],
            'people' => $people,
            'canEdit' => ($request->user()?->can('people.edit') ?? false) && ($request->user()?->can('courses.manage') ?? false),
        ]);
    }

    public function save(Request $request, string $activity): RedirectResponse
    {
        $a = $this->find($activity);
        try {
            $this->attestati->saveSettings($a->id, [
                'enabled' => $request->boolean('enabled'), 'signers' => $request->input('signers'), 'signer_person_id' => $request->input('signer_person_id'),
                'min_pct' => $request->input('min_pct'), 'custom_text' => $request->input('custom_text'),
            ]);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        return back()->with('status', 'Impostazioni degli attestati salvate.');
    }

    private function find(string $id): Activity
    {
        try {
            return $this->activities->find($id);
        } catch (ActivityError) {
            abort(404);
        }
    }

    private function signerName(string $personId): ?string
    {
        return $this->attestati->personName($personId);
    }
}
