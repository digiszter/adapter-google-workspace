<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

use DateTimeImmutable;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryAccount;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryAddress;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryGroup;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryMember;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryProvider;
use SchoolOs\ModuleApi\ExternalDirectory\DirectoryRefusal;
use SchoolOs\ModuleApi\ExternalDirectory\NewAccount;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOs\ModuleApi\Settings\Settings;

/**
 * The `core.directory` provider on Google Workspace / Cloud Identity ({@see DirectoryProvider}; the calls:
 * {@see DirectoryApi}): the Admin SDK Directory API for accounts, groups and members, the Groups Settings API for whether
 * a group allows outside members. Every capability of the port.
 *
 * - Scopes: a read goes out in the binding instance `read`, an account's or a group's write in `write`, a password in
 *   `credentials` (the instances the port names, each with its own credential and Google scopes). A write reads the
 *   account first in its own instance, so `write` and `credentials` need no read binding of their own.
 * - Own organisation: only the domains of `directory_domains` (the same as the host's own domains). An address
 *   elsewhere is not read (null) and not written (`forbidden`), both before any request. By its id, an account is given
 *   as Google gives it (a guest, an account of another domain of the same Google organisation too, with its address and
 *   marks), so that the host can tell it from a deleted one and refuse it itself; another Google organisation's account
 *   is no answer of the API. A write refuses every account outside the domains (`forbidden`). An outside address becomes
 *   a member only of a group whose settings allow outside members.
 * - Identity: an account is its Google id (stable, never given to another account); a write is sent to `users/<id>`,
 *   never to an address, so an address given to someone else is never written by an old id (`gone`).
 * - Protected: a super administrator or a delegated administrator is read with `admin` and never written
 *   (`protected`); a guest account (`isGuestUser`) is read with `guest` and never written (`forbidden`).
 * - A group's write (its change, a member's add or remove) reads the group first in the write's instance, by its id,
 *   and writes only a group whose address Google gives is in an own domain: the address the caller names is not enough.
 * - Idempotent: a suspend of a suspended account, a reactivate of an active one, an add of a member there already (409)
 *   and a remove of a member not there send no second change; a delete of an account gone is done.
 * - A password goes only into the request's body: never into a message, a log or an exception.
 */
final class GoogleDirectoryProvider implements DirectoryProvider
{
    public const CAPABILITIES = [self::SEARCH, self::ACCOUNTS, self::CREDENTIALS, self::DELETE, self::GROUPS, self::GROUP_WRITE];

    private readonly DirectoryApi $api;
    /** @var list<string> */
    private readonly array $domains;

    public function __construct(OutboundHttp $http, Settings $settings)
    {
        $this->api = new DirectoryApi($http, $settings->string('directory_api_url'), $settings->string('groups_settings_api_url'),
            $settings->string('directory_admin'));
        $domains = $settings->get('directory_domains');
        $this->domains = array_values(array_unique(array_map('strtolower', array_filter(is_array($domains) ? $domains : [], 'is_string'))));
    }

    public function account(string $address): ?DirectoryAccount
    {
        $address = DirectoryAddress::normalise($address);
        return $this->own($address) ? $this->read(DirectoryApi::READ, $address) : null;
    }

    public function accountById(string $id): ?DirectoryAccount
    {
        return preg_match(DirectoryAccount::ID, $id) === 1 ? $this->read(DirectoryApi::READ, $id) : null;
    }

    public function search(string $text, int $limit): array
    {
        $text = strtolower(trim($text));
        if ($text === '' || $limit < 1) {
            return [];
        }
        // Google's query matches the beginning of a word only: the accounts of each own domain are listed, and the text is
        // looked for anywhere in a name or an address (at most MAX_PAGES pages of USER_PAGE accounts per domain)
        $found = [];
        foreach ($this->domains as $domain) {
            foreach ($this->api->list(DirectoryApi::READ, 'users', 'users', DirectoryApi::USER_PAGE, ['domain' => $domain, 'orderBy' => 'email']) ?? [] as $user) {
                $account = $this->toAccount($user);
                if ($account === null) {
                    continue;
                }
                $haystack = strtolower($account->name().' '.$account->givenName.' '.$account->familyName.' '.implode(' ', $account->addresses()));
                if (str_contains($haystack, $text)) {
                    $found[] = $account;
                    if (count($found) >= $limit) {
                        return $found;
                    }
                }
            }
        }
        return $found;
    }

    public function create(NewAccount $account, #[\SensitiveParameter] string $password): DirectoryAccount
    {
        $this->ownForWrite($account->address);
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'POST', 'users', [], [
            'primaryEmail' => $account->address,
            'name' => ['familyName' => $account->familyName, 'givenName' => $account->givenName],
            'password' => $password,
            'changePasswordAtNextLogin' => true,
        ]);
        if ($status === 409) {
            throw new DirectoryRefusal(DirectoryRefusal::EXISTS, 'the address is taken');
        }
        return $this->written($status, $data, 'create');
    }

    public function suspend(DirectoryAccount $account): DirectoryAccount
    {
        return $this->setSuspended($account, true);
    }

    public function reactivate(DirectoryAccount $account): DirectoryAccount
    {
        return $this->setSuspended($account, false);
    }

    public function resetPassword(DirectoryAccount $account, #[\SensitiveParameter] string $password, bool $changeAtNextLogin = true): void
    {
        $stored = $this->writable(DirectoryApi::CREDENTIALS, $account);
        [$status, $data] = $this->api->directory(DirectoryApi::CREDENTIALS, 'PUT', 'users/'.rawurlencode($stored->id), [],
            ['password' => $password, 'changePasswordAtNextLogin' => $changeAtNextLogin]);
        self::done($status, $data, 'the password');
    }

    public function delete(DirectoryAccount $account): void
    {
        try {
            $stored = $this->writable(DirectoryApi::WRITE, $account);
        } catch (DirectoryRefusal $e) {
            if ($e->reason === DirectoryRefusal::GONE) {
                // deleted already: done
                return;
            }
            throw $e;
        }
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'DELETE', 'users/'.rawurlencode($stored->id));
        if ($status !== 404 && ($status < 200 || $status > 299)) {
            throw self::unexpected($status, $data, 'delete');
        }
    }

    public function group(string $address): ?DirectoryGroup
    {
        $address = DirectoryAddress::normalise($address);
        return $this->own($address) ? $this->readGroup(DirectoryApi::READ, $address) : null;
    }

    public function members(DirectoryGroup $group): array
    {
        $listed = $this->api->list(DirectoryApi::READ, 'groups/'.rawurlencode($group->id ?? $group->address).'/members', 'members', DirectoryApi::MEMBER_PAGE);
        if ($listed === null) {
            throw new DirectoryRefusal(DirectoryRefusal::GONE, 'no such group');
        }
        $members = [];
        foreach ($listed as $member) {
            $address = strtolower(Json::string($member['email'] ?? null));
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                // a member without an address (the whole organisation, `CUSTOMER`) is no account, group or outside address
                continue;
            }
            $id = Json::string($member['id'] ?? null);
            $id = preg_match(DirectoryAccount::ID, $id) === 1 ? $id : null;
            $members[] = match (true) {
                ($member['type'] ?? null) === 'GROUP' => new DirectoryMember($address, DirectoryMember::GROUP, $id),
                ($member['type'] ?? null) === 'USER' && $this->own($address) => new DirectoryMember($address, DirectoryMember::ACCOUNT, $id),
                default => new DirectoryMember($address, DirectoryMember::EXTERNAL),
            };
        }
        return $members;
    }

    public function createGroup(DirectoryGroup $group): DirectoryGroup
    {
        $this->ownForWrite($group->address);
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'POST', 'groups', [], [
            'email' => $group->address, 'name' => $group->name, 'description' => $group->description,
        ]);
        if ($status === 409) {
            throw new DirectoryRefusal(DirectoryRefusal::EXISTS, 'the address is taken');
        }
        $created = $this->writtenGroup($status, $data, 'createGroup');
        if ($group->externalMembers === null) {
            return $created;
        }
        try {
            return $this->withExternalMembers($created, $group->externalMembers);
        } catch (OutboundFailure | DirectoryRefusal $e) {
            // the group is there: a create sent again would be refused, so the host reads it back instead
            throw new OutboundFailure(Outcome::uncertain('the group was made, its outside members setting maybe not: '.$e->getMessage()));
        }
    }

    public function updateGroup(DirectoryGroup $group): DirectoryGroup
    {
        $stored = $this->writableGroup($group);
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'PATCH', 'groups/'.rawurlencode((string) $stored->id), [],
            ['name' => $group->name, 'description' => $group->description]);
        if ($status === 404) {
            throw new DirectoryRefusal(DirectoryRefusal::GONE, 'no such group');
        }
        $updated = $this->writtenGroup($status, $data, 'updateGroup');
        return $group->externalMembers === null ? $this->withSettings(DirectoryApi::WRITE, $updated) : $this->withExternalMembers($updated, $group->externalMembers);
    }

    public function addMember(DirectoryGroup $group, string $address): bool
    {
        $address = DirectoryAddress::normalise($address);
        $stored = $this->writableGroup($group);
        if (!$this->own($address)) {
            $allows = $this->withSettings(DirectoryApi::WRITE, $stored)->externalMembers;
            if ($allows !== true) {
                throw new DirectoryRefusal(DirectoryRefusal::FORBIDDEN, 'the group allows no outside members');
            }
        }
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'POST', 'groups/'.rawurlencode((string) $stored->id).'/members', [],
            ['email' => $address, 'role' => 'MEMBER']);
        if ($status === 409) {
            return false;
        }
        if ($status === 404) {
            throw self::missing($data, 'addMember');
        }
        self::done($status, $data, 'addMember');
        return true;
    }

    public function removeMember(DirectoryGroup $group, string $address): bool
    {
        $address = DirectoryAddress::normalise($address);
        $stored = $this->writableGroup($group);
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'DELETE',
            'groups/'.rawurlencode((string) $stored->id).'/members/'.rawurlencode($address));
        if ($status === 404) {
            // no such member is no fault; no such group is gone
            if (str_contains(DirectoryApi::message($data), 'groupKey')) {
                throw new DirectoryRefusal(DirectoryRefusal::GONE, 'no such group');
            }
            return false;
        }
        if ($status < 200 || $status > 299) {
            throw self::unexpected($status, $data, 'removeMember');
        }
        return true;
    }

    /**
     * The stored group a write may change, read in the write's instance by its id (or, without one, its address) before
     * any change: its own organisation's by the address Google gives, whatever address the caller named. An id of
     * another domain's group next to an own address is refused (`forbidden`), not written.
     */
    private function writableGroup(DirectoryGroup $group): DirectoryGroup
    {
        $this->ownForWrite($group->address);
        $key = $group->id !== null && preg_match(DirectoryAccount::ID, $group->id) === 1 ? $group->id : $group->address;
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'GET', 'groups/'.rawurlencode($key));
        if ($status === 404) {
            throw new DirectoryRefusal(DirectoryRefusal::GONE, 'no such group');
        }
        if ($status !== 200) {
            throw self::unexpected($status, $data, 'the group');
        }
        $stored = self::toGroup($data) ?? throw new OutboundFailure(Outcome::permanent("the directory's answer is no group"));
        if (!$this->own($stored->address)) {
            throw new DirectoryRefusal(DirectoryRefusal::FORBIDDEN, 'not a group of the organisation');
        }
        return $stored;
    }

    private function setSuspended(DirectoryAccount $account, bool $suspended): DirectoryAccount
    {
        $stored = $this->writable(DirectoryApi::WRITE, $account);
        if ($stored->suspended === $suspended) {
            return $stored;
        }
        [$status, $data] = $this->api->directory(DirectoryApi::WRITE, 'PUT', 'users/'.rawurlencode($stored->id), [], ['suspended' => $suspended]);
        return $this->written($status, $data, $suspended ? 'suspend' : 'reactivate');
    }

    /**
     * The stored account a write may change, read in the write's own instance by its id: its own organisation's, no
     * guest, no administrator.
     */
    private function writable(string $instance, DirectoryAccount $account): DirectoryAccount
    {
        $stored = preg_match(DirectoryAccount::ID, $account->id) === 1 ? $this->read($instance, $account->id) : null;
        if ($stored === null) {
            throw new DirectoryRefusal(DirectoryRefusal::GONE, 'no account of that id');
        }
        if ($stored->guest || !$this->own($stored->address)) {
            throw new DirectoryRefusal(DirectoryRefusal::FORBIDDEN, 'not an account of the organisation');
        }
        if ($stored->admin) {
            throw new DirectoryRefusal(DirectoryRefusal::PROTECTED, 'an administrator of the directory');
        }
        return $stored;
    }

    /** The account a key (an address or an id) finds, as Google gives it, or null (no account of that key). */
    private function read(string $instance, string $key): ?DirectoryAccount
    {
        [$status, $data] = $this->api->directory($instance, 'GET', 'users/'.rawurlencode($key));
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw self::unexpected($status, $data, 'the account');
        }
        return $this->toAccount($data);
    }

    private function readGroup(string $instance, string $key): ?DirectoryGroup
    {
        [$status, $data] = $this->api->directory($instance, 'GET', 'groups/'.rawurlencode($key));
        if ($status === 404) {
            return null;
        }
        if ($status !== 200) {
            throw self::unexpected($status, $data, 'the group');
        }
        $group = self::toGroup($data);
        return $group === null || !$this->own($group->address) ? null : $this->withSettings($instance, $group);
    }

    /** The group with whether its settings allow outside members (null when its settings cannot be found). */
    private function withSettings(string $instance, DirectoryGroup $group): DirectoryGroup
    {
        [$status, $data] = $this->api->settings($instance, 'GET', $group->address);
        if ($status === 404) {
            return $group;
        }
        if ($status !== 200) {
            throw self::unexpected($status, $data, 'the group\'s settings');
        }
        return self::withExternal($group, $data);
    }

    private function withExternalMembers(DirectoryGroup $group, bool $allow): DirectoryGroup
    {
        [$status, $data] = $this->api->settings(DirectoryApi::WRITE, 'PATCH', $group->address, ['allowExternalMembers' => $allow ? 'true' : 'false']);
        if ($status === 404) {
            throw new DirectoryRefusal(DirectoryRefusal::GONE, 'no such group');
        }
        if ($status !== 200) {
            throw self::unexpected($status, $data, 'the group\'s settings');
        }
        return self::withExternal($group, $data);
    }

    /** @param array<string,mixed> $settings */
    private static function withExternal(DirectoryGroup $group, array $settings): DirectoryGroup
    {
        $allow = $settings['allowExternalMembers'] ?? null;
        $allow = $allow === 'true' || $allow === true ? true : ($allow === 'false' || $allow === false ? false : null);
        return new DirectoryGroup($group->address, $group->name, $group->description, $group->aliases, $group->id, $allow);
    }

    /**
     * The account a write gave back, or the failure of its answer.
     *
     * @param array<string,mixed> $data
     */
    private function written(int $status, array $data, string $what): DirectoryAccount
    {
        self::done($status, $data, $what);
        return $this->toAccount($data) ?? throw new OutboundFailure(Outcome::uncertain("the directory's answer to $what is no account"));
    }

    /**
     * A write's answer: done (2xx), the account gone (404), or refused.
     *
     * @param array<string,mixed> $data
     */
    private static function done(int $status, array $data, string $what): void
    {
        if ($status === 404) {
            throw new DirectoryRefusal(DirectoryRefusal::GONE, 'no account of that id');
        }
        if ($status < 200 || $status > 299) {
            throw self::unexpected($status, $data, $what);
        }
    }

    /** @param array<string,mixed> $data */
    private function writtenGroup(int $status, array $data, string $what): DirectoryGroup
    {
        if ($status < 200 || $status > 299) {
            throw self::unexpected($status, $data, $what);
        }
        return self::toGroup($data) ?? throw new OutboundFailure(Outcome::uncertain("the directory's answer to $what is no group"));
    }

    /**
     * The port's account of Google's user resource, or null when it lacks an id or an address.
     *
     * @param array<string,mixed> $user
     */
    private function toAccount(array $user): ?DirectoryAccount
    {
        $id = Json::string($user['id'] ?? null);
        $address = strtolower(Json::string($user['primaryEmail'] ?? null));
        if (preg_match(DirectoryAccount::ID, $id) !== 1 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        $name = Json::objectAt($user['name'] ?? null);
        $created = Json::string($user['creationTime'] ?? null);
        try {
            $created = $created === '' ? null : new DateTimeImmutable($created);
        } catch (\Exception) {
            $created = null;
        }
        return new DirectoryAccount($id, $address, Json::string($name['givenName'] ?? null), Json::string($name['familyName'] ?? null),
            Json::string($name['fullName'] ?? null), self::aliases($user), ($user['suspended'] ?? false) === true,
            ($user['isAdmin'] ?? false) === true || ($user['isDelegatedAdmin'] ?? false) === true, ($user['isGuestUser'] ?? false) === true, $created);
    }

    /** @param array<string,mixed> $group */
    private static function toGroup(array $group): ?DirectoryGroup
    {
        $id = Json::string($group['id'] ?? null);
        $address = strtolower(Json::string($group['email'] ?? null));
        if (preg_match(DirectoryAccount::ID, $id) !== 1 || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        return new DirectoryGroup($address, mb_substr(Json::string($group['name'] ?? null), 0, 255), mb_substr(Json::string($group['description'] ?? null), 0, 4096),
            self::aliases($group), $id);
    }

    /**
     * The other addresses of a user or a group (`aliases` and `nonEditableAliases`), the valid ones.
     *
     * @param array<string,mixed> $data
     * @return list<string>
     */
    private static function aliases(array $data): array
    {
        $aliases = [];
        foreach (['aliases', 'nonEditableAliases'] as $field) {
            foreach (is_array($data[$field] ?? null) ? $data[$field] : [] as $alias) {
                if (is_string($alias) && strlen($alias) <= 254 && filter_var(strtolower(trim($alias)), FILTER_VALIDATE_EMAIL) !== false) {
                    $aliases[] = strtolower(trim($alias));
                }
            }
        }
        return array_values(array_unique($aliases));
    }

    private function own(string $address): bool
    {
        return in_array(DirectoryAddress::domain($address), $this->domains, true);
    }

    private function ownForWrite(string $address): void
    {
        if (!$this->own(DirectoryAddress::normalise($address))) {
            throw new DirectoryRefusal(DirectoryRefusal::FORBIDDEN, 'an address outside the organisation');
        }
    }

    /** @param array<string,mixed> $data */
    private static function missing(array $data, string $what): \Throwable
    {
        return str_contains(DirectoryApi::message($data), 'memberKey')
            ? new OutboundFailure(Outcome::permanent("$what: no account or group of that address"))
            : new DirectoryRefusal(DirectoryRefusal::GONE, 'no such group');
    }

    /** @param array<string,mixed> $data */
    private static function unexpected(int $status, array $data, string $what): OutboundFailure
    {
        return new OutboundFailure(Outcome::permanent("the directory refused $what ($status ".DirectoryApi::reason($data).')'));
    }
}
