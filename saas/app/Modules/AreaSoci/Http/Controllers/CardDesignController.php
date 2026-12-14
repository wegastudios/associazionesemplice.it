<?php

declare(strict_types=1);

namespace App\Modules\AreaSoci\Http\Controllers;

use App\Modules\AreaSoci\Services\CardDesign;
use App\Modules\AreaSoci\Services\CardPdf;
use App\Modules\Audit\Contracts\AuditLog;
use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Contracts\OrgContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as Page;
use InvalidArgumentException;

/** Gestionale: colore, logo e sfondo della tessera, con un'anteprima in PDF. */
final readonly class CardDesignController
{
    public function __construct(
        private CardDesign $design,
        private CardPdf $pdf,
        private AuditLog $audit,
        private OrgContext $context,
        private DatabaseManager $db,
    ) {}

    public function edit(): Page
    {
        return Inertia::render('AreaSoci/AspettoTessera', [
            'color' => $this->design->color(),
            'hasLogo' => $this->design->has('logo'),
            'hasBackground' => $this->design->has('background'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'color' => ['required', 'regex:/^#[0-9a-f]{6}$/i'],
            'logo' => ['nullable', 'file', 'max:4096'],
            'background' => ['nullable', 'file', 'max:4096'],
            'remove_logo' => ['nullable', 'boolean'],
            'remove_background' => ['nullable', 'boolean'],
        ]));
        $this->design->setColor(Input::string($data, 'color'));
        foreach (['logo', 'background'] as $kind) {
            if (Input::bool($data, 'remove_'.$kind, false)) {
                $this->design->remove($kind);
            }
            $file = $request->file($kind);
            if ($file instanceof UploadedFile) {
                try {
                    $this->design->store($kind, (string) $file->get());
                } catch (InvalidArgumentException $e) {
                    throw ValidationException::withMessages([$kind => $e->getMessage()]);
                }
            }
        }
        $this->audit->record('member.card_design_updated', 'core.orgs', $this->context->require()->id);

        return back()->with('status', 'Aspetto della tessera salvato.');
    }

    public function preview(): Response
    {
        $name = $this->db->connection('pgsql')->table('core.orgs')->where('id', $this->context->require()->id)->value('name');
        $color = $this->design->color();
        $card = ['first_name' => 'Maria', 'last_name' => 'Rossi (esempio)', 'type_label' => 'Socio ordinario', 'card_number' => '123', 'year' => now()->format('Y'), 'valid_to' => null];
        $pdf = $this->pdf->render(is_string($name) ? $name : '', $card, 'https://associazionesemplice.it', $color,
            $this->design->jpeg('logo', $color), $this->design->jpeg('background', '#ffffff', CardPdf::BACKGROUND_RATIO));

        return response($pdf, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="anteprima-tessera.pdf"', 'Cache-Control' => 'private, no-store']);
    }
}
