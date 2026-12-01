<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace\Tests;

use PHPUnit\Framework\TestCase;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryAccount;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryGroup;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryMember;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryRefusal;
use SchoolOs\ModuleApi\ExternalDirectory\NewAccount;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOs\ModuleTestkit\DirectoryConformance;
use SchoolOs\ModuleTestkit\FakeSettings;
use SchoolOsAdapter\GoogleWorkspace\GoogleDirectoryProvider;
use SchoolOsAdapter\GoogleWorkspace\Json;
use SchoolOsAdapter\GoogleWorkspace\GoogleWorkspaceModule;
use SchoolOsAdapter\GoogleWorkspace\Tests\Support\FakeGoogleDirectoryApi;

/**
 * The provider against the Directory API in memory: the shared invariants of the port, the scopes of the calls, the
 * organisation's boundary (another tenant's and a guest's accounts), the protected accounts, the mapping, and Google's
 * answers (limits, lost answers, refusals).
 */
final class GoogleDirectoryProviderTest extends TestCase
{
    private FakeGoogleDirectoryApi $google;

    protected function setUp(): void
    {
        // the fake organisation has one more domain than the installation names: an account there is outside it
        $this->google = new FakeGoogleDirectoryApi(['example.test', 'students.example.test', 'other.example.test']);
    }

    /** @param array<string,mixed> $settings */
    private function provider(array $settings = []): GoogleDirectoryProvider
    {
        return new GoogleDirectoryProvider($this->google, FakeSettings::of(new GoogleWorkspaceModule(), $settings + [
            'directory_api_url' => FakeGoogleDirectoryApi::BASE, 'groups_settings_api_url' => FakeGoogleDirectoryApi::SETTINGS,
            'directory_admin' => 'directory-admin@example.test', 'directory_domains' => ['example.test', 'students.example.test'],
        ]));
    }

    private function refusal(callable $call): string
    {
        try {
            $call();
        } catch (DirectoryRefusal $e) {
            return $e->reason;
        }
        return 'none';
    }

    private function failure(callable $call): Outcome
    {
        try {
            $call();
        } catch (OutboundFailure $e) {
            return $e->outcome;
        }
        $this->fail('no failure');
    }

    /** @param array<string,mixed> $fields */
    private function seeded(string $address, array $fields = []): DirectoryAccount
    {
        $user = $this->google->seedUser($address, 'Sample', 'Teacher', $fields);
        return new DirectoryAccount(Json::string($user['id']), $address);
    }

    public function testTheSharedInvariantsHold(): void
    {
        $this->assertSame([], DirectoryConformance::problems($this->provider(), GoogleDirectoryProvider::CAPABILITIES, 'example.test'));
        $this->assertSame([], DirectoryConformance::problems($this->provider(), GoogleDirectoryProvider::CAPABILITIES, 'students.example.test'));
    }

    public function testEachCallGoesOutInTheInstanceOfItsScopeAsTheAdministrator(): void
    {
        $provider = $this->provider();
        $made = $provider->create(new NewAccount('new.teacher@example.test', 'Sample', 'Teacher'), 'Sample-Password-1');
        $provider->account('new.teacher@example.test');
        $provider->suspend($made);
        $provider->resetPassword($made, 'Sample-Password-2');
        $group = $provider->createGroup(new DirectoryGroup('staff@example.test', 'Staff', ''));
        $provider->addMember($group, $made->address);
        $provider->members($group);
        $this->assertSame([
            'write POST users',
            'read GET users/new.teacher%40example.test',
            'write GET users/'.$made->id, 'write PUT users/'.$made->id,
            'credentials GET users/'.$made->id, 'credentials PUT users/'.$made->id,
            'write POST groups',
            'write GET groups/'.$group->id, 'write POST groups/'.$group->id.'/members',
            'read GET groups/'.$group->id.'/members',
        ], $this->google->trace());
        foreach ($this->google->calls as $call) {
            $this->assertSame('core.directory', $call['function']);
            $this->assertSame('Bearer {token:directory-admin@example.test}', $call['headers']['Authorization']);
        }
        // the password goes only into the body of its own instance's call
        $withPassword = array_values(array_filter($this->google->calls, static fn (array $c): bool => isset($c['body']['password'])));
        $this->assertSame(['write', 'credentials'], array_column($withPassword, 'instance'));
        $this->assertSame([true, true], array_map(static fn (array $c): bool => ($c['body']['changePasswordAtNextLogin'] ?? null) === true, $withPassword));
    }

    public function testWithoutAnAdministratorTheServiceAccountActsAsItself(): void
    {
        $this->provider(['directory_admin' => ''])->account('nobody@example.test');
        $this->assertSame('Bearer {token}', $this->google->calls[0]['headers']['Authorization']);
    }

    public function testAnAddressOutsideTheNamedDomainsIsNeitherReadNorWritten(): void
    {
        $provider = $this->provider();
        $this->google->seedUser('teacher@other.example.test');
        $foreign = $this->seeded('admin.elsewhere@other.example.test');
        $this->assertNull($provider->account('teacher@other.example.test'));
        $this->assertNull($provider->group('group@other.example.test'));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->create(new NewAccount('x@other.example.test', 'A', 'B'), 'Sample-Password-1')));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->createGroup(new DirectoryGroup('g@outside.example.org'))));
        $this->assertSame([], $this->google->calls);
        // by its id, an account of another domain is given with its address (the host refuses it), and never written
        $this->assertSame('admin.elsewhere@other.example.test', $provider->accountById($foreign->id)?->address);
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->suspend($foreign)));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->resetPassword($foreign, 'Sample-Password-1')));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->delete($foreign)));
        $this->assertSame([], $this->google->writes());
        $this->assertFalse($this->google->users[$foreign->id]['suspended']);
        $this->assertSame([], $this->google->passwordsSet);
    }

    public function testNoDomainNamedMeansNothingIsOwn(): void
    {
        $provider = $this->provider(['directory_domains' => []]);
        $this->seeded('teacher@example.test');
        $this->assertNull($provider->account('teacher@example.test'));
        $this->assertSame([], $provider->search('teacher', 10));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->create(new NewAccount('x@example.test', 'A', 'B'), 'Sample-Password-1')));
        $this->assertSame([], $this->google->calls);
    }

    public function testAnAdministratorIsReadButNeverWritten(): void
    {
        $provider = $this->provider();
        $super = $this->seeded('super@example.test', ['isAdmin' => true]);
        $delegated = $this->seeded('delegated@example.test', ['isDelegatedAdmin' => true]);
        $this->assertTrue($provider->account('super@example.test')?->admin);
        $this->assertTrue($provider->accountById($delegated->id)?->admin);
        foreach ([$super, $delegated] as $account) {
            $this->assertSame('protected', $this->refusal(fn () => $provider->suspend($account)));
            $this->assertSame('protected', $this->refusal(fn () => $provider->reactivate($account)));
            $this->assertSame('protected', $this->refusal(fn () => $provider->resetPassword($account, 'Sample-Password-1')));
            $this->assertSame('protected', $this->refusal(fn () => $provider->delete($account)));
        }
        $this->assertSame([], $this->google->writes());
        $this->assertSame([], $this->google->passwordsSet);
    }

    public function testAGuestIsReadWithItsMarkButNeverWritten(): void
    {
        $provider = $this->provider();
        $guest = $this->seeded('visitor@outside.example.org', ['isGuestUser' => true]);
        $this->assertNull($provider->account('visitor@outside.example.org'));
        $read = $provider->accountById($guest->id);
        $this->assertTrue($read?->guest);
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->suspend($guest)));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->resetPassword($guest, 'Sample-Password-1')));
        $this->assertSame([], $this->google->writes());
    }

    public function testAWriteGoesToTheIdNeverToTheAddressItHadOnce(): void
    {
        $provider = $this->provider();
        $old = $this->seeded('teacher@example.test');
        $provider->delete($old);
        // the address is given to someone else: the old id is gone, the new account untouched
        $new = $this->seeded('teacher@example.test');
        $this->assertSame('gone', $this->refusal(fn () => $provider->suspend($old)));
        $this->assertSame('gone', $this->refusal(fn () => $provider->resetPassword($old, 'Sample-Password-1')));
        $this->assertFalse($this->google->users[$new->id]['suspended']);
        $this->assertSame([], $this->google->passwordsSet);
        $provider->delete($old);
        $this->assertArrayHasKey($new->id, $this->google->users);
        $this->assertNotSame($old->id, $provider->account('teacher@example.test')?->id);
    }

    public function testSuspendAndReactivateSendOnlyAChange(): void
    {
        $provider = $this->provider();
        $account = $this->seeded('teacher@example.test');
        $provider->reactivate($account);
        $this->assertSame([], $this->google->writes());
        $this->assertTrue($provider->suspend($account)->suspended);
        $this->assertTrue($provider->suspend($account)->suspended);
        $this->assertSame(['PUT users/'.$account->id], $this->google->writes());
        $this->assertSame([['suspended' => true]], array_values(array_filter(array_column($this->google->calls, 'body'))));
    }

    public function testAResetAsksForANewPasswordAtTheNextLoginUnlessToldOtherwise(): void
    {
        $provider = $this->provider();
        $account = $this->seeded('teacher@example.test');
        $provider->resetPassword($account, 'Sample-Password-1', false);
        $this->assertFalse($this->google->users[$account->id]['changePasswordAtNextLogin']);
        $provider->resetPassword($account, 'Sample-Password-2');
        $this->assertTrue($this->google->users[$account->id]['changePasswordAtNextLogin']);
        $this->assertSame([$account->id, $account->id], $this->google->passwordsSet);
    }

    public function testAPasswordNeverReachesAMessage(): void
    {
        $provider = $this->provider();
        $account = $this->seeded('teacher@example.test');
        $messages = [];
        foreach ([[500, []], [400, ['error' => ['message' => 'Invalid Password', 'errors' => [['reason' => 'invalid']]]]], [403, []]] as [$status, $body]) {
            $this->google->faults = [[200, $this->google->users[$account->id], []], [$status, $body, []]];
            try {
                $provider->resetPassword($account, 'Sample-Secret-Password');
            } catch (\Throwable $e) {
                $messages[] = $e->getMessage();
                $this->assertStringNotContainsString('Sample-Secret-Password', $e->getMessage().$e->getTraceAsString());
            }
        }
        $this->assertCount(3, $messages);
    }

    public function testTheAccountIsMappedWithItsAliasesNameAndMarks(): void
    {
        $account = $this->seeded('teacher@example.test', ['aliases' => ['T.Alias@example.test', 'not an address'], 'nonEditableAliases' => ['teacher@example.test.test-google-a.com'],
            'name' => ['givenName' => 'Minta', 'familyName' => 'Tanár', 'fullName' => 'Minta Tanár'], 'suspended' => true]);
        $read = $this->provider()->account('T.ALIAS@example.test');
        $this->assertNotNull($read);
        $this->assertSame([$account->id, 'teacher@example.test', 'Minta', 'Tanár', 'Minta Tanár', ['t.alias@example.test', 'teacher@example.test.test-google-a.com'], true, false, false, '2026-09-01'],
            [$read->id, $read->address, $read->givenName, $read->familyName, $read->displayName, $read->aliases, $read->suspended, $read->admin, $read->guest,
                $read->created?->format('Y-m-d')]);
    }

    public function testSearchFindsTheTextAnywhereInTheOwnDomainsOnly(): void
    {
        $provider = $this->provider();
        $this->seeded('anna.sample@example.test');
        $this->seeded('bence.sample@students.example.test');
        $this->seeded('sample.other@other.example.test');
        $this->seeded('zoe.example@example.test', ['name' => ['givenName' => 'Zoe', 'familyName' => 'Mintasample', 'fullName' => 'Zoe Mintasample']]);
        $this->assertSame(['anna.sample@example.test', 'zoe.example@example.test', 'bence.sample@students.example.test'],
            array_map(static fn (DirectoryAccount $a): string => $a->address, $provider->search('SAMPLE', 10)));
        $this->assertCount(1, $provider->search('sample', 1));
        $this->assertSame([], $provider->search('  ', 10));
    }

    public function testAListingIsReadPageByPage(): void
    {
        for ($i = 0; $i < 450; $i++) {
            $this->google->seedUser(sprintf('m%03d@example.test', $i));
        }
        $group = $this->google->seedGroup('big@example.test', array_map(static fn (int $i): string => sprintf('m%03d@example.test', $i), range(0, 449)));
        $provider = $this->provider();
        $this->assertCount(450, $provider->members(new DirectoryGroup('big@example.test', id: Json::string($group['id']))));
        $this->assertSame(3, count(array_filter($this->google->trace(), static fn (string $t): bool => str_contains($t, '/members'))));
    }

    public function testMembersAreAccountsGroupsAndOutsideAddresses(): void
    {
        $this->seeded('teacher@example.test');
        $this->google->seedGroup('inner@example.test');
        $this->google->seedGroup('outer@example.test', ['teacher@example.test', 'inner@example.test', 'parent@outside.example.org'], true);
        $this->google->seedMember('outer@example.test', 'stranger@other.example.test');
        $this->google->seedMember('outer@example.test', 'not-an-address', 'CUSTOMER');
        $provider = $this->provider();
        $group = $provider->group('outer@example.test');
        $this->assertNotNull($group);
        $this->assertTrue($group->externalMembers);
        $members = $provider->members($group);
        $this->assertSame([['teacher@example.test', 'account'], ['inner@example.test', 'group'], ['parent@outside.example.org', 'external'], ['stranger@other.example.test', 'external']],
            array_map(static fn (DirectoryMember $m): array => [$m->address, $m->kind], $members));
        $this->assertNotNull($members[0]->id);
        $this->assertSame('gone', $this->refusal(fn () => $provider->members(new DirectoryGroup('nothing@example.test'))));
    }

    public function testAnOutsideMemberGoesOnlyIntoAGroupAllowingThem(): void
    {
        $provider = $this->provider();
        $this->google->seedGroup('closed@example.test', [], false);
        $this->google->seedGroup('open@example.test', [], true);
        $closed = $provider->group('closed@example.test');
        $open = $provider->group('open@example.test');
        $this->assertNotNull($closed);
        $this->assertNotNull($open);
        $this->google->calls = [];
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->addMember($closed, 'parent@outside.example.org')));
        // a group not read with its settings is asked first
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->addMember(new DirectoryGroup('closed@example.test'), 'parent@outside.example.org')));
        $this->assertSame([], $this->google->writes());
        $this->assertTrue($provider->addMember($open, 'Parent@Outside.example.org'));
        $this->assertFalse($provider->addMember($open, 'parent@outside.example.org'));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->addMember(new DirectoryGroup('x@other.example.test', externalMembers: true), 'teacher@example.test')));
    }

    public function testGroupsAreCreatedAndChangedWithTheirSettings(): void
    {
        $provider = $this->provider();
        $made = $provider->createGroup(new DirectoryGroup('class.9a@students.example.test', 'Class 9.A', 'The class', externalMembers: true));
        $this->assertSame(['class.9a@students.example.test', 'Class 9.A', 'The class', true], [$made->address, $made->name, $made->description, $made->externalMembers]);
        $this->assertSame('exists', $this->refusal(fn () => $provider->createGroup(new DirectoryGroup('class.9a@students.example.test'))));
        $this->seeded('taken@example.test');
        $this->assertSame('exists', $this->refusal(fn () => $provider->createGroup(new DirectoryGroup('taken@example.test'))));
        $changed = $provider->updateGroup(new DirectoryGroup('class.9a@students.example.test', 'Class 10.A', 'Next year', id: $made->id, externalMembers: false));
        $this->assertSame(['Class 10.A', 'Next year', false], [$changed->name, $changed->description, $changed->externalMembers]);
        $kept = $provider->updateGroup(new DirectoryGroup('class.9a@students.example.test', 'Class 10.A', 'Next year', id: $made->id));
        $this->assertFalse($kept->externalMembers);
        $this->assertSame('gone', $this->refusal(fn () => $provider->updateGroup(new DirectoryGroup('none@example.test', id: 'gnone'))));
    }

    public function testAnotherDomainsGroupIdNextToAnOwnAddressIsNeverWritten(): void
    {
        $provider = $this->provider();
        $this->seeded('teacher@example.test');
        $foreign = $this->google->seedGroup('staff@other.example.test', ['teacher@example.test'], true, 'Foreign staff');
        $foreignId = Json::string($foreign['id']);
        // the caller names an own address, but the id is of another domain's group
        $disguised = new DirectoryGroup('staff@example.test', 'Renamed', 'Changed', id: $foreignId, externalMembers: true);
        $this->google->calls = [];
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->updateGroup($disguised)));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->addMember($disguised, 'teacher@example.test')));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->addMember($disguised, 'parent@outside.example.org')));
        $this->assertSame('forbidden', $this->refusal(fn () => $provider->removeMember($disguised, 'teacher@example.test')));
        $this->assertSame([], $this->google->writes());
        $this->assertSame('Foreign staff', $this->google->groups[$foreignId]['name']);
        $this->assertCount(1, $this->google->members[$foreignId]);
        // every call was the group's read by its id, in the write instance
        $this->assertSame(array_fill(0, 4, 'write GET groups/'.$foreignId), $this->google->trace());
    }

    public function testRemovingAMemberNotThereIsNoFaultAndAGroupNotThereIsGone(): void
    {
        $provider = $this->provider();
        $this->seeded('teacher@example.test');
        $this->google->seedGroup('staff@example.test', ['teacher@example.test']);
        $group = $provider->group('staff@example.test');
        $this->assertNotNull($group);
        $this->assertTrue($provider->removeMember($group, 'teacher@example.test'));
        $this->assertFalse($provider->removeMember($group, 'teacher@example.test'));
        $this->assertSame('gone', $this->refusal(fn () => $provider->removeMember(new DirectoryGroup('none@example.test'), 'teacher@example.test')));
        $this->assertSame('gone', $this->refusal(fn () => $provider->addMember(new DirectoryGroup('none@example.test'), 'teacher@example.test')));
    }

    public function testRateLimitsAndOverloadsAreTransientWithTheirWait(): void
    {
        $provider = $this->provider();
        $rate = ['error' => ['code' => 403, 'message' => 'Rate Limit Exceeded', 'errors' => [['reason' => 'userRateLimitExceeded']]]];
        foreach ([[429, [], ['Retry-After' => '7']], [403, $rate, []], [401, [], []], [503, [], ['Retry-After' => '3']]] as [$status, $body, $headers]) {
            $this->google->faults = [[$status, $body, $headers]];
            $outcome = $this->failure(fn () => $provider->account('teacher@example.test'));
            $this->assertSame(Outcome::TRANSIENT, $outcome->kind, (string) $status);
            $this->assertSame($headers === [] ? null : (int) $headers['Retry-After'], $outcome->retryAfter, (string) $status);
        }
        // a read whose answer was lost is asked again
        $this->google->faults = [Outcome::uncertain('no answer after sending')];
        $this->assertSame(Outcome::TRANSIENT, $this->failure(fn () => $provider->account('teacher@example.test'))->kind);
    }

    public function testAWriteWithoutAnAnswerIsUncertainAndNotSentAgain(): void
    {
        $provider = $this->provider();
        $account = $this->seeded('teacher@example.test');
        $this->google->faults = [[200, $this->google->users[$account->id], []], [503, [], []]];
        $this->assertSame(Outcome::UNCERTAIN, $this->failure(fn () => $provider->suspend($account))->kind);
        $this->google->loseAnswers = 1;
        $this->assertSame(Outcome::UNCERTAIN, $this->failure(fn () => $provider->resetPassword($account, 'Sample-Password-1'))->kind);
        // the reset was done once and not sent again
        $this->assertSame([$account->id], $this->google->passwordsSet);
        $this->assertSame(['PUT users/'.$account->id, 'PUT users/'.$account->id], $this->google->writes());
    }

    public function testAGroupMadeWhoseSettingsFailedIsUncertain(): void
    {
        $provider = $this->provider();
        // the create is answered, the settings' write fails: a create again would be refused, so it is no transient fault
        $this->google->faults = [null, [503, [], []]];
        $this->assertSame(Outcome::UNCERTAIN, $this->failure(fn () => $provider->createGroup(new DirectoryGroup('club@example.test', 'Club', '', externalMembers: true)))->kind);
        $this->assertSame(['POST groups', 'PATCH settings/club%40example.test'], $this->google->writes());
        $this->assertNotNull($provider->group('club@example.test'));
    }

    public function testAMalformedRequestIsPermanent(): void
    {
        $this->google->faults = [[400, ['error' => ['code' => 400, 'message' => 'Invalid Input', 'errors' => [['reason' => 'invalid']]]], []]];
        $outcome = $this->failure(fn () => $this->provider()->account('teacher@example.test'));
        $this->assertSame(Outcome::PERMANENT, $outcome->kind);
        $this->assertStringContainsString('400 invalid', $outcome->reason);
    }

    public function testAnAddressOutsideTheAllowlistIsRefusedByTheHost(): void
    {
        $outcome = $this->failure(fn () => $this->provider(['directory_api_url' => 'https://elsewhere.example.test/'])->account('teacher@example.test'));
        $this->assertSame(Outcome::PERMANENT, $outcome->kind);
    }
}
