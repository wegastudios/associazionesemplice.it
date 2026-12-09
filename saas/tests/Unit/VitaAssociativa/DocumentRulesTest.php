<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Rules\DocumentRules;

it('la lettura dipende da visibilità e ruolo', function (): void {
    expect(DocumentRules::canRead('staff', true, false))->toBeTrue()
        ->and(DocumentRules::canRead('staff', false, true))->toBeFalse()
        ->and(DocumentRules::canRead('members', false, true))->toBeTrue()
        ->and(DocumentRules::canRead('members', false, false))->toBeFalse()
        ->and(DocumentRules::canRead('public', false, false))->toBeTrue()
        ->and(DocumentRules::isVisibility('altro'))->toBeFalse();
});

it('accetta solo file di tipo reale coerente con l\'estensione e la firma', function (): void {
    expect(DocumentRules::check('statuto.pdf', 1000, 'application/pdf'))->toBeNull()
        ->and(DocumentRules::check('statuto.pdf', 0, 'application/pdf'))->toContain('vuoto')
        ->and(DocumentRules::check('statuto.pdf', DocumentRules::MAX_BYTES + 1, 'application/pdf'))->toContain('10 MB')
        ->and(DocumentRules::check('virus.exe', 100, 'application/x-dosexec'))->toContain('non è ammesso')
        ->and(DocumentRules::check('finto.pdf', 100, 'text/html'))->toContain('non è ammesso')
        ->and(DocumentRules::check('modulo.docx', 100, 'application/zip', "PK\x03\x04abcd"))->toBeNull()
        ->and(DocumentRules::check('modulo.docx', 100, 'application/zip', 'MZ......'))->toContain('non è ammesso');
});

it('i nomi dei file sono ripuliti', function (): void {
    expect(DocumentRules::displayName('../../a<b>.pdf'))->toBe('ab.pdf')
        ->and(DocumentRules::displayName(''))->toBe('documento')
        ->and(DocumentRules::downloadName('Statuto 2026/bis!', 'x.PDF'))->toBe('Statuto 2026bis.pdf')
        ->and(DocumentRules::isInline('pdf'))->toBeTrue()
        ->and(DocumentRules::isInline('docx'))->toBeFalse()
        ->and(DocumentRules::formatSize(2097152))->toBe('2,0 MB');
});
