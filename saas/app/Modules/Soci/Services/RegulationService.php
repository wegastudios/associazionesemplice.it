<?php

declare(strict_types=1);

namespace App\Modules\Soci\Services;

use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Soci\Contracts\ConsentChannel;
use App\Modules\Soci\Contracts\ConsentSource;
use App\Modules\Soci\Contracts\Regulation;
use App\Modules\Soci\Http\Controllers\PublicApplicationController;
use App\Modules\Soci\Models\Person;
use Illuminate\Database\DatabaseManager;

/** Vedi Regulation. */
final readonly class RegulationService implements Regulation
{
    public const TEXT = 'soci.rules_text';

    public const VERSION = 'soci.rules_version';

    /** Da quando vale la versione in vigore: le accettazioni precedenti non bastano più. */
    public const SINCE = 'soci.rules_since';

    public const BLOCK = 'soci.rules_block';

    public function __construct(
        private OrgSettings $settings,
        private OrgContext $context,
        private DatabaseManager $db,
        private ConsentService $consents,
    ) {}

    public function pending(string $personId): ?array
    {
        $text = $this->text(self::TEXT);
        $url = $this->text(PublicApplicationController::RULES_URL);
        if ($text === '' && $url === '') {
            return null;
        }
        $person = Person::query()->find($personId);
        if ($person === null || ! $person->type->isMember() || $this->accepted($personId)) {
            return null;
        }

        return ['version' => $this->text(self::VERSION), 'text' => $text, 'url' => $url, 'blocks' => $this->settings->get(self::BLOCK) === true];
    }

    public function accept(string $personId, string $givenBy): void
    {
        if ($this->pending($personId) !== null) {
            $this->consents->record($personId, ConsentChannel::Rules, true, ConsentSource::Web, $givenBy);
        }
    }

    private function accepted(string $personId): bool
    {
        $query = $this->db->connection($this->context->require()->connection)->table('app.current_consents')
            ->where('person_id', $personId)->where('channel', ConsentChannel::Rules->value)->where('granted', true);
        $since = $this->text(self::SINCE);
        if ($since !== '') {
            $query->where('occurred_at', '>=', $since);
        }

        return $query->exists();
    }

    private function text(string $key): string
    {
        $v = $this->settings->get($key);

        return is_string($v) ? trim($v) : '';
    }
}
