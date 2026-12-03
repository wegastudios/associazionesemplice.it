<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Revisioni delle chiavi del 3/12/2026 (K5, W4): con la validazione fallita le chiavi dei fornitori non restano nella sessione.

it('nessuna chiave dei fornitori resta nella sessione quando la validazione fallisce', function (): void {
    $secrets = ['api_key', 'keys', 'stripe_secret', 'stripe_webhook', 'paypal_secret', 'sumup_api_key', 'p12_password', 'token'];
    Route::middleware('web')->post('/_prova/segreti', static function (Request $request): void {
        $request->validate(['obbligatorio' => ['required']]);
    });

    $this->from('/')->post('/_prova/segreti', array_fill_keys($secrets, 'valore-segreto') + ['nome' => 'Anna'])->assertSessionHasErrors('obbligatorio');

    foreach ($secrets as $field) {
        expect(session()->getOldInput($field))->toBeNull();
    }
    expect(session()->getOldInput('nome'))->toBe('Anna');
});
