<?php

declare(strict_types=1);

use App\Modules\VitaAssociativa\Rules\AssemblyRules;

// Casi portati da BlockDRulesTest del plugin (assemblee).

it('calcola il numero legale richiesto', function (): void {
    expect(AssemblyRules::required(100, 50))->toBe(51) // metà più uno
        ->and(AssemblyRules::required(101, 50))->toBe(51)
        ->and(AssemblyRules::required(6, 50))->toBe(4)
        ->and(AssemblyRules::required(100, 75))->toBe(75)
        ->and(AssemblyRules::required(10, 75))->toBe(8) // per eccesso
        ->and(AssemblyRules::required(100, 0))->toBe(0)
        ->and(AssemblyRules::required(0, 50))->toBe(0)
        ->and(AssemblyRules::required(100, 150))->toBe(100); // percentuale fuori misura
});

it('conta le deleghe dei presenti nel numero legale', function (): void {
    $q = AssemblyRules::quorum(10, 4, 1, 50);
    expect($q['counted'])->toBe(5)->and($q['required'])->toBe(6)->and($q['reached'])->toBeFalse()
        ->and(AssemblyRules::quorum(10, 4, 2, 50)['reached'])->toBeTrue()
        ->and(AssemblyRules::quorum(10, 0, 0, 0)['reached'])->toBeTrue(); // seconda convocazione senza minimo
});

it('parte dal numero legale giusto per tipo e convocazione', function (): void {
    expect(AssemblyRules::defaultQuorum(AssemblyRules::ORDINARY))->toBe([50, 0])
        ->and(AssemblyRules::defaultQuorum(AssemblyRules::EXTRAORDINARY))->toBe([75, 50])
        ->and(AssemblyRules::percentForCall(1, 50, 0))->toBe(50)
        ->and(AssemblyRules::percentForCall(2, 50, 0))->toBe(0);
});

it('limita le deleghe in base alla dimensione dell\'associazione', function (): void {
    expect(AssemblyRules::maxProxies(499))->toBe(3)->and(AssemblyRules::maxProxies(500))->toBe(5);
});

it('rifiuta le deleghe non valide', function (): void {
    $ok = static fn (int $a, int $b, bool $ea, bool $eb, array $of, array $givers, array $takers, int $max = 3): string => AssemblyRules::proxyRefusal($a, $b, $ea, $eb, $of, $givers, $takers, $max);
    expect($ok(1, 2, true, true, [], [], []))->toBe('')
        ->and($ok(1, 1, true, true, [], [], []))->not->toBe('') // sé stessi
        ->and($ok(1, 2, false, true, [], [], []))->not->toBe('')
        ->and($ok(1, 2, true, false, [], [], []))->not->toBe('')
        ->and($ok(1, 2, true, true, [], [], [1]))->not->toBe('') // chi riceve non delega
        ->and($ok(1, 2, true, true, [], [2], []))->not->toBe('') // il delegato ha già delegato
        ->and($ok(1, 2, true, true, [], [1], []))->not->toBe('') // doppia delega
        ->and($ok(1, 2, true, true, [3, 4, 5], [3, 4, 5], [2]))->not->toBe('') // già tre deleghe
        ->and($ok(1, 2, true, true, [3, 4], [3, 4], [2]))->toBe('');
});

it('dal lato soci non rivela com\'è messo l\'altro socio', function (): void {
    $m = static fn (int $a, int $b, bool $ea, bool $eb, array $of, array $givers, array $takers): string => AssemblyRules::proxyRefusal($a, $b, $ea, $eb, $of, $givers, $takers, 3, true);
    $s = static fn (int $a, int $b, bool $ea, bool $eb, array $of, array $givers, array $takers): string => AssemblyRules::proxyRefusal($a, $b, $ea, $eb, $of, $givers, $takers, 3);
    expect($m(1, 2, true, true, [], [], []))->toBe('');
    $cases = [
        [1, 2, true, false, [], [], []],
        [1, 2, true, true, [], [2], []],
        [1, 2, true, true, [3, 4, 5], [3, 4, 5], [2]],
    ];
    $seen = [];
    foreach ($cases as $c) {
        $seen[$m(...$c)] = true;
        expect($m(...$c))->not->toBe($s(...$c));
    }
    expect($seen)->toHaveCount(1)
        ->and($m(1, 1, true, true, [], [], []))->toBe($s(1, 1, true, true, [], [], []))
        ->and($m(1, 2, false, true, [], [], []))->toBe($s(1, 2, false, true, [], [], []));
});

it('consente solo i cambi di stato previsti', function (): void {
    expect(AssemblyRules::canMove(AssemblyRules::DRAFT, AssemblyRules::CONVENED))->toBeTrue()
        ->and(AssemblyRules::canMove(AssemblyRules::CONVENED, AssemblyRules::HELD))->toBeTrue()
        ->and(AssemblyRules::canMove(AssemblyRules::DRAFT, AssemblyRules::HELD))->toBeFalse()
        ->and(AssemblyRules::canMove(AssemblyRules::HELD, AssemblyRules::DRAFT))->toBeFalse()
        ->and(AssemblyRules::canMove(AssemblyRules::HELD, AssemblyRules::CANCELLED))->toBeFalse();
});

it('controlla preavviso e convocazioni', function (): void {
    expect(AssemblyRules::noticeDays('2026-05-01', '2026-05-11'))->toBe(10)
        ->and(AssemblyRules::noticeWarning(7))->not->toBe('')
        ->and(AssemblyRules::noticeWarning(8))->toBe('')
        ->and(AssemblyRules::checkCalls('2026-05-01 10:00:00', ''))->toBeNull()
        ->and(AssemblyRules::checkCalls('2026-05-01 10:00:00', '2026-05-02 10:00:00'))->toBeNull()
        ->and(AssemblyRules::checkCalls('2026-05-01 10:00:00', '2026-05-01 09:00:00'))->not->toBeNull();
});

it('scrive la riga di riepilogo del verbale', function (): void {
    expect(AssemblyRules::summaryLine(10, 3, 0, AssemblyRules::quorum(10, 3, 0, 50), 1))->toContain('non raggiunge')
        ->and(AssemblyRules::summaryLine(10, 6, 0, AssemblyRules::quorum(10, 6, 0, 50), 2))->toContain('validamente costituita');
});
