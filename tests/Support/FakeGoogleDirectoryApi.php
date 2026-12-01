<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace\Tests\Support;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOsAdapter\GoogleWorkspace\Json;

/**
 * The Admin SDK Directory API and the Groups Settings API of one organisation in memory, behind the host's outbound
 * port, as far as the adapter uses them: like the host, only https under the allowlist, and the token stays a
 * `{token…}` placeholder (the host puts it in).
 *
 * Users by their numeric id, primary address or alias (`users/<key>`: get, insert with 409 on a taken address of a user
 * or a group, update by PUT with patch semantics, delete); a listing per domain, paged; groups the same way (get,
 * insert, patch); a group's direct members (list, paged; insert with 409 when there already, 404 `memberKey` for an own
 * address of no user or group; delete with 404 `groupKey` or `memberKey`); a group's settings (`allowExternalMembers`,
 * 'true' or 'false'; an outside member of a group not allowing them is a 403). A password is never kept: only that it
 * was set ({@see $passwordsSet}). Every call is kept; the next answers can be faults ({@see $faults}: a status with a
 * body, or an outcome thrown as the host would), and the next write's answer can be lost after it was done
 * ({@see $loseAnswers}). {@see allows()} says which Google scopes allow a call (the host trial's token endpoint checks
 * them).
 */
final class FakeGoogleDirectoryApi implements OutboundHttp
{
    public const BASE = 'https://directory.example.test/admin/directory/v1/';
    public const SETTINGS = 'https://directory.example.test/groups/v1/groups/';

    /** @var array<string,array<string,mixed>> id → user */
    public array $users = [];
    /** @var array<string,array<string,mixed>> id → group */
    public array $groups = [];
    /** @var array<string,list<array<string,mixed>>> group id → its direct members */
    public array $members = [];
    /** @var array<string,string> group id → allowExternalMembers ('true' or 'false') */
    public array $settings = [];
    /** @var list<string> the ids whose password was set, in turn */
    public array $passwordsSet = [];
    /** @var list<array{function:string,instance:string,method:string,url:string,headers:array<string,string>,body:?array<string,mixed>}> */
    public array $calls = [];
    /** @var list<array{int,array<string,mixed>,array<string,string>}|Outcome|null> the next answers (null: the call is answered as usual) */
    public array $faults = [];
    /** How many of the next writes are done and then answered with a lost answer (an uncertain outcome). */
    public int $loseAnswers = 0;

    private int $sequence = 0;

    /** @param list<string> $domains the organisation's domains: an address elsewhere is outside */
    public function __construct(public readonly array $domains = ['example.test', 'students.example.test'])
    {
    }

    public function send(string $function, string $instance, string $method, string $url, array $headers = [], string $body = ''): ResponseInterface
    {
        if ((!str_starts_with($url, self::BASE) && !str_starts_with($url, self::SETTINGS)) || str_contains($url, '..')) {
            throw new OutboundFailure(Outcome::permanent('refused: not an https address of its allowlist'));
        }
        $decoded = $body === '' ? null : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $decoded = is_array($decoded) ? Json::object($decoded) : null;
        $this->calls[] = ['function' => $function, 'instance' => $instance, 'method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $decoded];
        $fault = array_shift($this->faults);
        if ($fault instanceof Outcome) {
            throw new OutboundFailure($fault);
        }
        [$status, $answer, $answerHeaders] = $fault ?? $this->respond($method, $url, $decoded);
        if ($fault === null && $method !== 'GET' && $this->loseAnswers > 0) {
            $this->loseAnswers--;
            throw new OutboundFailure(Outcome::uncertain('no answer after sending'));
        }
        return new Response($status, ['Content-Type' => 'application/json'] + $answerHeaders, $answer === [] ? '' : (string) json_encode($answer));
    }

    /**
     * A user made outside the host (in the admin console).
     *
     * @param array<string,mixed> $fields more of Google's fields (`isAdmin`, `isGuestUser`, `aliases`…)
     * @return array<string,mixed>
     */
    public function seedUser(string $address, string $familyName = 'Sample', string $givenName = 'Teacher', array $fields = []): array
    {
        $id = $this->newId();
        return $this->users[$id] = $fields + ['kind' => 'admin#directory#user', 'id' => $id, 'primaryEmail' => strtolower($address),
            'name' => ['givenName' => $givenName, 'familyName' => $familyName, 'fullName' => $givenName.' '.$familyName],
            'suspended' => false, 'isAdmin' => false, 'isDelegatedAdmin' => false, 'creationTime' => '2026-09-01T06:00:00.000Z'];
    }

    /**
     * A group made outside the host, with its direct members.
     *
     * @param list<string> $members
     * @return array<string,mixed>
     */
    public function seedGroup(string $address, array $members = [], ?bool $externalMembers = null, string $name = 'Sample group'): array
    {
        $id = 'g'.$this->newId();
        $this->groups[$id] = ['kind' => 'admin#directory#group', 'id' => $id, 'email' => strtolower($address), 'name' => $name, 'description' => ''];
        $this->members[$id] = [];
        $this->settings[$id] = $externalMembers === true ? 'true' : 'false';
        foreach ($members as $member) {
            $this->members[$id][] = $this->member($member);
        }
        return $this->groups[$id];
    }

    /** A member added outside the host, even one the group's settings would refuse. */
    public function seedMember(string $group, string $address, string $type = ''): void
    {
        $id = (string) $this->findGroup($group);
        $member = $this->member($address);
        if ($type !== '') {
            $member['type'] = $type;
        }
        $this->members[$id][] = $member;
    }

    /** @return list<string> the methods and paths of the writes, in order */
    public function writes(): array
    {
        return array_values(array_map(static fn (array $c): string => $c['method'].' '.self::path($c['url']),
            array_filter($this->calls, static fn (array $c): bool => $c['method'] !== 'GET')));
    }

    /** @return list<string> every call's instance, method and path, in order */
    public function trace(): array
    {
        return array_map(static fn (array $c): string => $c['instance'].' '.$c['method'].' '.self::path($c['url']), $this->calls);
    }

    /**
     * The Google scopes any one of which allows the call (the read-only scopes only for a directory read; the settings
     * have no read-only scope).
     *
     * @return list<string>
     */
    public static function allows(string $method, string $url): array
    {
        $scope = static fn (string $name): string => 'https://www.googleapis.com/auth/'.$name;
        if (str_contains($url, '/groups/v1/groups/')) {
            return [$scope('apps.groups.settings')];
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $users = str_contains($path, '/users');
        if ($method === 'GET') {
            return $users ? [$scope('admin.directory.user.readonly'), $scope('admin.directory.user')]
                : [$scope('admin.directory.group.readonly'), $scope('admin.directory.group'), $scope('admin.directory.group.member.readonly'), $scope('admin.directory.group.member')];
        }
        if ($users) {
            return [$scope('admin.directory.user')];
        }
        return str_contains($path, '/members') ? [$scope('admin.directory.group.member'), $scope('admin.directory.group')] : [$scope('admin.directory.group')];
    }

    /**
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function respond(string $method, string $url, ?array $body): array
    {
        $query = [];
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        if (str_starts_with($url, self::SETTINGS)) {
            $id = $this->findGroup(rawurldecode(substr((string) parse_url($url, PHP_URL_PATH), strlen((string) parse_url(self::SETTINGS, PHP_URL_PATH)))));
            if ($id === null) {
                return self::error(404, 'notFound', 'Resource Not Found: groupUniqueId');
            }
            if ($method === 'PATCH' && $body !== null && isset($body['allowExternalMembers'])) {
                $this->settings[$id] = Json::string($body['allowExternalMembers']) === 'true' ? 'true' : 'false';
            } elseif ($method !== 'GET') {
                return self::error(400, 'invalid', 'Invalid Input');
            }
            return [200, ['kind' => 'groupsSettings#groups', 'email' => $this->groups[$id]['email'], 'allowExternalMembers' => $this->settings[$id]], []];
        }
        $parts = array_map('rawurldecode', explode('/', self::path($url)));
        return match (true) {
            $parts === ['users'] => $method === 'GET' ? $this->listUsers($query) : ($method === 'POST' && $body !== null ? $this->insertUser($body) : self::error(400, 'invalid', 'Invalid Input')),
            count($parts) === 2 && $parts[0] === 'users' => $this->user($method, $parts[1], $body),
            $parts === ['groups'] && $method === 'POST' && $body !== null => $this->insertGroup($body),
            count($parts) === 2 && $parts[0] === 'groups' => $this->group($method, $parts[1], $body),
            count($parts) >= 3 && $parts[0] === 'groups' && $parts[2] === 'members' => $this->groupMembers($method, $parts[1], $parts[3] ?? null, $body, $query),
            default => self::error(404, 'notFound', 'Not Found'),
        };
    }

    /**
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function user(string $method, string $key, ?array $body): array
    {
        $id = $this->findUser($key);
        if ($id === null) {
            return self::error(404, 'notFound', 'Resource Not Found: userKey');
        }
        if ($method === 'GET') {
            return [200, $this->users[$id], []];
        }
        if ($method === 'PUT' && $body !== null) {
            if (array_key_exists('password', $body)) {
                $this->passwordsSet[] = $id;
                $this->users[$id]['changePasswordAtNextLogin'] = ($body['changePasswordAtNextLogin'] ?? false) === true;
                unset($body['password'], $body['changePasswordAtNextLogin']);
            }
            foreach ($body as $name => $value) {
                $this->users[$id][$name] = $value;
            }
            return [200, $this->users[$id], []];
        }
        if ($method === 'DELETE') {
            $address = Json::string($this->users[$id]['primaryEmail']);
            unset($this->users[$id]);
            foreach ($this->members as $group => $members) {
                $this->members[$group] = array_values(array_filter($members, static fn (array $m): bool => $m['email'] !== $address));
            }
            return [204, [], []];
        }
        return self::error(400, 'invalid', 'Invalid Input');
    }

    /**
     * @param array<string,mixed> $body
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function insertUser(array $body): array
    {
        $address = strtolower(Json::string($body['primaryEmail'] ?? null));
        if (!$this->inside($address) || Json::string($body['password'] ?? null) === '') {
            return self::error(400, 'invalid', 'Invalid Input');
        }
        if ($this->findUser($address) !== null || $this->findGroup($address) !== null) {
            return self::error(409, 'duplicate', 'Entity already exists.');
        }
        $name = Json::objectAt($body['name'] ?? null);
        $user = $this->seedUser($address, Json::string($name['familyName'] ?? null), Json::string($name['givenName'] ?? null),
            ['creationTime' => '2026-12-01T08:00:00.000Z', 'changePasswordAtNextLogin' => ($body['changePasswordAtNextLogin'] ?? false) === true]);
        $this->passwordsSet[] = Json::string($user['id']);
        return [200, $user, []];
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function listUsers(array $query): array
    {
        $domain = is_string($query['domain'] ?? null) ? $query['domain'] : '';
        $users = array_values(array_filter($this->users, static fn (array $u): bool => str_ends_with(Json::string($u['primaryEmail']), '@'.$domain)));
        usort($users, static fn (array $a, array $b): int => strcmp(Json::string($a['primaryEmail']), Json::string($b['primaryEmail'])));
        return self::page('users', $users, $query);
    }

    /**
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function group(string $method, string $key, ?array $body): array
    {
        $id = $this->findGroup($key);
        if ($id === null) {
            return self::error(404, 'notFound', 'Resource Not Found: groupKey');
        }
        if ($method === 'PATCH' && $body !== null) {
            foreach (['name', 'description'] as $field) {
                if (is_string($body[$field] ?? null)) {
                    $this->groups[$id][$field] = $body[$field];
                }
            }
        } elseif ($method !== 'GET') {
            return self::error(400, 'invalid', 'Invalid Input');
        }
        return [200, $this->groups[$id], []];
    }

    /**
     * @param array<string,mixed> $body
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function insertGroup(array $body): array
    {
        $address = strtolower(Json::string($body['email'] ?? null));
        if (!$this->inside($address)) {
            return self::error(400, 'invalid', 'Invalid Input');
        }
        if ($this->findUser($address) !== null || $this->findGroup($address) !== null) {
            return self::error(409, 'duplicate', 'Entity already exists.');
        }
        $group = $this->seedGroup($address, [], false, Json::string($body['name'] ?? null));
        $this->groups[Json::string($group['id'])]['description'] = Json::string($body['description'] ?? null);
        return [200, $this->groups[Json::string($group['id'])], []];
    }

    /**
     * @param ?array<string,mixed> $body
     * @param array<array-key,mixed> $query
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function groupMembers(string $method, string $key, ?string $member, ?array $body, array $query): array
    {
        $id = $this->findGroup($key);
        if ($id === null) {
            return self::error(404, 'notFound', 'Resource Not Found: groupKey');
        }
        if ($method === 'GET' && $member === null) {
            return self::page('members', $this->members[$id], $query);
        }
        if ($method === 'POST' && $member === null && $body !== null) {
            $address = strtolower(Json::string($body['email'] ?? null));
            foreach ($this->members[$id] as $existing) {
                if ($existing['email'] === $address) {
                    return self::error(409, 'duplicate', 'Member already exists.');
                }
            }
            if ($this->inside($address) && $this->findUser($address) === null && $this->findGroup($address) === null) {
                return self::error(404, 'notFound', 'Resource Not Found: memberKey');
            }
            if (!$this->inside($address) && $this->settings[$id] !== 'true') {
                return self::error(403, 'forbidden', 'Not Authorized to access this resource/api');
            }
            $added = $this->member($address);
            $this->members[$id][] = $added;
            return [200, $added, []];
        }
        if ($method === 'DELETE' && $member !== null) {
            $before = count($this->members[$id]);
            $this->members[$id] = array_values(array_filter($this->members[$id], static fn (array $m): bool => $m['email'] !== strtolower($member)));
            return count($this->members[$id]) < $before ? [204, [], []] : self::error(404, 'notFound', 'Resource Not Found: memberKey');
        }
        return self::error(400, 'invalid', 'Invalid Input');
    }

    /** @return array<string,mixed> */
    private function member(string $address): array
    {
        $address = strtolower($address);
        $user = $this->findUser($address);
        if ($user !== null && $this->inside($address)) {
            return ['kind' => 'admin#directory#member', 'email' => $address, 'id' => $user, 'role' => 'MEMBER', 'type' => 'USER', 'status' => 'ACTIVE'];
        }
        $group = $this->findGroup($address);
        if ($group !== null) {
            return ['kind' => 'admin#directory#member', 'email' => $address, 'id' => $group, 'role' => 'MEMBER', 'type' => 'GROUP'];
        }
        // an outside address: Google keeps it as a user member with an id of its own
        return ['kind' => 'admin#directory#member', 'email' => $address, 'id' => 'x'.substr(sha1($address), 0, 12), 'role' => 'MEMBER', 'type' => 'USER', 'status' => 'ACTIVE'];
    }

    private function findUser(string $key): ?string
    {
        $key = strtolower($key);
        foreach ($this->users as $id => $user) {
            $aliases = array_map('strtolower', array_filter(array_merge((array) ($user['aliases'] ?? []), (array) ($user['nonEditableAliases'] ?? [])), 'is_string'));
            if ((string) $id === $key || $user['primaryEmail'] === $key || in_array($key, $aliases, true)) {
                return $id;
            }
        }
        return null;
    }

    private function findGroup(string $key): ?string
    {
        $key = strtolower($key);
        foreach ($this->groups as $id => $group) {
            $aliases = array_map('strtolower', array_filter((array) ($group['aliases'] ?? []), 'is_string'));
            if (strtolower((string) $id) === $key || $group['email'] === $key || in_array($key, $aliases, true)) {
                return $id;
            }
        }
        return null;
    }

    private function inside(string $address): bool
    {
        $at = strrpos($address, '@');
        return $at !== false && in_array(substr($address, $at + 1), $this->domains, true);
    }

    private function newId(): string
    {
        // Google's ids are numeric strings longer than an integer
        return sprintf('1%020d', (++$this->sequence) * 7919);
    }

    private static function path(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach ([self::BASE, self::SETTINGS] as $base) {
            $prefix = (string) parse_url($base, PHP_URL_PATH);
            if (str_starts_with($path, $prefix)) {
                return ($base === self::SETTINGS ? 'settings/' : '').substr($path, strlen($prefix));
            }
        }
        return $path;
    }

    /**
     * @param list<array<string,mixed>> $items
     * @param array<array-key,mixed> $query
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private static function page(string $field, array $items, array $query): array
    {
        $size = (int) (is_string($query['maxResults'] ?? null) ? $query['maxResults'] : 100);
        $offset = (int) (is_string($query['pageToken'] ?? null) ? $query['pageToken'] : 0);
        return [200, [$field => array_slice($items, $offset, $size)] + ($offset + $size < count($items) ? ['nextPageToken' => (string) ($offset + $size)] : []), []];
    }

    /** @return array{int,array<string,mixed>,array<string,string>} */
    private static function error(int $status, string $reason, string $message): array
    {
        return [$status, ['error' => ['code' => $status, 'message' => $message, 'errors' => [['reason' => $reason, 'message' => $message]]]], []];
    }
}
