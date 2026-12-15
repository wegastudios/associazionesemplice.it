<?php

declare(strict_types=1);

use App\Modules\AreaSoci\Mail\LoginLink;
use App\Modules\Attivita\Services\GroupBookingNotification;
use App\Modules\Core\Contracts\OrgContext;
use App\Modules\Core\Contracts\OrgRole;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\OrgTexts;
use App\Modules\Core\Texts\TermChoice;
use App\Modules\Core\Texts\TextCatalog;
use App\Modules\Core\Texts\TextEditor;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Models\Person;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

// Testi personalizzati (dal plugin, TextsEngine e Terms). Dati inventati.

beforeEach(function (): void {
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['member_area' => []], null);
        }
    });
    $this->org = $this->createOrg('Circolo Parole');
    $this->owner = $this->createUser('titolare@example.com', twoFactor: true);
    $this->addOperator($this->org, $this->owner, OrgRole::Owner);
});

/** Testi e termini salvati come farebbe la pagina. */
function saveTexts(object $org, array $texts, string $entity = 'associazione', string $member = 'socio'): void
{
    app(OrgContext::class)->run($org->id, function () use ($texts, $entity, $member): void {
        $editor = app(TextEditor::class);
        $editor->saveTerms($entity, $member, [], []);
        $editor->save($texts);
    });
    app(OrgTexts::class)->flush();
}

function memberPage(object $org): string
{
    return 'http://'.$org->slug.'.associazionesemplice.it/area/accesso';
}

/** Il testo dell'email di accesso, come parte. */
function loginText(LoginLink $m): string
{
    return view('mail.area-soci-accesso', [...get_object_vars($m), ...$m->content()->with])->render();
}

it('spento: pagina assente e ogni testo identico, anche con testi e termini già salvati', function (): void {
    saveTexts($this->org, ['web.accesso.titolo' => 'Benvenuto nel circolo'], 'comitato', 'socia');

    $this->actingAs($this->owner)->get('/gestionale/testi')->assertNotFound();
    $this->actingAs($this->owner)->put('/gestionale/testi', ['texts' => [['key' => 'web.accesso.titolo', 'text' => 'Altro']]])->assertNotFound();
    $this->get(memberPage($this->org))->assertOk()->assertInertia(fn (Assert $page) => $page->where('testi', null));
    $this->orgContext()->run($this->org->id, function (): void {
        $texts = app(OrgTexts::class);
        foreach (TextCatalog::all() as $e) {
            expect($texts->text($e['text']))->toBe($e['text']);
        }
        $mail = new LoginLink('Circolo Parole', 'https://example.org/l', '123456', 15);
        expect($mail->envelope()->subject)->toBe('Circolo Parole · Il tuo accesso all\'area soci');
        expect(loginText($mail))->toContain('per entrare nell\'area soci di Circolo Parole apri questo link:')
            ->toContain('oppure scrivi il codice 123456 nella pagina di accesso.')
            ->toContain('Link e codice valgono 15 minuti e si usano una volta sola. Se non l\'hai chiesto tu, ignora questa email.');
    });
});

it('acceso: termini e testi valgono nell\'area soci e nelle email', function (): void {
    config(['saas.custom_texts.enabled' => true]);
    saveTexts($this->org, [
        'web.accesso.titolo' => 'Benvenuta nel nostro spazio',
        'email.accesso.oggetto' => 'Ecco come entrare',
        'email.accesso.codice' => 'Il tuo codice è {codice}.',
    ], 'comitato', 'socia');

    $this->get(memberPage($this->org))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('testi', fn ($t): bool => collect($t)->get('Entra nell\'area soci') === 'Benvenuta nel nostro spazio'
            && collect($t)->get('Altri soci') === 'Altre socie'
            && collect($t)->get('Non fai più parte dell\'associazione.') === 'Non fai più parte del comitato.'
            && ! collect($t)->has('Esci')
            // Solo i testi delle pagine: quelli delle email non arrivano al browser.
            && ! collect($t)->has('Il tuo accesso all\'area soci')));

    $this->orgContext()->run($this->org->id, fn () => Person::create(['first_name' => 'Maria', 'last_name' => 'Prova', 'email' => 'maria@example.com', 'card_number' => '1']));
    Mail::fake();
    $this->post('http://'.$this->org->slug.'.associazionesemplice.it/area/accesso', ['email' => 'maria@example.com'])
        ->assertSessionHas('member_login_message', fn (string $m): bool => str_starts_with($m, 'Se l\'indirizzo è di una socia,'));
    Mail::assertSent(LoginLink::class, function (LoginLink $m): bool {
        // L'email si legge fuori dal contesto dell'associazione, come quando parte dalla coda: le frasi sono già sue.
        expect($m->envelope()->subject)->toBe('Circolo Parole · Ecco come entrare');
        expect(loginText($m))->toContain('Il tuo codice è '.$m->code.'.')->toContain('per entrare nell\'area socie di Circolo Parole apri questo link:');

        return true;
    });
});

it('mette i valori dopo il testo: nomi e titoli non si toccano', function (): void {
    config(['saas.custom_texts.enabled' => true]);
    saveTexts($this->org, ['email.per_te.testo' => '{chi} ti ha segnato a «{attivita}» del {quando}'], 'comitato', 'iscritto');

    $this->orgContext()->run($this->org->id, function (): void {
        expect(OrgTexts::say('{chi} ha prenotato per te «{attivita}» del {quando}.', ['chi' => 'Socio {quando}', 'attivita' => 'Festa dei soci', 'quando' => '01/02/2027']))
            ->toBe('Socio {quando} ti ha segnato a «Festa dei soci» del 01/02/2027');
        // Un testo fuori dal catalogo resta com'è, anche se parla di soci.
        expect(OrgTexts::say('Il socio dichiara di aver letto il regolamento dell\'associazione.'))->toBe('Il socio dichiara di aver letto il regolamento dell\'associazione.');

        Notification::fake();
        $mail = (new GroupBookingNotification('Prova', 'Ciao Maria,', ['riga'], 'https://example.org/area', 'Circolo dei Soci'))->toMail(new stdClass);
        expect($mail->salutation)->toBe('A presto, Circolo dei Soci')->and($mail->actionText)->toBe('Apri l\'area iscritti');
    });
});

it('salva, ripristina e scrive nel registro solo le chiavi', function (): void {
    config(['saas.custom_texts.enabled' => true]);
    $save = fn (array $texts) => $this->actingAs($this->owner)->put('/gestionale/testi', ['texts' => $texts]);

    $save([['key' => 'web.comuni.tessera', 'text' => '  La mia   carta '], ['key' => 'web.comuni.quote', 'text' => '']])->assertSessionHas('status', 'Testi salvati: 1.');
    $this->actingAs($this->owner)->get('/gestionale/testi')->assertOk()->assertInertia(fn (Assert $page) => $page->component('TestiPersonalizzati')
        ->where('terms.entity', 'associazione')
        ->where('texts', fn ($rows): bool => collect($rows)->firstWhere('key', 'web.comuni.tessera')['custom'] === 'La mia carta' && count($rows) === count(TextCatalog::all())));

    // Uguale al testo in vigore, o vuoto: la personalizzazione si toglie.
    $save([['key' => 'web.comuni.tessera', 'text' => 'Tessera']])->assertSessionHas('status', 'Testi salvati: 0; ripristinati: 1.');
    $save([['key' => 'web.comuni.tessera', 'text' => 'Carta'], ['key' => 'web.comuni.quote', 'text' => 'Contributi']]);
    $this->actingAs($this->owner)->delete('/gestionale/testi')->assertSessionHas('status', 'Testi di partenza ripristinati: 2.');
    $this->actingAs($this->owner)->put('/gestionale/testi/termini', ['entity' => 'museo', 'member' => 'tesserata', 'entities' => [['name' => 'Museo', 'gender' => 'm']], 'members' => [['one' => 'Tesserata', 'many' => 'tesserate', 'gender' => 'f']]])
        ->assertSessionHasNoErrors();

    $this->orgContext()->run($this->org->id, function (): void {
        expect(DB::table('app.custom_texts')->count())->toBe(0)
            ->and(app(OrgSettings::class)->get(TermChoice::CUSTOM_MEMBERS))->toBe('tesserata;tesserate;f')
            ->and(OrgTexts::say('Altri soci'))->toBe('Altre tesserate');
        $log = DB::table('audit.log')->where('action', 'like', 'custom_text.%')->get();
        expect($log->pluck('action')->countBy()->sortKeys()->all())->toBe(['custom_text.removed' => 1, 'custom_text.reset' => 1, 'custom_text.saved' => 2, 'custom_text.terms_saved' => 1])
            ->and(implode(' ', array_filter($log->pluck('details')->all(), is_string(...))))->toContain('web.comuni.tessera')->not->toContain('La mia carta')->not->toContain('tesserat');
    });
});

it('rifiuta HTML, segnaposto mancanti o inventati, testi troppo lunghi e chiavi fuori dal catalogo', function (string $key, string $text, string $message): void {
    config(['saas.custom_texts.enabled' => true]);
    $this->actingAs($this->owner)->put('/gestionale/testi', ['texts' => [['key' => $key, 'text' => $text]]])->assertSessionHasErrors('texts');
    expect(session('errors')->first('texts'))->toContain($message);
    $this->orgContext()->run($this->org->id, fn () => expect(DB::table('app.custom_texts')->count())->toBe(0));
})->with([
    'html' => ['web.comuni.tessera', 'Carta <b>mia</b>', 'Solo testo semplice'],
    'collegamento' => ['web.comuni.tessera', '[qui](https://example.org)', 'Solo testo semplice'],
    'segnaposto tolto' => ['email.accesso.codice', 'Scrivi il codice nella pagina.', 'Manca {codice}'],
    'segnaposto inventato' => ['email.accesso.codice', 'Codice {codice} {password}', 'non si può usare {password}'],
    'troppo lungo' => ['web.comuni.tessera', str_repeat('a', 601), '600 caratteri'],
    'solo segni' => ['web.comuni.tessera', '...', 'almeno una parola'],
    'fuori elenco' => ['web.informativa', 'Testo', 'non modificabile'],
]);

it('rende innocuo l\'HTML anche se finisce nella tabella per altre vie', function (): void {
    config(['saas.custom_texts.enabled' => true]);
    $this->orgContext()->run($this->org->id, function (): void {
        $row = fn (string $key, string $text): array => ['org_id' => $this->org->id, 'key' => $key, 'text' => $text];
        DB::table('app.custom_texts')->insert([
            $row('web.comuni.tessera', 'Carta <script>alert(1)</script>'),
            $row('email.accesso.oggetto', "Entra [qui](https://example.org)\nBcc: x@example.org"),
            $row('email.accesso.codice', 'Senza il dato'),
            $row('web.non_esiste', 'Altro'),
        ]);
        expect(OrgTexts::say('Tessera'))->toBe('Carta scriptalert(1)/script')
            ->and(OrgTexts::say('Il tuo accesso all\'area soci'))->toBe('Entra qui(https://example.org) Bcc: x@example.org')
            // Senza il segnaposto il codice andrebbe perso: vale il testo di partenza.
            ->and(OrgTexts::say('oppure scrivi il codice {codice} nella pagina di accesso.', ['codice' => '123456']))->toBe('oppure scrivi il codice 123456 nella pagina di accesso.');
    });
});

it('esporta in CSV e riapplica il file, saltando le righe che non si possono usare', function (): void {
    config(['saas.custom_texts.enabled' => true]);
    saveTexts($this->org, ['web.comuni.tessera' => 'Carta', 'web.comuni.quote' => 'Contributi']);

    $csv = (string) $this->actingAs($this->owner)->get('/gestionale/testi/esporta?solo=personalizzati')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8')->getContent();
    expect($csv)->toContain('web.comuni.tessera')->toContain('Contributi')->not->toContain('web.comuni.esci');

    $changed = str_replace(['Contributi', ';Carta'], ['Versamenti', ';'], $csv)
        ."inventata;X;Testo che non c'è;;Nuovo\r\n"
        .";X;Esci;;Ciao <b>\r\n"
        .";X;Profilo;;Scheda\r\n";
    $this->actingAs($this->owner)->post('/gestionale/testi/importa', ['file' => UploadedFile::fake()->createWithContent('testi.csv', $changed)])
        ->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $s): bool => str_starts_with($s, 'Testi salvati: 2; ripristinati: 1. Righe saltate: 2'));
    $this->orgContext()->run($this->org->id, fn () => expect(app(OrgTexts::class)->custom())->toEqualCanonicalizing(['web.comuni.quote' => 'Versamenti', 'web.comuni.profilo' => 'Scheda']));

    $this->actingAs($this->owner)->post('/gestionale/testi/importa', ['file' => UploadedFile::fake()->createWithContent('altro.csv', "Nome;Cognome\r\nA;B\r\n")])->assertSessionHasErrors('file');

    $this->travel(2)->minutes(); // il limite di richieste al minuto è in comune con le pagine appena usate
    // I testi sono dati dell'associazione: stanno anche nell'esportazione completa.
    $files = zipContents(downloadFullExport($this->owner));
    expect($files['Dati per il programma/testi-personalizzati.csv'] ?? '')->toContain('Versamenti');
});

it('solo chi cambia le impostazioni entra nella pagina', function (): void {
    config(['saas.custom_texts.enabled' => true]);
    $operator = $this->createUser('segreteria@example.com', twoFactor: true);
    $this->addOperator($this->org, $operator, OrgRole::Operator);
    $this->actingAs($operator)->get('/gestionale/testi')->assertForbidden();
    $this->actingAs($operator)->put('/gestionale/testi', ['texts' => [['key' => 'web.comuni.tessera', 'text' => 'Carta']]])->assertForbidden();
    $this->actingAs($operator)->delete('/gestionale/testi')->assertForbidden();
});

it('i testi di un\'associazione non arrivano a un\'altra', function (): void {
    config(['saas.custom_texts.enabled' => true]);
    $other = $this->createOrg('Onlus Vicina');
    saveTexts($this->org, ['web.comuni.tessera' => 'Carta'], 'comitato', 'socia');

    expect($this->orgContext()->run($this->org->id, fn (): string => OrgTexts::say('Tessera')))->toBe('Carta')
        ->and($this->orgContext()->run($other->id, fn (): string => OrgTexts::say('Tessera').' '.OrgTexts::say('Altri soci')))->toBe('Tessera Altri soci')
        ->and($this->orgContext()->run($other->id, fn (): int => DB::table('app.custom_texts')->count()))->toBe(0)
        // Fuori da un'associazione valgono i testi di partenza.
        ->and(OrgTexts::say('Tessera'))->toBe('Tessera');
    $this->get(memberPage($other))->assertOk()->assertInertia(fn (Assert $page) => $page->where('testi', null));
});
