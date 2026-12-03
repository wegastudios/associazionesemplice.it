<?php

declare(strict_types=1);

use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\Features;
use App\Modules\Core\Models\Org;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/*
 * Funzioni pronte accese solo all'associazione di prova (decisione del 3/12/2026), mai alle altre né al valore globale.
 */

beforeEach(function (): void {
    Notification::fake();
});

it('accende il 5 per mille solo all\'associazione di prova, lo scrive nel registro e lo rimette a seguire il globale', function (): void {
    config(['saas.five_per_mille.enabled' => false]);
    $this->artisan('saas:org:create', ['name' => 'PROVA – non cliente', 'slug' => 'prova-non-cliente', 'owner-email' => 'prova@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $this->artisan('saas:org:create', ['name' => 'Altra', 'slug' => 'altra-circolo', 'owner-email' => 'altra@example.com', 'owner-name' => 'Titolare'])->assertSuccessful();
    $prova = Org::query()->where('slug', 'prova-non-cliente')->sole();
    $altra = Org::query()->where('slug', 'altra-circolo')->sole();

    $this->artisan('saas:org:prova-funzione', ['funzione' => 'five_per_mille'])->expectsOutputToContain('accesa')->assertSuccessful();
    app()->forgetScopedInstances();
    $features = app(Features::class);
    expect($features->enabled(Feature::FivePerMille, $prova->id))->toBeTrue()
        ->and($features->ignoresPlan(Feature::FivePerMille, $prova->id))->toBeTrue()
        ->and($features->enabled(Feature::FivePerMille, $altra->id))->toBeFalse()
        ->and($features->globalDefault(Feature::FivePerMille))->toBeFalse()
        ->and(DB::table('core.platform_audit')->where('action', 'org_features.changed')->where('subject', $prova->id)->count())->toBe(1);

    // Una seconda volta non scrive nulla.
    $this->artisan('saas:org:prova-funzione', ['funzione' => 'five_per_mille'])->assertSuccessful();
    expect(DB::table('core.platform_audit')->where('action', 'org_features.changed')->where('subject', $prova->id)->count())->toBe(1);

    $this->artisan('saas:org:prova-funzione', ['funzione' => 'five_per_mille', '--togli' => true])->assertSuccessful();
    app()->forgetScopedInstances();
    $features = app(Features::class);
    expect($features->enabled(Feature::FivePerMille, $prova->id))->toBeFalse()
        ->and(DB::table('core.org_features')->where('org_id', $prova->id)->count())->toBe(0);
});

it('rifiuta una funzione sconosciuta e l\'assenza dell\'associazione di prova', function (): void {
    $this->artisan('saas:org:prova-funzione', ['funzione' => 'non_esiste'])->assertFailed();
    $this->artisan('saas:org:prova-funzione', ['funzione' => 'five_per_mille'])->expectsOutputToContain('non c\'è')->assertFailed();
});
