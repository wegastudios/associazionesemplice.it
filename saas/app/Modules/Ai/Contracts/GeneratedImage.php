<?php

declare(strict_types=1);

namespace App\Modules\Ai\Contracts;

/** Un'immagine prodotta dall'AI: i byte e il tipo (image/png, image/jpeg o image/webp). Niente è salvato: lo fa chi chiama. */
final readonly class GeneratedImage
{
    public function __construct(public string $bytes, public string $mime) {}
}
