<?php

declare(strict_types=1);

namespace App\Modules\Sito\Consent;

/**
 * Un servizio del catalogo chiuso (modello fisso): cosa fa, chi lo fornisce, quali host contatta, quali valori servono.
 * Non c'è codice libero: gli host qui elencati sono gli unici che la politica di sicurezza del sito apre per il servizio.
 */
final readonly class ConsentService
{
    /**
     * @param  list<string>  $hosts  host fissi che il servizio contatta (solo nome host, https)
     * @param  list<ServiceParam>  $params
     * @param  string|null  $hostParam  chiave del valore che contiene un host in più (servizio in hosting proprio dell'ente)
     */
    public function __construct(
        public string $code,
        public string $name,
        public string $vendor,
        public ServiceCategory $category,
        public string $purpose,
        public string $cookies,
        public string $privacyUrl,
        public bool $outsideEu,
        public array $hosts,
        public array $params,
        public ?string $hostParam = null,
    ) {}

    /**
     * Controlla i valori inseriti: restituisce i valori ripuliti (solo le chiavi note, con i predefiniti) o l'elenco degli errori.
     *
     * @param  array<array-key, mixed>  $values
     * @return array{values: array<string, string>, errors: array<string, string>}
     */
    public function check(array $values): array
    {
        $clean = [];
        $errors = [];
        foreach ($this->params as $param) {
            $raw = $values[$param->key] ?? null;
            $value = is_string($raw) ? trim($raw) : '';
            if ($value === '' && $param->default !== null) {
                $value = $param->default;
            }
            if ($value === '') {
                $errors[$param->key] = $param->label.': campo obbligatorio.';
            } elseif (! $param->accepts($value)) {
                $errors[$param->key] = $param->label.': valore non valido.';
            } else {
                $clean[$param->key] = $value;
            }
        }

        return ['values' => $clean, 'errors' => $errors];
    }

    /**
     * Gli host che la politica di sicurezza deve aprire per questo servizio con questi valori.
     *
     * @param  array<string, string>  $values  già controllati con check()
     * @return list<string>
     */
    public function hostsFor(array $values): array
    {
        $hosts = $this->hosts;
        if ($this->hostParam !== null && isset($values[$this->hostParam])) {
            $hosts[] = strtolower($values[$this->hostParam]);
        }

        return array_values(array_unique($hosts));
    }
}
