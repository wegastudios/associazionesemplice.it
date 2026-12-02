<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Middleware;

use App\Modules\Core\Contracts\Ability;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\CurrentOperator;
use App\Modules\Core\Contracts\DemoScale;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Contracts\MenuSection;
use App\Modules\Core\Contracts\Operator;
use App\Modules\Core\Contracts\OrgContacts;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgProfile;
use App\Modules\Core\Models\User;
use App\Modules\Crediti\Contracts\Credits;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\LifecyclePolicy;
use App\Modules\Portale\Contracts\Package;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * Dati condivisi con ogni pagina: solo il minimo. Niente dati dei soci qui: li passa ogni pagina, se servono.
 */
final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'demo_uploads_off' => DemoScale::uploadsOff(),
            'auth' => [
                'user' => $user instanceof User ? ['name' => $user->name, 'email' => $user->email] : null,
            ],
            // Funzione: si valuta quando la pagina viene preparata, dopo che il gestionale ha scelto l'associazione.
            'org' => static function (): ?array {
                $operator = app(CurrentOperator::class)->get();

                return $operator === null ? null : [
                    'id' => $operator->orgId,
                    'name' => $operator->orgName,
                    'role' => $operator->roleLabel(),
                    // Per mostrare solo le sezioni permesse; i controlli veri restano nelle rotte.
                    // Contatti della segreteria mancanti: promemoria fisso in ogni pagina del gestionale.
                    'contacts_missing' => app(OrgContext::class)->current() !== null && ! app(OrgContacts::class)->complete(),
                    // I dati obbligatori che mancano (anche i contatti): una sola banda li elenca.
                    'data_missing' => app(OrgContext::class)->current() !== null ? app(OrgProfile::class)->missing() : [],
                    'read_only' => app(LifecyclePolicy::class)->readOnly($operator->orgId),
                    'can' => array_values(array_map(static fn (Ability $a): string => $a->value, array_filter(Ability::cases(), $operator->can(...)))),
                    // I pacchetti attivi, per le sezioni che ne dipendono (Risorse).
                    'packages' => array_values(array_map(static fn (Package $p): string => $p->value,
                        array_filter(Package::cases(), app(Entitlements::class)->for($operator->orgId)->has(...)))),
                    // Moneta interna: il nome plurale per la voce di menu, o null se la funzione è spenta.
                    'coins' => app(OrgContext::class)->current() !== null && app(Credits::class)->enabled() ? app(Credits::class)->coinName()->plural : null,
                    // Rimborsi ai volontari (E8): la voce di menu solo con l'interruttore acceso per questa associazione.
                    'volunteer_refunds' => app(Features::class)->enabled(Feature::VolunteerRefunds, $operator->orgId),
                    // Le funzioni accese per questa associazione (interruttori per associazione), per le voci che ne dipendono.
                    // Con gli add-on: accese E comprate (AddOns); per le funzioni senza pacchetto vale solo l'interruttore.
                    'features' => array_values(array_map(static fn (Feature $f): string => $f->value,
                        array_filter(Feature::cases(), static fn (Feature $f): bool => app(AddOns::class)->enabled($f, $operator->orgId)))),
                    // Le voci di menu dichiarate dai moduli nuovi (MenuSection), già filtrate per permesso e add-on.
                    'menu' => self::menu($operator),
                ];
            },
            'flash' => [
                'status' => $request->session()->get('status'),
                'warning' => $request->session()->get('warning'),
            ],
        ];
    }

    /** @return list<array{group: string, href: string, label: string, icon: string, create: bool, hint: string|null}> */
    private static function menu(Operator $operator): array
    {
        $addOns = app(AddOns::class);
        $out = [];
        foreach (app()->tagged(MenuSection::TAG) as $section) {
            if (! $section instanceof MenuSection) {
                continue;
            }
            foreach ($section->links() as $link) {
                if (($link->ability === null || $operator->can($link->ability)) && ($link->feature === null || $addOns->enabled($link->feature, $operator->orgId))) {
                    $out[] = $link->toArray();
                }
            }
        }

        return $out;
    }
}
