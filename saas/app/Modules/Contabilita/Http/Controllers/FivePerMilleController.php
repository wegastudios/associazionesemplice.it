<?php

declare(strict_types=1);

namespace App\Modules\Contabilita\Http\Controllers;

use App\Modules\Contabilita\Contracts\LedgerError;
use App\Modules\Contabilita\Contracts\Money;
use App\Modules\Contabilita\Fiscal\FivePerMilleService;
use App\Modules\Contabilita\Rules\FivePerMilleRules;
use App\Modules\Core\Contracts\Input;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** 5 per mille (add-on Fiscale, dal plugin FivePmPage). Le rotte stanno dietro `addon:five_per_mille`. */
final readonly class FivePerMilleController
{
    public function __construct(private FivePerMilleService $fpm) {}

    public function index(Request $request): Response
    {
        $today = now('Europe/Rome')->toDateString();
        $labels = FivePerMilleRules::labels();
        $fmt = static fn (?string $d): ?string => $d === null ? null : date('d/m/Y', (int) strtotime($d));

        return Inertia::render('Contabilita/CinquePerMille', [
            'text' => $this->fpm->text(),
            'customText' => $this->fpm->customText(),
            'reminders' => $this->fpm->remindersOn(),
            'taxCodeMissing' => $this->fpm->taxCode() === '',
            'rows' => array_map(static function (array $r) use ($today, $labels, $fmt): array {
                $status = FivePerMilleRules::status($r, $today);

                return [
                    'id' => $r['id'], 'tax_year' => $r['tax_year'], 'amount' => Money::format($r['amount_cents']), 'choices' => $r['choices'],
                    'received_on' => $fmt($r['received_on']), 'due' => $fmt(FivePerMilleRules::dueDate($r['received_on'])),
                    'status' => $status, 'status_label' => $labels[$status] ?? '',
                    'reported_on' => $fmt($r['reported_on']), 'report_notes' => $r['report_notes'],
                    'must_send' => FivePerMilleRules::mustSend($r['amount_cents']), 'send_by' => $fmt(FivePerMilleRules::sendDate($r['received_on'])), 'sent_on' => $fmt($r['sent_on']),
                    'publish_by' => $fmt(FivePerMilleRules::publishDate($r['received_on'])), 'published_on' => $fmt($r['published_on']), 'published_url' => $r['published_url'],
                ];
            }, $this->fpm->all()),
            'today' => $today,
            'suggestedYear' => (int) substr($today, 0, 4) - 2,
            'canEdit' => $request->user()?->can('accounting.edit') ?? false,
            'canSettings' => $request->user()?->can('org.settings') ?? false,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['tax_year' => ['required', 'integer'], 'amount' => ['required', 'string', 'max:20'], 'choices' => ['nullable', 'integer'], 'received_on' => ['required', 'string', 'max:10']]));

        return $this->attempt(fn () => $this->fpm->add(self::int($data, 'tax_year'), Input::string($data, 'amount'), self::int($data, 'choices'), Input::string($data, 'received_on')), 'Contributo registrato.');
    }

    public function report(Request $request, string $contribution): RedirectResponse
    {
        $data = Input::of($request->validate(['reported_on' => ['required', 'string', 'max:10'], 'report_notes' => ['required', 'string', 'max:5000']]));

        return $this->attempt(fn () => $this->fpm->report($contribution, Input::string($data, 'reported_on'), Input::string($data, 'report_notes')), 'Rendiconto registrato.');
    }

    public function mark(Request $request, string $contribution, string $what): RedirectResponse
    {
        $data = Input::of($request->validate(['date' => ['required', 'string', 'max:10'], 'url' => ['nullable', 'string', 'max:500']]));

        return $this->attempt(fn () => $this->fpm->mark($contribution, $what === 'trasmesso' ? 'sent' : 'published', Input::string($data, 'date'), Input::optionalString($data, 'url')),
            $what === 'trasmesso' ? 'Trasmissione registrata.' : 'Pubblicazione registrata.');
    }

    public function destroy(string $contribution): RedirectResponse
    {
        return $this->attempt(fn () => $this->fpm->delete($contribution), 'Contributo eliminato.');
    }

    public function text(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate(['text' => ['nullable', 'string', 'max:1000']]));
        $this->fpm->saveText(Input::optionalString($data, 'text') ?? '');

        return back()->with('success', 'Messaggio salvato.');
    }

    /** Promemoria delle scadenze in Bacheca: acceso o spento dall'ente. */
    public function reminders(Request $request): RedirectResponse
    {
        $on = $request->boolean('on');
        $this->fpm->saveReminders($on);

        return back()->with('success', $on ? 'Promemoria del 5 per mille accesi.' : 'Promemoria del 5 per mille spenti.');
    }

    /** @param array<mixed> $data già validato come intero */
    private static function int(array $data, string $key): int
    {
        $v = Input::raw($data, $key);

        return is_numeric($v) ? (int) $v : 0;
    }

    /** @param Closure(): mixed $fn */
    private function attempt(Closure $fn, string $success): RedirectResponse
    {
        try {
            $fn();
        } catch (LedgerError $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }
}
