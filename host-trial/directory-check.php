<?php
// The directory trial's seed and checks: the sample organisation (through the sample API's /trial/seed), the host's
// sample accounts, and what the host's directory gate, its teacher group and its calls (<shared>/calls.log) did with
// the bound adapter. Run in the host directory, with MOCK_SHARED and MOCK_ADDRESS.
// Usage: php <adapter>/host-trial/directory-check.php seed|clean|readonly|teachers|writes|refused|locked|leastprivilege|retry|lost|works|unavailable|handback
declare(strict_types=1);
require getcwd().'/bootstrap.php';

use Digiszter\Core\Auth\Identity\AuthenticatedIdentity;
use Digiszter\Core\Auth\Identity\EmailStatus;
use Digiszter\Core\Database\Db;
use Digiszter\Core\ModuleHost\IntegrationBindings;
use Digiszter\Domain\ExternalDirectory\DirectoryResult;
use Digiszter\Domain\ExternalDirectory\ExternalDirectory;
use Digiszter\Domain\Tanarok\DirectoryTeacherGroup;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryAccount;
use SchoolOs\ModuleApi\ExternalDirectory\NewAccount;

const READER = 'directory-read@example-project.example.org';
const WRITER = 'directory-write@example-project.example.org';
const KEEPER = 'directory-credentials@example-project.example.org';
const LOCAL = ['teacher.one@example.org' => 'Sample Teacher One', 'teacher.two@example.org' => 'Sample Teacher Two',
    'teacher.gone@example.org' => 'Sample Teacher Gone'];

$ok = true;
$expect = static function (bool $condition, string $what) use (&$ok): void {
    echo ($condition ? '  ok   ' : '  FAIL ').$what."\n";
    $ok = $ok && $condition;
};
/** @return array{int,array<string,mixed>} */
$trial = static function (string $path, array $body): array {
    $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        'http' => ['method' => 'POST', 'ignore_errors' => true, 'header' => "Content-Type: application/json\r\nAuthorization: Bearer by-hand\r\n",
            'content' => json_encode($body)]]);
    $answer = (string) file_get_contents('https://'.getenv('MOCK_ADDRESS').$path, false, $context);
    return [(int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0), (array) json_decode($answer, true)];
};
$shared = (string) getenv('MOCK_SHARED');
// what the sample API holds and was asked, read again after each action
$state = $calls = $api = $writes = [];
$observe = static function () use (&$state, &$calls, &$api, &$writes, $shared): void {
    $state = (array) json_decode((string) file_get_contents($shared.'/state.json'), true);
    $calls = array_values(array_filter(explode("\n", (string) @file_get_contents($shared.'/calls.log'))));
    $api = array_values(array_filter($calls, static fn (string $c): bool => !str_starts_with($c, 'TOKEN')));
    $writes = array_values(array_filter($api, static fn (string $c): bool => preg_match('/^(POST|PUT|PATCH|DELETE) /', $c) === 1));
};
$observe();
$by = static function (string $issuer) use (&$api): array {
    return array_values(array_filter($api, static fn (string $c): bool => (explode(' ', $c)[2] ?? '') === $issuer));
};
$user = static function (string $address) use (&$state): ?array {
    foreach ((array) ($state['users'] ?? []) as $u) {
        if (($u['primaryEmail'] ?? '') === $address) {
            return $u;
        }
    }
    return null;
};
$account = static fn (string $address): DirectoryAccount => new DirectoryAccount((string) ($user($address)['id'] ?? 'none'), $address);
// a login of the directory's issuer with a confirmed address: the only kind the teacher group is asked about
$login = static fn (string $email): AuthenticatedIdentity => new AuthenticatedIdentity('https://login.example.org', 'sub-'.strtolower($email), $email, EmailStatus::Verified, 'oidc');
$gate = static fn (): ExternalDirectory => ExternalDirectory::fromConfig() ?? throw new RuntimeException('the directory is switched off');
$show = static fn (DirectoryResult $r): string => trim($r->status.' '.$r->reason);

switch ($argv[1]) {
    case 'seed':
    case 'clean':
        $db = Db::fromConfig();
        $db->execute("DELETE FROM digiszter_felhasznalok WHERE emailcim LIKE '%@example.org'");
        if ($argv[1] === 'clean') {
            echo "  cleaned\n";
            break;
        }
        foreach (LOCAL as $address => $name) {
            $db->execute("INSERT INTO digiszter_felhasznalok (nev, emailcim, jogosultsagok) VALUES (?, ?, '')", [$name, $address]);
        }
        [$status] = $trial('/trial/seed', [['reset'],
            ['user', 'teacher.one@example.org', 'One', 'Sample'],
            ['user', 'teacher.two@example.org', 'Two', 'Sample', ['suspended' => true]],
            ['user', 'student.one@students.example.org', 'One', 'Student'],
            ['user', 'protected.robot@example.org', 'Robot', 'Timetable'],
            ['user', 'super.admin@example.org', 'Admin', 'Super', ['isAdmin' => true]],
            ['user', 'branch.teacher@branch.example.org', 'Teacher', 'Branch'],
            ['group', 'teachers@example.org', ['teacher.one@example.org']],
            ['group', 'class.9a@students.example.org', ['student.one@students.example.org'], false]]);
        $expect($status === 200, 'the sample organisation: 6 accounts, 2 groups; 3 local accounts');
        break;
    case 'readonly':
        // after `bin/directory.php status` and `diff`: reads only, every one with the read binding's token
        $expect($api !== [] && $writes === [] && $by(READER) === $api, 'reads only, with the read token: '.count($api).' calls');
        $expect(array_values(array_filter($calls, static fn (string $c): bool => str_starts_with($c, 'TOKEN'))) === ['TOKEN iss='.READER.' sub=directory-admin@example.org'],
            'one token, of the read binding, acting as the administrator');
        break;
    case 'teachers':
        $teachers = DirectoryTeacherGroup::fromConfig();
        $expect($teachers->isDirectMember($login('Teacher.One@example.org')) && !$teachers->isDirectMember($login('teacher.two@example.org')), 'the teacher group\'s direct member only');
        $observe();
        $expect($writes === [] && $by(READER) === $api && count($api) >= 2, 'read with the read token: '.implode(' | ', $api));
        break;
    case 'writes':
        $directory = $gate();
        $made = $directory->create(new NewAccount('new.teacher@example.org', 'New', 'Sample'), 'Sample-Password-1');
        $expect($made->status === DirectoryResult::DONE && $made->account !== null, 'create: '.$show($made));
        $new = $made->account ?? new DirectoryAccount('none', 'new.teacher@example.org');
        $results = [
            'suspend' => $directory->suspend($new), 'suspend again' => $directory->suspend($new), 'reactivate' => $directory->reactivate($new),
            'reset' => $directory->resetPassword($new, 'Sample-Password-2'), 'add' => $directory->addMember('teachers@example.org', $new->address),
            'add again' => $directory->addMember('teachers@example.org', $new->address), 'remove' => $directory->removeMember('teachers@example.org', $new->address),
            'delete' => $directory->delete($new),
        ];
        $observe();
        $expected = ['suspend' => 'done', 'suspend again' => 'unchanged', 'reactivate' => 'done', 'reset' => 'done', 'add' => 'done',
            'add again' => 'unchanged', 'remove' => 'done', 'delete' => 'done'];
        $expect(array_map(static fn (DirectoryResult $r): string => $r->status, $results) === $expected,
            'suspend, reactivate, reset, members, delete: '.json_encode(array_map($show, $results)));
        $put = static fn (string $c): bool => str_starts_with($c, 'PUT /admin/directory/v1/users/');
        $expect(count(array_filter($by(KEEPER), $put)) === 1 && array_filter($by(KEEPER), static fn (string $c): bool => !$put($c) && !str_starts_with($c, 'GET ')) === [],
            'the password through the credentials binding only: '.implode(' | ', $by(KEEPER)));
        $expect(array_filter($writes, static fn (string $c): bool => !in_array(explode(' ', $c)[2] ?? '', [WRITER, KEEPER], true)) === [],
            'every write with a write or credentials token: '.count($writes).' writes');
        $expect(count((array) $state['passwordsSet']) === 2 && $user('new.teacher@example.org') === null, 'two passwords set (create, reset), the account deleted');
        break;
    case 'refused':
        $directory = $gate();
        $results = [
            'host-protected' => $directory->resetPassword($account('protected.robot@example.org'), 'Sample-Password-3'),
            'directory administrator' => $directory->suspend($account('super.admin@example.org')),
            'another domain\'s account by its id' => $directory->suspend($account('branch.teacher@branch.example.org')),
            'outside create' => $directory->create(new NewAccount('someone@outside.example.test', 'Some', 'One'), 'Sample-Password-4'),
            'outside member of a closed group' => $directory->addMember('class.9a@students.example.org', 'parent@outside.example.test'),
        ];
        $observe();
        $expect(array_map(static fn (DirectoryResult $r): string => $show($r), $results) === ['host-protected' => 'refused protected',
            'directory administrator' => 'refused protected', 'another domain\'s account by its id' => 'refused forbidden',
            'outside create' => 'refused forbidden', 'outside member of a closed group' => 'refused forbidden'], json_encode(array_map($show, $results)));
        $expect($writes === [], 'nothing written, no password sent');
        $expect($directory->accountById((string) ($user('branch.teacher@branch.example.org')['id'] ?? '')) === null
            && $directory->account('branch.teacher@branch.example.org') === null, 'another domain\'s account is not given out by the host');
        break;
    case 'locked':
        $result = $gate()->suspend($account('teacher.one@example.org'));
        $observe();
        $expect($show($result) === 'refused locked' && $writes === [], 'writable: [] → '.$show($result).', nothing written');
        break;
    case 'leastprivilege':
        $result = $gate()->suspend($account('teacher.one@example.org'));
        $observe();
        $expect($result->status === DirectoryResult::FAILED, 'a write binding with read-only scopes fails: '.$show($result));
        $expect(count($writes) === 1 && str_ends_with($writes[0], WRITER.' 403') && ($user('teacher.one@example.org')['suspended'] ?? null) === false,
            'Google refused the write, the account unchanged: '.implode(' | ', $writes));
        break;
    case 'retry':
        $trial('/trial/faults', ['faults' => [[429, ['error' => ['code' => 429, 'errors' => [['reason' => 'rateLimitExceeded']]]], ['Retry-After' => '1']]]]);
        $found = $gate()->account('teacher.one@example.org');
        $calls = array_values(array_filter(explode("\n", (string) file_get_contents($shared.'/calls.log')), static fn (string $c): bool => str_starts_with($c, 'GET ')));
        $expect($found?->address === 'teacher.one@example.org' && count($calls) === 2 && str_ends_with($calls[0], ' 429'), 'a rate limit waited out and read again: '.implode(' | ', $calls));
        break;
    case 'lost':
        $before = count((array) $state['passwordsSet']);
        $trial('/trial/faults', ['lose' => 1]);
        $result = $gate()->resetPassword($account('teacher.one@example.org'), 'Sample-Password-5');
        $after = (array) json_decode((string) file_get_contents($shared.'/state.json'), true);
        $puts = array_filter(explode("\n", (string) file_get_contents($shared.'/calls.log')), static fn (string $c): bool => str_starts_with($c, 'PUT '));
        $expect($result->status === DirectoryResult::UNCERTAIN, 'a password whose answer was lost is uncertain: '.$show($result));
        $expect(count($puts) === 1 && count((array) $after['passwordsSet']) === $before + 1, 'set once, never sent again: '.implode(' | ', $puts));
        break;
    case 'works':
        $expect(DirectoryTeacherGroup::fromConfig()->isDirectMember($login('teacher.one@example.org')), 'the read binding works');
        break;
    case 'unavailable':
        try {
            DirectoryTeacherGroup::fromConfig()->isDirectMember($login('teacher.one@example.org'));
            $expect(false, 'a revoked key is refused');
        } catch (Throwable $e) {
            $observe();
            $expect($api === [] && in_array('TOKEN refused: signature', $calls, true), 'a revoked key gets no token, no call: '.$e::class);
        }
        break;
    case 'handback':
        $expect(!ExternalDirectory::takesOver(IntegrationBindings::configured()), 'the read binding switched off: the built-in reader reads again');
        $observe();
        $expect($api === [], 'no call');
        break;
}
exit($ok ? 0 : 1);
