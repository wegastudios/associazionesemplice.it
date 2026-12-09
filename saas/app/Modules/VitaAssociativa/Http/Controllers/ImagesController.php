<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Http\Controllers;

use App\Modules\VitaAssociativa\Models\Convention;
use App\Modules\VitaAssociativa\Models\InventoryItem;
use App\Modules\VitaAssociativa\Services\ConventionService;
use App\Modules\VitaAssociativa\Services\ImageStore;
use App\Modules\VitaAssociativa\Services\InventoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Foto dei beni e logo delle convenzioni: carica, togli, apri (solo con i permessi della voce). */
final readonly class ImagesController
{
    public function __construct(private ImageStore $images, private InventoryService $inventory, private ConventionService $conventions) {}

    public function setItem(Request $request, string $item): RedirectResponse
    {
        return $this->set($this->item($item), $request, 'Foto salvata.');
    }

    public function removeItem(string $item): RedirectResponse
    {
        $this->images->remove($this->item($item));

        return back()->with('status', 'Foto tolta.');
    }

    public function openItem(string $item): StreamedResponse
    {
        return $this->open($this->item($item));
    }

    public function setConvention(Request $request, string $convention): RedirectResponse
    {
        return $this->set($this->convention($convention), $request, 'Logo salvato.');
    }

    public function removeConvention(string $convention): RedirectResponse
    {
        $this->images->remove($this->convention($convention));

        return back()->with('status', 'Logo tolto.');
    }

    public function openConvention(string $convention): StreamedResponse
    {
        return $this->open($this->convention($convention));
    }

    private function set(InventoryItem|Convention $row, Request $request, string $done): RedirectResponse
    {
        $file = $request->file('image');
        try {
            if (! $file instanceof UploadedFile) {
                throw new InvalidArgumentException('Scegli un\'immagine.');
            }
            $this->images->replace($row, $file);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['form' => $e->getMessage()]);
        }

        return back()->with('status', $done);
    }

    private function open(InventoryItem|Convention $row): StreamedResponse
    {
        try {
            return $this->images->open($row);
        } catch (InvalidArgumentException) {
            abort(404);
        }
    }

    private function item(string $id): InventoryItem
    {
        return $this->inventory->find($id) ?? abort(404);
    }

    private function convention(string $id): Convention
    {
        return $this->conventions->find($id) ?? abort(404);
    }
}
