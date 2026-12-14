<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\DonationCampaigns;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/** Gestionale: le raccolte di donazioni e il collegamento da condividere di ognuna. */
final readonly class DonationCampaignsController
{
    public function __construct(
        private DonationCampaigns $campaigns,
        private OrgContext $context,
        private DatabaseManager $db,
        private AuditLog $audit,
    ) {}

    public function index(): Response
    {
        $slug = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->value('slug');
        $base = url('/dona/'.(is_string($slug) ? $slug : ''));

        return Inertia::render('AreaSoci/Raccolte', [
            'campaigns' => array_values(array_map(static fn (array $c): array => [
                ...$c, 'amounts' => implode('; ', array_map(static fn (int $cents): string => str_replace(',00', '', number_format($cents / 100, 2, ',', '')), $c['amounts'])),
                'link' => $base.'?raccolta='.$c['id'],
            ], $this->campaigns->all())),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'name' => ['nullable', 'string', 'max:80'],
            'purpose' => ['nullable', 'string', 'max:120'],
            'amounts' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:400'],
            'active' => ['required', 'boolean'],
        ]));
        $id = Input::raw($data, 'id');
        try {
            $saved = $this->campaigns->save(is_numeric($id) ? (int) $id : null, (string) Input::optionalString($data, 'name'), (string) Input::optionalString($data, 'purpose'),
                (string) Input::optionalString($data, 'amounts'), (string) Input::optionalString($data, 'note'), Input::bool($data, 'active', false));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        }
        $this->audit->record('donation.campaign_saved', 'core.orgs', $this->context->require()->id, ['campaign' => $saved]);

        return back()->with('status', 'Raccolta salvata.');
    }

    public function destroy(int $campaign): RedirectResponse
    {
        $this->campaigns->delete($campaign);
        $this->audit->record('donation.campaign_deleted', 'core.orgs', $this->context->require()->id, ['campaign' => $campaign]);

        return back()->with('status', 'Raccolta eliminata.');
    }
}
