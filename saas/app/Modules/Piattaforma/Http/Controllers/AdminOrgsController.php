<?php

declare(strict_types=1);

namespace App\Modules\Piattaforma\Http\Controllers;

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\FeatureSetting;
use App\Modules\Core\Contracts\OwnerExportFailed;
use App\Modules\Core\Contracts\OwnerExports;
use App\Modules\Documenti\Contracts\Csv;
use App\Modules\Piattaforma\Admin\PlatformAudit;
use App\Modules\Piattaforma\Admin\SuperAdmins;
use App\Modules\Piattaforma\Http\Middleware\UsePlatformSession;
use App\Modules\Piattaforma\Models\PlatformStaff;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use stdClass;
use Throwable;

/**
 * Associazioni nell'amministrazione della piattaforma: elenco, scheda e, nella scheda, la sezione «Funzioni» con gli
 * interruttori per singola associazione (Core\Contracts\Features). Lo staff che può modificare (amministratore, vendita)
 * cambia gli interruttori; «Accesa anche fuori piano» solo il super amministratore, sempre nel registro e in rosso.
 * Una funzione spenta non manda email automatiche; i dati restano e, riaccesa, riprende da dove era.
 */
final readonly class AdminOrgsController
{
    private const PER_PAGE = 50;

    public const FOLLOWS_GLOBAL = 'global';

    public const DATA_WARNING = 'Ci sono :n dati: restano, ma la funzione non lavora.';

    public function __construct(
        private DatabaseManager $db,
        private Features $features,
        private PlatformAudit $audit,
        private SuperAdmins $superAdmins,
    ) {}

    public function index(Request $request): View
    {
        $search = trim($request->string('q')->toString());
        $page = max(1, $request->integer('pagina', 1));
        $query = $this->orgs($search);
        $total = (clone $query)->count();
        $settings = $this->features->allSettings();

        $orgs = [];
        foreach ($query->orderBy('o.name')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->get(['o.id', 'o.name', 'o.slug', 'o.status', 'o.portal_ref']) as $row) {
            $id = self::text($row->id ?? null);
            $own = $settings[$id] ?? [];
            $orgs[] = [
                'id' => $id,
                'name' => self::text($row->name ?? null),
                'slug' => self::text($row->slug ?? null),
                'ref' => self::text($row->portal_ref ?? null),
                'status' => self::text($row->status ?? null),
                'custom' => array_map(static fn (string $f, FeatureSetting $s): array => ['label' => Feature::from($f)->label(), 'value' => $s->label(), 'red' => $s === FeatureSetting::OnAnyPlan], array_keys($own), array_values($own)),
            ];
        }

        return view('admin.orgs', [
            'orgs' => $orgs,
            'total' => $total,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'search' => $search,
        ]);
    }

    public function show(string $org): View
    {
        $row = $this->find($org);
        $staff = $this->staff();
        $settings = $this->features->settings($org);
        $counts = $this->counts($org);

        $features = [];
        foreach (Feature::cases() as $feature) {
            $setting = $settings[$feature->value] ?? null;
            $features[] = [
                'key' => $feature->value,
                'label' => $feature->label(),
                'setting' => $setting === null ? self::FOLLOWS_GLOBAL : $setting->value,
                'global' => $this->features->globalDefault($feature),
                'on' => $this->features->enabled($feature, $org),
                'requires' => array_map(static fn (Feature $r): string => $r->label(), $feature->requires()),
                'count' => $counts === null ? null : ($counts[$feature->value] ?? null),
                'red' => $setting === FeatureSetting::OnAnyPlan,
            ];
        }

        return view('admin.org', [
            'org' => [
                'id' => $org,
                'name' => self::text($row->name ?? null),
                'slug' => self::text($row->slug ?? null),
                'ref' => self::text($row->portal_ref ?? null),
                'status' => self::text($row->status ?? null),
                'plan' => $this->plan($org),
            ],
            'features' => $features,
            'canWrite' => $staff->canWrite(),
            'super' => $this->superAdmins->is($staff),
            'settings' => [self::FOLLOWS_GLOBAL => 'Segue il globale', FeatureSetting::On->value => FeatureSetting::On->label(), FeatureSetting::Off->value => FeatureSetting::Off->label(), FeatureSetting::OnAnyPlan->value => FeatureSetting::OnAnyPlan->label()],
        ]);
    }

    public function saveFeatures(Request $request, string $org): RedirectResponse
    {
        $this->find($org);
        $staff = $this->staff();
        $sent = $request->input('features');
        $sent = is_array($sent) ? $sent : [];
        $before = $this->features->settings($org);
        $wasOn = [];
        foreach (Feature::cases() as $feature) {
            $wasOn[$feature->value] = $this->features->enabled($feature, $org);
        }

        // Prima tutti i controlli, poi le scritture: una scelta non permessa non lascia il resto a metà.
        $changes = [];
        foreach (Feature::cases() as $feature) {
            $raw = $sent[$feature->value] ?? null;
            if (! is_string($raw)) {
                continue; // non inviata: resta com'è
            }
            $new = $raw === self::FOLLOWS_GLOBAL ? null : FeatureSetting::tryFrom($raw);
            if ($raw !== self::FOLLOWS_GLOBAL && $new === null) {
                throw ValidationException::withMessages(['features.'.$feature->value => 'Scelta non valida.']);
            }
            $old = $before[$feature->value] ?? null;
            if ($new === $old) {
                continue;
            }
            abort_if($new === FeatureSetting::OnAnyPlan && ! $this->superAdmins->is($staff), 403, '«Accesa anche fuori piano» la sceglie solo il super amministratore.');
            $changes[] = [$feature, $old, $new];
        }

        foreach ($changes as [$feature, $old, $new]) {
            $this->features->set($org, $feature, $new, $staff->id);
            $this->audit->record('org_features.changed', $staff->id, $org, [
                'feature' => $feature->value,
                'before' => $old === null ? self::FOLLOWS_GLOBAL : $old->value,
                'after' => $new === null ? self::FOLLOWS_GLOBAL : $new->value,
            ], $request);
        }

        // Spenta adesso (anche per una dipendenza) una funzione che ha dati: l'avviso dice che restano.
        $warnings = [];
        $counts = null;
        foreach (Feature::cases() as $feature) {
            if (! ($wasOn[$feature->value] ?? false) || $this->features->enabled($feature, $org)) {
                continue;
            }
            $counts ??= $this->counts($org) ?? [];
            $n = $counts[$feature->value] ?? 0;
            if ($n > 0) {
                $warnings[] = $feature->label().': '.self::warning($n);
            }
        }

        return redirect()->route('platform.orgs.show', ['org' => $org])
            ->with('status', $changes === [] ? 'Nessuna modifica.' : 'Funzioni salvate.')
            ->with('warnings', $warnings);
    }

    public function ownerExport(Request $request, string $org): RedirectResponse
    {
        $this->find($org);
        $staff = $this->staff();
        $days = $request->integer('days', 30);
        if ($days < 1 || $days > OwnerExports::MAX_DAYS) {
            throw ValidationException::withMessages(['days' => 'I giorni vanno da 1 a '.OwnerExports::MAX_DAYS.'.']);
        }
        try {
            $id = app(OwnerExports::class)->prepareForOwner($org, $days, $staff->id);
        } catch (OwnerExportFailed $e) {
            throw ValidationException::withMessages(['days' => $e->getMessage()]);
        }
        $this->audit->record('org.owner_export_requested', $staff->id, $org, ['export' => $id, 'days' => $days], $request);

        return redirect()->route('platform.orgs.show', ['org' => $org])
            ->with('status', 'Copia in preparazione: il titolare riceve un\'email quando è pronta.');
    }

    /** Elenco «associazione → funzioni», per lo staff: per ogni funzione accesa o spenta e da dove viene. */
    public function export(): Response
    {
        $settings = $this->features->allSettings();
        $rows = [];
        foreach ($this->orgs('')->orderBy('o.name')->get(['o.id', 'o.name', 'o.slug', 'o.status', 'o.portal_ref']) as $row) {
            $id = self::text($row->id ?? null);
            $line = [self::text($row->name ?? null), self::text($row->portal_ref ?? null), self::text($row->slug ?? null), self::text($row->status ?? null)];
            foreach (Feature::cases() as $feature) {
                $setting = $settings[$id][$feature->value] ?? null;
                $line[] = ($this->features->enabled($feature, $id) ? 'accesa' : 'spenta').' ('.match ($setting) {
                    null => 'globale',
                    FeatureSetting::OnAnyPlan => 'anche fuori piano',
                    default => 'associazione',
                }.')';
            }
            $rows[] = $line;
        }
        $header = ['Associazione', 'Riferimento', 'Indirizzo', 'Stato', ...array_map(static fn (Feature $f): string => $f->label(), Feature::cases())];

        return response(Csv::build($header, $rows), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="associazioni-funzioni-'.now('Europe/Rome')->format('Y-m-d').'.csv"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public static function warning(int $n): string
    {
        return str_replace(':n', (string) $n, self::DATA_WARNING);
    }

    private function orgs(string $search): Builder
    {
        $query = $this->db->connection('pgsql')->table('core.orgs as o')->whereNull('o.deleted_at');
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower($search)).'%';
            $query->where(static fn (Builder $q) => $q->whereRaw('lower(o.name) like ?', [$like])->orWhereRaw('lower(o.slug) like ?', [$like])->orWhereRaw('lower(coalesce(o.portal_ref, \'\')) like ?', [$like]));
        }

        return $query;
    }

    private function find(string $org): stdClass
    {
        abort_unless(Str::isUuid($org), 404);
        $row = $this->db->connection('pgsql')->table('core.orgs')->where('id', $org)->whereNull('deleted_at')->first(['id', 'name', 'slug', 'status', 'portal_ref']);
        abort_unless($row instanceof stdClass, 404);

        return $row;
    }

    private function staff(): PlatformStaff
    {
        $staff = Auth::guard(UsePlatformSession::GUARD)->user();
        abort_unless($staff instanceof PlatformStaff, 403);

        return $staff;
    }

    /** @return array<string, int>|null null se il database dell'associazione non risponde: l'avviso non si può dare */
    private function counts(string $org): ?array
    {
        try {
            return $this->features->dataCounts($org);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    private function plan(string $org): string
    {
        $claims = $this->db->connection('pgsql')->table('core.org_entitlements')->where('org_id', $org)->value('claims');
        $claims = is_string($claims) ? json_decode($claims, true) : null;
        $plan = is_array($claims) && is_array($claims['subscription'] ?? null) ? ($claims['subscription']['plan'] ?? null) : null;

        return is_string($plan) && $plan !== '' ? $plan : '—';
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
