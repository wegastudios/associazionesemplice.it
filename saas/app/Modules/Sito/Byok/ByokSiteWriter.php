<?php

declare(strict_types=1);

namespace App\Modules\Sito\Byok;

use App\Modules\Ai\Contracts\TextGeneration;
use App\Modules\Sito\Contracts\SiteWriter;
use App\Modules\Sito\Contracts\WriterRequest;
use RuntimeException;

/**
 * Scrive il sito con il fornitore e la chiave dell'associazione (livello AI condiviso, scopo «site»: tetto mensile
 * compreso). L'uscita passa comunque dal validatore.
 */
final readonly class ByokSiteWriter implements SiteWriter
{
    public function __construct(private TextGeneration $ai) {}

    public function write(WriterRequest $request): array
    {
        $spec = self::extract($this->ai->complete('site', SitePrompt::system(), SitePrompt::user($request)));
        if ($spec === null) {
            throw new RuntimeException('La risposta del fornitore non era una specifica del sito.');
        }

        return $spec;
    }

    /**
     * L'oggetto JSON della risposta, anche se il fornitore ha scritto una frase prima o dopo o l'ha messo in un blocco di codice.
     *
     * @return array<string, mixed>|null
     */
    public static function extract(string $raw): ?array
    {
        $raw = trim($raw);
        $candidates = [$raw];
        if (preg_match('/```[a-zA-Z]*\s*(\{.*\})\s*```/s', $raw, $m) === 1) {
            $candidates[] = $m[1];
        }
        $first = strpos($raw, '{');
        $last = strrpos($raw, '}');
        if ($first !== false && $last !== false && $last > $first) {
            $candidates[] = substr($raw, $first, $last - $first + 1);
        }
        foreach ($candidates as $candidate) {
            $spec = json_decode($candidate, true);
            if (is_array($spec) && ! array_is_list($spec)) {
                /** @var array<string, mixed> $spec */
                return $spec;
            }
        }

        return null;
    }
}
