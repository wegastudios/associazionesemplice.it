<?php

declare(strict_types=1);

use App\Modules\Contabilita\Models\Account;
use App\Modules\Core\Contracts\OrgSettings;
use App\Modules\Core\Contracts\ReminderKinds;
use App\Modules\Portale\Contracts\Entitlements;
use App\Modules\Portale\Contracts\OrgEntitlements;
use App\Modules\Soci\Contracts\MemberType;
use App\Modules\Soci\Contracts\VotingMembers;
use App\Modules\Soci\Models\Person;
use App\Modules\Soci\Services\MembershipService;
use App\Modules\VitaAssociativa\Services\AssemblyCallMail;
use App\Modules\VitaAssociativa\Services\ConventionService;
use App\Modules\VitaAssociativa\Services\InventoryService;
use App\Modules\VitaAssociativa\Services\LifeNotices;
use App\Modules\VitaAssociativa\Services\PollService;
use Illuminate\Support\Facades\Notification;

// Avvisi ai soci: votazione aperta/in chiusura, prestito scaduto, nuova convenzione. Dati inventati.

/** Votanti scelti dal test. */
final class NoticeVoters implements VotingMembers
{
    /** @param  list<string>  $ids */
    public function __construct(public array $ids = []) {}

    public function ids(?string $date = null): array
    {
        return $this->ids;
    }

    public function isVoter(string $personId, ?string $date = null): bool
    {
        return in_array($personId, $this->ids, true);
    }
}

beforeEach(function (): void {
    Notification::fake();
    config(['saas.association_life.enabled' => true]);
    app()->instance(Entitlements::class, new class implements Entitlements
    {
        public function for(string $orgId): OrgEntitlements
        {
            return new OrgEntitlements(1, 'active', null, null, 150, 3, 5, ['association_life' => []], null, null, 'media');
        }
    });
    $this->org = $this->createOrg('Circolo Alfa');
});

it('avvisa chi non ha votato, una sola volta, e solo con la spunta e l\'add-on', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'type' => MemberType::Ordinary]);
        $bruno = Person::create(['first_name' => 'Bruno', 'last_name' => 'Neri', 'email' => 'bruno@example.com', 'type' => MemberType::Ordinary]);
        app()->instance(VotingMembers::class, new NoticeVoters([$anna->id, $bruno->id]));
        $poll = app(PollService::class)->save(null, ['kind' => 'vote', 'title' => 'Quota', 'question' => 'Aumentare?', 'opens_at' => now('Europe/Rome')->subHour()->format('Y-m-d\TH:i'),
            'closes_at' => now('Europe/Rome')->addHours(30)->format('Y-m-d\TH:i'), 'options' => "Sì\nNo", 'notify' => true]);
        $notices = app(LifeNotices::class);

        expect($notices->enabled())->toBeFalse(); // la spunta dei promemoria dell'ente è spenta
        app(OrgSettings::class)->set(LifeNotices::ENABLED, true);
        expect($notices->enabled())->toBeTrue();

        app(PollService::class)->vote($poll->id, $anna->id, [app(PollService::class)->options($poll->id)[0]['id']]);
        expect($notices->run(false))->toBe(['poll_open' => 1, 'poll_closing' => 1, 'loan_late' => 0]); // prova senza invio
        Notification::assertNothingSent();
        expect($notices->run())->toBe(['poll_open' => 1, 'poll_closing' => 1, 'loan_late' => 0]);
        Notification::assertSentOnDemandTimes(AssemblyCallMail::class, 2); // solo Bruno: apertura e chiusura
        expect($notices->run())->toBe(['poll_open' => 0, 'poll_closing' => 0, 'loan_late' => 0]); // mai due volte
    });
});

it('ricorda il prestito scaduto e avvisa della nuova convenzione una volta sola', function (): void {
    $this->orgContext()->run($this->org->id, function (): void {
        $anna = Person::create(['first_name' => 'Anna', 'last_name' => 'Verdi', 'email' => 'anna@example.com', 'type' => MemberType::Ordinary]);
        app()->instance(VotingMembers::class, new NoticeVoters([$anna->id]));
        app(MembershipService::class)->renewWithPayment($anna->id, Account::query()->sole()->id, 3000);
        app(OrgSettings::class)->set(LifeNotices::ENABLED, true);
        $inv = app(InventoryService::class);
        $item = $inv->saveItem(null, ['name' => 'Gazebo', 'code' => 'G-1', 'category' => 'Eventi', 'quantity' => 1, 'value' => '10', 'state' => 'good', 'location' => '', 'notes' => '']);
        $inv->lend($item->id, $anna->id, 1, now('Europe/Rome')->subDays(10)->toDateString(), now('Europe/Rome')->subDays(3)->toDateString());

        app(OrgSettings::class)->set(ReminderKinds::key(ReminderKinds::LOANS), false);
        expect(app(LifeNotices::class)->run()['loan_late'])->toBe(0);
        app(OrgSettings::class)->set(ReminderKinds::key(ReminderKinds::LOANS), true);
        expect(app(LifeNotices::class)->run()['loan_late'])->toBe(1)
            ->and(app(LifeNotices::class)->run()['loan_late'])->toBe(0);
        Notification::assertSentOnDemandTimes(AssemblyCallMail::class, 1);

        $c = app(ConventionService::class)->save(null, ['name' => 'Bar Centrale', 'benefit' => 'Sconto del 10%', 'audience' => 'all']);
        expect(app(LifeNotices::class)->announceConvention($c->id))->toBe(1)
            ->and(fn () => app(LifeNotices::class)->announceConvention($c->id))->toThrow(InvalidArgumentException::class, 'già stati avvisati');
    });
});
