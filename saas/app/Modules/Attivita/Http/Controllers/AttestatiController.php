<?php

declare(strict_types=1);

namespace App\Modules\Attivita\Http\Controllers;

use App\Modules\Attivita\Contracts\ActivityError;
use App\Modules\Attivita\Jobs\SendAttestatoMail;
use App\Modules\Attivita\Models\Activity;
use App\Modules\Attivita\Rules\AttestatoRules;
use App\Modules\Attivita\Services\ActivityService;
use App\Modules\Attivita\Services\AttendanceService;
use App\Modules\Attivita\Services\AttestatoPdf;
use App\Modules\Attivita\Services\AttestatoService;
use App\Modules\Core\Contracts\MailQueue;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Attestati di partecipazione di un'attività: impostazioni e chi ne ha diritto nel periodo. */
final readonly class AttestatiController
{
    public function __construct(
        private ActivityService $activities,
        private AttendanceService $attendance,
        private AttestatoService $attestati,
        private AttestatoPdf $pdf,
        private OrgContacts $contacts,
        private OrgContext $context,
    ) {}

    /** @return array{0: string, 1: string} */
    private function period(Request $request, Activity $a, string $fromKey = 'dal', string $toKey = 'al'): array
    {
        $year = preg_match('/^\d{4}$/', $a->social_year) === 1 ? $a->social_year : now('Europe/Rome')->format('Y');
        [$from, $to] = AttestatoRules::coursePeriod($year.'-01-01', $year.'-12-31', $a->starts_on?->toDateString() ?? '', $a->ends_on?->toDateString() ?? '');
        $custom = [$request->string($fromKey)->toString(), $request->string($toKey)->toString()];
        if (AttestatoRules::isDate($custom[0]) && AttestatoRules::isDate($custom[1]) && $custom[1] >= $custom[0]) {
            [$from, $to] = $custom;
        }

        return [$from, $to];
    }

    public function show(Request $request, string $activity): Response
    {
        $a = $this->find($activity);
        $settings = $this->attestati->settings($a->id);
        [$from, $to] = $this->period($request, $a);
        $today = now('Europe/Rome')->toDateString();
        $issued = [];
        foreach ($this->attestati->issuedFor($a->id) as $r) {
            if ($r['period_from'] === $from && $r['period_to'] === $to) {
                $issued[$r['person_id']] = ['id' => $r['id'], 'year' => $r['year'], 'numero' => $r['numero']];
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
            'template' => $this->attestati->template(),
            'defaults' => ['text' => AttestatoRules::DEFAULT_TEXT, 'footer' => AttestatoRules::DEFAULT_FOOTER],
            'canTemplate' => $request->user()?->can('org.settings') ?? false,
            'period' => ['from' => $from, 'to' => $to],
            'people' => $people,
            'canEdit' => $request->user()?->can('people.edit') === true && $request->user()->can('courses.manage'),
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

    /** Modello generale dell'associazione (testo di partenza e riga in fondo): impostazione dell'associazione. */
    public function saveTemplate(Request $request): RedirectResponse
    {
        $this->attestati->saveTemplate($request->string('text')->toString(), $request->string('footer')->toString());

        return back()->with('status', 'Modello degli attestati salvato.');
    }

    /** Rilascia l'attestato a chi ne ha diritto: attestati accesi, soglia raggiunta e periodo finito. */
    public function issue(Request $request, string $activity): RedirectResponse
    {
        $a = $this->find($activity);
        $settings = $this->attestati->settings($a->id);
        $personId = $request->string('person_id')->toString();
        [$from, $to] = $this->period($request, $a, 'from', 'to');
        $today = now('Europe/Rome')->toDateString();
        try {
            if ($settings['enabled'] !== 1) {
                throw new InvalidArgumentException('Gli attestati non sono accesi per questa attività.');
            }
            $row = null;
            foreach ($this->attendance->summary($a->id, $from, $to)['people'] as $p) {
                if ($p['id'] === $personId) {
                    $row = AttestatoRules::outcome($p['present'], $p['total'], $settings['min_pct'], $to, $today);
                }
            }
            if ($row === null || ! $row['eligible']) {
                throw new InvalidArgumentException('Questa persona non ha (ancora) diritto all\'attestato in questo periodo.');
            }
            $r = $this->attestati->issue($a->id, $personId, $from, $to, $today);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        return back()->with('status', ($r['reused'] ? 'Attestato già rilasciato: n. ' : 'Attestato rilasciato: n. ').$r['numero'].'/'.$r['year'].'.');
    }

    public function pdf(string $activity, string $attestato): HttpResponse
    {
        $a = $this->find($activity);
        $own = array_filter($this->attestati->issuedFor($a->id), static fn (array $r): bool => $r['id'] === $attestato);
        if ($own === []) {
            abort(404);
        }
        $built = $this->pdf->build($attestato);

        return response($built['pdf'], 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$built['filename'].'"']);
    }

    /** Manda l'attestato per email a chi l'ha ricevuto (subito se la posta lo permette, altrimenti in coda). */
    public function send(string $activity, string $attestato): RedirectResponse
    {
        $a = $this->find($activity);
        if (array_filter($this->attestati->issuedFor($a->id), static fn (array $r): bool => $r['id'] === $attestato) === []) {
            abort(404);
        }
        $to = SendAttestatoMail::recipient($attestato);
        if ($to === null) {
            throw ValidationException::withMessages(['form' => 'La persona non ha un\'email in anagrafica: scarica l\'attestato e consegnalo a mano.']);
        }
        $contacts = $this->contacts->all();
        if ($contacts === null) {
            throw ValidationException::withMessages(['form' => 'Per inviare l\'attestato per email servono email e telefono della segreteria (Dati dell\'ente). Intanto scaricalo e consegnalo a mano.']);
        }
        $org = $this->context->require();
        if (MailQueue::sendNowOrQueue(new SendAttestatoMail($org->id, $attestato), static fn () => SendAttestatoMail::send($attestato, $to['email'], $to['name'], $contacts, SendAttestatoMail::orgName($org)))) {
            return back()->with('status', 'Attestato mandato a '.$to['email'].'.');
        }

        return back()->with('status', 'L\'attestato partirà per '.$to['email'].' appena possibile: la posta in uscita è in pausa o ha raggiunto il limite dell\'ora.');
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
