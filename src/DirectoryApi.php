<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

use SchoolOs\ModuleApi\ExternalDirectory\DirectoryProvider;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;

/**
 * The Admin SDK Directory API and the Groups Settings API, only through the host's outbound port: the binding's
 * allowlist, its timeout and its token are the host's (`Authorization: Bearer {token:<administrator>}`, or `{token}` when
 * the service account acts as itself; the host signs and trades the service account's key, the adapter never holds the
 * key or the token).
 *
 * Every call names the binding instance of its scope ({@see READ}, {@see WRITE}, {@see CREDENTIALS}): the installation
 * binds each with its own credential and its own Google scopes, so a read never goes out with a write token. It answers
 * with the status and the decoded body; the faults that are no answer of the directory become an {@see OutboundFailure}:
 * a rate limit (429, a 403 `rateLimitExceeded`, `userRateLimitExceeded` or `quotaExceeded`), a refused token (401) and
 * an overloaded API (5xx) of a read are transient, a 5xx of a write is uncertain (it may have been stored), a read whose
 * answer was lost is transient (reading again changes nothing), a malformed request (400) is permanent. The other
 * answers (403, 404, 409) are the caller's to read.
 */
final class DirectoryApi
{
    public const READ = 'read';
    public const WRITE = 'write';
    public const CREDENTIALS = 'credentials';

    /** At most this many pages of a listing. */
    public const MAX_PAGES = 20;
    /** A page of accounts (the API's maximum). */
    public const USER_PAGE = 500;
    /** A page of a group's members (the API's maximum). */
    public const MEMBER_PAGE = 200;

    private const RATE_LIMITS = ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'];

    public function __construct(
        private readonly OutboundHttp $http,
        private readonly string $directoryUrl,
        private readonly string $settingsUrl,
        private readonly string $administrator = '',
    ) {
    }

    /**
     * A call of the Directory API (`users…`, `groups…`).
     *
     * @param array<string,string> $query
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>}
     * @throws OutboundFailure
     */
    public function directory(string $instance, string $method, string $path, array $query = [], ?array $body = null): array
    {
        return $this->call($instance, $method, $this->directoryUrl.$path, $query, $body);
    }

    /**
     * A call of the Groups Settings API for the group's address.
     *
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>}
     * @throws OutboundFailure
     */
    public function settings(string $instance, string $method, string $group, ?array $body = null): array
    {
        return $this->call($instance, $method, $this->settingsUrl.rawurlencode($group), ['alt' => 'json'], $body);
    }

    /**
     * Every item of a listing, page by page (at most {@see MAX_PAGES}).
     *
     * @param array<string,string> $query
     * @return ?list<array<string,mixed>> null: the listed object is not there (404)
     * @throws OutboundFailure
     */
    public function list(string $instance, string $path, string $field, int $size, array $query = []): ?array
    {
        $items = [];
        $token = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            [$status, $data] = $this->directory($instance, 'GET', $path, $query + ['maxResults' => (string) $size] + ($token === null ? [] : ['pageToken' => $token]));
            if ($status === 404) {
                return null;
            }
            if ($status !== 200) {
                throw new OutboundFailure(Outcome::permanent("the directory could not be listed ($status ".self::reason($data).')'));
            }
            foreach (is_array($data[$field] ?? null) ? $data[$field] : [] as $item) {
                if (is_array($item)) {
                    $items[] = Json::object($item);
                }
            }
            $token = is_string($data['nextPageToken'] ?? null) && $data['nextPageToken'] !== '' ? $data['nextPageToken'] : null;
            if ($token === null) {
                return $items;
            }
        }
        throw new OutboundFailure(Outcome::permanent('the listing has more than '.(self::MAX_PAGES * $size).' items'));
    }

    /**
     * @param array<string,string> $query
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>}
     * @throws OutboundFailure
     */
    private function call(string $instance, string $method, string $url, array $query, ?array $body): array
    {
        $headers = ['Authorization' => 'Bearer '.($this->administrator === '' ? '{token}' : '{token:'.$this->administrator.'}'), 'Accept' => 'application/json'];
        $payload = '';
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $url .= $query === [] ? '' : '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        try {
            $response = $this->http->send(DirectoryProvider::FUNCTION, $instance, $method, $url, $headers, $payload);
        } catch (OutboundFailure $e) {
            // a read whose answer was lost changed nothing: it may be asked again
            throw $method === 'GET' && $e->outcome->kind === Outcome::UNCERTAIN ? new OutboundFailure(Outcome::transient($e->outcome->reason)) : $e;
        }
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $data = is_array($decoded) ? Json::object($decoded) : [];
        $reason = self::reason($data);
        $retryAfter = ctype_digit($response->getHeaderLine('Retry-After')) ? (int) $response->getHeaderLine('Retry-After') : null;
        if ($status === 429 || $status === 401 || ($status === 403 && in_array($reason, self::RATE_LIMITS, true))) {
            throw new OutboundFailure(Outcome::transient("the directory API is limiting or refused the token ($status $reason)", $retryAfter));
        }
        if ($status >= 500) {
            throw new OutboundFailure($method === 'GET'
                ? Outcome::transient("the directory API did not answer ($status)", $retryAfter)
                : Outcome::uncertain("the directory API failed during a write ($status)"));
        }
        if ($status === 400 || ($status >= 300 && $status < 400) || $status > 409) {
            throw new OutboundFailure(Outcome::permanent("the directory API refused the request ($status $reason)"));
        }
        return [$status, $data];
    }

    /**
     * The error's reason code (`notFound`, `duplicate`, `rateLimitExceeded`…), or ''.
     *
     * @param array<string,mixed> $data
     */
    public static function reason(array $data): string
    {
        $error = Json::objectAt($data['error'] ?? null);
        $errors = is_array($error['errors'] ?? null) ? $error['errors'] : [];
        $first = Json::objectAt($errors[0] ?? null);
        $reason = $first['reason'] ?? ($error['status'] ?? '');
        return is_string($reason) && preg_match('/^[A-Za-z_]{1,64}$/', $reason) === 1 ? $reason : '';
    }

    /**
     * The error's message (Google names the missing key in it: `Resource Not Found: groupKey`), or ''.
     *
     * @param array<string,mixed> $data
     */
    public static function message(array $data): string
    {
        return Json::string(Json::objectAt($data['error'] ?? null)['message'] ?? null);
    }
}
