<?php

declare(strict_types=1);

namespace App\Modules\VitaAssociativa\Contracts;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Vita associativa vista dall'area soci (add-on «association_life»): assemblee con delega online, votazioni e sondaggi,
 * convenzioni valide, documenti per i soci. Con l'add-on spento o non comprato `enabled()` è falso e chi chiama risponde 404.
 * Gli errori di regola (non hai diritto, votazione chiusa, delega non ammessa) sono InvalidArgumentException con un
 * messaggio da mostrare così com'è al socio.
 *
 * @phpstan-type MemberAssembly array{id: string, title: string, kind_label: string, first_call_at: string, second_call_at: string, place: string, agenda: string, status: string, status_label: string, eligible: bool, delegated_to: string|null, delegated_to_name: string|null, pending_delegate: string|null, received_from: list<string>, can_delegate: bool}
 * @phpstan-type MemberOption array{id: string, label: string, count: int, percent: int}
 * @phpstan-type MemberPoll array{id: string, title: string, question: string, kind_label: string, closes_at: string, multiple: bool, max_choices: int, secret: bool, status: string, voted: bool, can_vote: bool, options: list<MemberOption>, results: bool, voters: int}
 * @phpstan-type MemberConvention array{id: string, name: string, category: string, benefit: string, terms: string, valid_from: string, valid_to: string, address: string, phone: string, email: string, website: string, code: string, has_image: bool}
 * @phpstan-type MemberDocument array{id: string, title: string, category: string, doc_date: string, description: string, file_name: string, size: string}
 */
interface MemberLife
{
    public function enabled(): bool;

    /** @return list<MemberAssembly> le assemblee convocate o svolte da poco a cui il socio è chiamato */
    public function assemblies(string $personId): array;

    /**
     * Delega scritta libera: il socio digita il nome del delegato (mai un elenco di nomi). Con un solo socio avente diritto
     * che corrisponde esattamente (e la delega valida) si registra; altrimenti resta da verificare dalla segreteria.
     * La risposta è la stessa per ogni caso non riuscito, così non si scoprono nomi di altri soci.
     *
     * @return bool true: delega registrata; false: non trovato, la segreteria controlla
     *
     * @throws InvalidArgumentException
     */
    public function delegate(string $assemblyId, string $personId, string $delegateName): bool;

    /** @throws InvalidArgumentException */
    public function revokeDelegation(string $assemblyId, string $personId): void;

    /** @return list<MemberPoll> aperte e chiuse da poco, solo quelle a cui il socio ha diritto di partecipare */
    public function polls(string $personId): array;

    /**
     * @param  list<string>  $choices  gli id delle opzioni
     *
     * @throws InvalidArgumentException
     */
    public function vote(string $pollId, string $personId, array $choices): void;

    /** @return list<MemberConvention> */
    public function conventions(string $personId): array;

    /** @throws InvalidArgumentException */
    public function conventionLogo(string $conventionId, string $personId): StreamedResponse;

    /** @return list<MemberDocument> */
    public function documents(string $personId): array;

    /** @throws InvalidArgumentException */
    public function openDocument(string $documentId, string $personId): StreamedResponse;
}
