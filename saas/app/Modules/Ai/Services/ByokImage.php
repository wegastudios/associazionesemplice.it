<?php

declare(strict_types=1);

namespace App\Modules\Ai\Services;

use App\Modules\Ai\Contracts\AiError;
use App\Modules\Ai\Contracts\GeneratedImage;
use App\Modules\Ai\Contracts\ImageGeneration;
use App\Modules\Ai\Vendors\ImageProvider;
use App\Modules\Cifratura\Contracts\StorageQuota;
use App\Modules\Core\Contracts\AddOns;
use App\Modules\Core\Contracts\Feature;
use App\Modules\Core\Contracts\OrgContext;
use RuntimeException;

/**
 * Immagini con la chiave dell'associazione, solo con i fornitori che le sanno fare (OpenAI, Gemini). Tetto tecnico mensile
 * dello scopo «image» (AiCaps), restituito se il fornitore sbaglia o l'immagine non è valida; si controlla che nello spazio
 * del piano ci sia posto prima di consegnarla (StorageFull è una RuntimeException: il suo messaggio passa così com'è).
 */
final readonly class ByokImage implements ImageGeneration
{
    /** Oltre questa dimensione l'immagine è scartata (byte). */
    public const MAX_BYTES = 10 * 1024 * 1024;

    private const MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __construct(
        private AddOns $addOns,
        private AiKeys $keys,
        private AiCaps $caps,
        private StorageQuota $quota,
        private OrgContext $context,
    ) {}

    public function available(): bool
    {
        $current = $this->addOns->enabled(Feature::AiByok) ? $this->keys->current() : null;

        return $current !== null && $current['provider'] instanceof ImageProvider && self::imageModel($current['id']) !== null;
    }

    public function generate(string $prompt): GeneratedImage
    {
        $prompt = trim($prompt);
        if ($prompt === '' || mb_strlen($prompt) > 1000) {
            throw new AiError('Descrivi l\'immagine in al massimo 1000 caratteri.');
        }
        $current = $this->addOns->enabled(Feature::AiByok) ? $this->keys->current() : null;
        if ($current === null) {
            throw new AiError('Per usare l\'AI imposta il fornitore e la tua chiave in «AI con la tua chiave».');
        }
        $model = self::imageModel($current['id']);
        if (! $current['provider'] instanceof ImageProvider || $model === null) {
            throw new AiError('Il fornitore scelto non è disponibile per le immagini: scegli OpenAI o Gemini.');
        }
        if (! $this->caps->take(self::PURPOSE)) {
            $cap = AiCaps::cap(self::PURPOSE);
            throw new AiError("Hai raggiunto il limite tecnico di {$cap} immagini al mese con la tua chiave: si azzera il mese prossimo.");
        }
        try {
            $made = $current['provider']->generateImage($current['key'], $model, $prompt);
            $this->assertImage($made['bytes'], $made['mime']);
            $this->quota->assertRoom($this->context->require()->id, strlen($made['bytes']));
        } catch (RuntimeException $e) {
            $this->caps->giveBack(self::PURPOSE);

            throw new AiError($e->getMessage(), 0, $e);
        }

        return new GeneratedImage($made['bytes'], $made['mime']);
    }

    /** Il modello per le immagini del fornitore (config/ai_models.php, «image»); null se non sa farle. */
    public static function imageModel(string $provider): ?string
    {
        $model = config("ai_models.image.{$provider}");

        return is_string($model) && $model !== '' ? $model : null;
    }

    /** @throws RuntimeException */
    private function assertImage(string $bytes, string $mime): void
    {
        $info = $bytes === '' || strlen($bytes) > self::MAX_BYTES ? false : @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($mime, self::MIMES, true) || $info['mime'] !== $mime) {
            throw new RuntimeException('Il fornitore non ha prodotto un\'immagine valida.');
        }
    }
}
