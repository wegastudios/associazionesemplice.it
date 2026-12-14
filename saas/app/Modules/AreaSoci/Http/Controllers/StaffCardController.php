<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CardDesign;
use App\Modules\AreaSoci\Services\CardPdf;
use App\Modules\AreaSoci\Services\MemberCardLink;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Documenti\Contracts\QrCode;
use App\Modules\Soci\Contracts\MemberProfiles;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** Gestionale: la segreteria vede la tessera e il codice QR di un socio, scarica il PDF e rigenera il codice. */
final readonly class StaffCardController
{
    public function __construct(
        private MemberProfiles $profiles,
        private OrgContext $context,
        private DatabaseManager $db,
        private CardPdf $pdf,
        private CardDesign $design,
        private AuditLog $audit,
    ) {}

    public function show(string $person): JsonResponse
    {
        $card = $this->card($person);

        return response()->json([
            'active' => $card['active'] && ! $card['suspended'] && ! $card['left'],
            'valid_to' => $card['valid_to'],
            'qr' => QrCode::svg(MemberCardLink::verify($this->org()['slug'], $card['id'], $card['qr_version']), 4, 'Codice QR della tessera'),
        ]);
    }

    public function pdf(string $person): Response
    {
        $card = $this->card($person);
        $org = $this->org();

        $color = $this->design->color();

        return response($this->pdf->render($org['name'], $card, MemberCardLink::verify($org['slug'], $card['id'], $card['qr_version']), $color,
            $this->design->jpeg('logo', $color), $this->design->jpeg('background', '#ffffff', CardPdf::BACKGROUND_RATIO)), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="tessera.pdf"',
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
    }

    public function regenerate(string $person): JsonResponse
    {
        $card = $this->card($person);
        $this->profiles->regenerateCardCode($card['id']);
        $this->audit->record('member.card_code_regenerated', 'app.people', $card['id'], ['by' => 'staff']);

        return response()->json(['done' => true]);
    }

    /** @return array<string, mixed>&array{id: string, first_name: string, last_name: string, type_label: string, card_number: string|null, year: string, valid_to: string|null, qr_version: int, active: bool, suspended: bool, left: bool} */
    private function card(string $person): array
    {
        $card = $this->profiles->card($person);
        abort_if($card === null || ! $card['member'], 404);

        return $card;
    }

    /** @return array{slug: string, name: string} */
    private function org(): array
    {
        $org = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id);
        $slug = (clone $org)->value('slug');
        $name = $org->value('name');

        return ['slug' => is_string($slug) ? $slug : '', 'name' => is_string($name) ? $name : ''];
    }
}
