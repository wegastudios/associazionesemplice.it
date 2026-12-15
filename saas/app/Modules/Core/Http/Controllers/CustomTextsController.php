<?php

declare(strict_types=1);

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Contracts\Input;
use App\Modules\Core\Texts\Terms;
use App\Modules\Core\Texts\TextEditor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as Page;
use InvalidArgumentException;

/**
 * Pagina «Testi personalizzati» (dal plugin, TextsPage): tipo di ente e termini, elenco dei testi, file da esportare e
 * importare, ripristino. Le rotte stanno dietro `addon:custom_texts` e `can:org.settings`.
 */
final readonly class CustomTextsController
{
    /** Le frasi dell'anteprima, come nel plugin. */
    private const SAMPLES = [
        'Il socio ha rinnovato la tessera dell\'associazione.',
        'Ai soci e ai nuovi soci arriva un avviso dall\'associazione.',
        'Benvenuto, nuovo socio! Nell\'associazione tutti i soci hanno gli stessi diritti.',
    ];

    public function __construct(private TextEditor $editor) {}

    public function index(): Page
    {
        $terms = $this->editor->terms();

        return Inertia::render('TestiPersonalizzati', [
            'terms' => ['entity' => $terms->entity, 'member' => $terms->member,
                'entities' => array_map(static fn (array $l): array => ['name' => $l[0] ?? '', 'gender' => $l[1] ?? 'f'], Terms::parseLines($terms->customEntities, 2)),
                'members' => array_map(static fn (array $l): array => ['one' => $l[0] ?? '', 'many' => $l[1] ?? '', 'gender' => $l[2] ?? 'm'], Terms::parseLines($terms->customMembers, 3))],
            'entityTypes' => self::entityTypes(),
            'memberTerms' => self::memberTerms(),
            'presets' => Terms::PRESETS,
            'preview' => array_map($terms->apply(...), self::SAMPLES),
            'texts' => $this->editor->rows(),
            'maxLength' => TextEditor::MAX_LENGTH,
            'maxAdded' => TextEditor::MAX_ADDED,
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'texts' => ['required', 'array', 'max:500'], 'texts.*.key' => ['required', 'string', 'max:80'], 'texts.*.text' => ['nullable', 'string', 'max:2000'],
        ]));
        $texts = [];
        foreach (Input::rows($data, 'texts') as $row) {
            $texts[Input::string($row, 'key')] = Input::optionalString($row, 'text') ?? '';
        }
        $done = $this->attempt('texts', fn (): array => $this->editor->save($texts));

        return back()->with('status', self::summary($done['set'], $done['removed']));
    }

    public function terms(Request $request): RedirectResponse
    {
        $data = Input::of($request->validate([
            'entity' => ['required', 'string', 'max:40'], 'member' => ['required', 'string', 'max:40'],
            'entities' => ['sometimes', 'array', 'max:'.TextEditor::MAX_ADDED], 'entities.*.name' => ['required', 'string', 'max:40'], 'entities.*.gender' => ['required', 'in:f,m'],
            'members' => ['sometimes', 'array', 'max:'.TextEditor::MAX_ADDED], 'members.*.one' => ['required', 'string', 'max:40'], 'members.*.many' => ['required', 'string', 'max:40'], 'members.*.gender' => ['required', 'in:f,m'],
        ], ['entities.*.name.required' => 'Scrivi il nome di ogni tipo di ente aggiunto.', 'members.*.one.required' => 'Scrivi il singolare di ogni termine aggiunto.', 'members.*.many.required' => 'Scrivi il plurale di ogni termine aggiunto.']));
        $entities = array_map(static fn (array $r): array => ['name' => Input::string($r, 'name'), 'gender' => Input::string($r, 'gender')], Input::rows($data, 'entities'));
        $members = array_map(static fn (array $r): array => ['one' => Input::string($r, 'one'), 'many' => Input::string($r, 'many'), 'gender' => Input::string($r, 'gender')], Input::rows($data, 'members'));
        try {
            $this->editor->saveTerms(mb_strtolower(Input::string($data, 'entity')), mb_strtolower(Input::string($data, 'member')), $entities, $members);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['terms' => $e->getMessage()]);
        }

        return back()->with('status', 'Tipo di ente e termini salvati.');
    }

    public function export(Request $request): Response
    {
        return response($this->editor->csv($request->query('solo') === 'personalizzati'), 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="testi-personalizzati-'.now('Europe/Rome')->format('Y-m-d').'.csv"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function import(Request $request): RedirectResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:1024', 'extensions:csv,xlsx']],
            ['file.required' => 'Scegli il file.', 'file.max' => 'Il file può pesare al massimo 1 MB.', 'file.extensions' => 'Il file deve essere CSV o Excel (.xlsx).']);
        $file = $request->file('file');
        if (! $file instanceof UploadedFile) {
            throw ValidationException::withMessages(['file' => 'Scegli il file.']);
        }
        $done = $this->attempt('file', fn (): array => $this->editor->import($file->getPathname(), $file->getClientOriginalName()));

        return back()->with('status', self::summary($done['set'], $done['removed']).($done['ignored'] > 0 ? ' Righe saltate: '.$done['ignored'].' (testo non in elenco, segnaposto mancanti o testo non semplice).' : ''));
    }

    public function reset(): RedirectResponse
    {
        $count = $this->editor->reset();

        return back()->with('status', $count === 0 ? 'Non c\'erano testi personalizzati.' : 'Testi di partenza ripristinati: '.$count.'.');
    }

    /**
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    private function attempt(string $field, callable $action): mixed
    {
        try {
            return $action();
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages([$field => $e->getMessage()]);
        }
    }

    private static function summary(int $set, int $removed): string
    {
        return $set === 0 && $removed === 0 ? 'Nessun testo da cambiare.' : 'Testi salvati: '.$set.($removed > 0 ? '; ripristinati: '.$removed : '').'.';
    }

    /** @return list<array{name: string, gender: string}> */
    private static function entityTypes(): array
    {
        return array_map(static fn (string $name, string $gender): array => ['name' => $name, 'gender' => $gender], array_keys(Terms::ENTITIES), array_values(Terms::ENTITIES));
    }

    /** @return list<array{one: string, many: string, gender: string}> */
    private static function memberTerms(): array
    {
        return array_map(static fn (string $one, array $t): array => ['one' => $one, 'many' => $t[0], 'gender' => $t[1]], array_keys(Terms::MEMBERS), array_values(Terms::MEMBERS));
    }
}
