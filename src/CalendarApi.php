<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

use SchoolOs\ModuleApi\ExternalCalendar\CalendarProvider;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarRef;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;

/**
 * The Google Calendar API, only through the host's outbound port: the binding's allowlist, its timeout and its token are
 * the host's (`Authorization: Bearer {token}`, or `{token:<account>}` for a person's calendar and for the shared
 * calendars' acting account: the host signs and trades the service account's key; the adapter never holds the key or
 * the token). It answers with the status and the decoded body; the faults that are no answer of the calendar become an
 * {@see OutboundFailure}: a rate limit (429, a 403 `rateLimitExceeded`), a refused token (401) and an overloaded API
 * (5xx) of a read are transient, a 5xx of a write is uncertain (it may have been stored), a malformed request (400) is
 * permanent. The other answers (403, 404, 409, 410, 412) are the caller's to read.
 */
final class CalendarApi
{
    /**
     * At most this many pages of a listing (of {@see PAGE} events each): a guard against a listing that never ends, far
     * above any school calendar (a long-running shared calendar, an endless series' occurrences).
     */
    public const MAX_PAGES = 400;
    public const PAGE = 250;
    private const RATE_LIMITS = ['rateLimitExceeded', 'userRateLimitExceeded', 'quotaExceeded'];

    public function __construct(
        private readonly OutboundHttp $http,
        private readonly string $baseUrl,
        private readonly string $instance,
        private readonly string $sharedAccount = '',
    ) {
    }

    /** The calendar's events path. */
    public function events(CalendarRef $calendar, string $id = ''): string
    {
        return 'calendars/'.rawurlencode($calendar->id).'/events'.($id === '' ? '' : '/'.rawurlencode($id));
    }

    /**
     * @param array<string,string|list<string>> $query
     * @param array<string,string> $headers
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>}
     * @throws OutboundFailure
     */
    public function call(CalendarRef $calendar, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): array
    {
        $account = $calendar->kind === CalendarRef::PERSONAL ? $calendar->id : $this->sharedAccount;
        $headers = ['Authorization' => 'Bearer '.($account === '' ? '{token}' : '{token:'.$account.'}'), 'Accept' => 'application/json'] + $headers;
        $payload = '';
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $payload = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $url = $this->baseUrl.$path.($query === [] ? '' : '?'.self::query($query));
        $response = $this->http->send(CalendarProvider::FUNCTION, $this->instance, $method, $url, $headers, $payload);
        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getBody(), true);
        $data = [];
        foreach (is_array($decoded) ? $decoded : [] as $name => $value) {
            $data[(string) $name] = $value;
        }
        $reason = self::reason($data);
        $retryAfter = ctype_digit($response->getHeaderLine('Retry-After')) ? (int) $response->getHeaderLine('Retry-After') : null;
        if ($status === 429 || $status === 401 || ($status === 403 && in_array($reason, self::RATE_LIMITS, true))) {
            throw new OutboundFailure(Outcome::transient("the calendar API is limiting or refused the token ($status $reason)", $retryAfter));
        }
        if ($status >= 500) {
            throw new OutboundFailure($method === 'GET'
                ? Outcome::transient("the calendar API did not answer ($status)", $retryAfter)
                : Outcome::uncertain("the calendar API failed during a write ($status)"));
        }
        if ($status === 400 || ($status >= 300 && $status < 400) || $status > 412) {
            throw new OutboundFailure(Outcome::permanent("the calendar API refused the request ($status $reason)"));
        }
        return [$status, $data];
    }

    /**
     * Every event of a listing, page by page (at most {@see MAX_PAGES}).
     *
     * @param array<string,string|list<string>> $query
     * @return list<array<string,mixed>>
     * @throws OutboundFailure
     */
    public function list(CalendarRef $calendar, array $query): array
    {
        [$status, $items] = $this->pages($calendar, $query);
        if ($status !== 200) {
            throw new OutboundFailure(Outcome::permanent("the calendar's events could not be listed ($status)"));
        }
        return $items;
    }

    /**
     * Every occurrence of a series as stored, the cancelled ones too; none (an unknown series): [].
     *
     * @return list<array<string,mixed>>
     * @throws OutboundFailure
     */
    public function instances(CalendarRef $calendar, string $seriesId): array
    {
        [$status, $items] = $this->pages($calendar, ['showDeleted' => 'true'], $this->events($calendar, $seriesId).'/instances');
        if ($status === 404 || $status === 410) {
            return [];
        }
        if ($status !== 200) {
            throw new OutboundFailure(Outcome::permanent("the series' occurrences could not be listed ($status)"));
        }
        return $items;
    }

    /**
     * A listing and the sync token after it (`nextSyncToken`, given with the last page): with `syncToken` in the query,
     * the events changed since that token, deleted ones too. An expired token is a 410 (`fullSyncRequired`): the status is
     * returned, the caller starts again without it.
     *
     * @param array<string,string|list<string>> $query
     * @return array{int,list<array<string,mixed>>,string} the status, the events and the next sync token
     * @throws OutboundFailure
     */
    public function sync(CalendarRef $calendar, array $query): array
    {
        [$status, $items, $next] = $this->pages($calendar, $query);
        if ($status !== 200 && $status !== 410) {
            throw new OutboundFailure(Outcome::permanent("the calendar's changes could not be listed ($status)"));
        }
        if ($status === 200 && $next === '') {
            throw new OutboundFailure(Outcome::permanent('the calendar API gave no sync token after the listing'));
        }
        return [$status, $items, $next];
    }

    /**
     * @param array<string,string|list<string>> $query
     * @return array{int,list<array<string,mixed>>,string} the status (the first one other than 200), the events, the sync token
     * @throws OutboundFailure
     */
    private function pages(CalendarRef $calendar, array $query, ?string $path = null): array
    {
        $items = [];
        $token = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            [$status, $data] = $this->call($calendar, 'GET', $path ?? $this->events($calendar),
                $query + ['maxResults' => (string) self::PAGE] + ($token === null ? [] : ['pageToken' => $token]));
            if ($status !== 200) {
                return [$status, [], ''];
            }
            foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
                if (is_array($item)) {
                    $items[] = Json::object($item);
                }
            }
            $token = is_string($data['nextPageToken'] ?? null) && $data['nextPageToken'] !== '' ? $data['nextPageToken'] : null;
            if ($token === null) {
                return [200, $items, Json::string($data['nextSyncToken'] ?? null)];
            }
        }
        throw new OutboundFailure(Outcome::permanent('the listing has more than '.(self::MAX_PAGES * self::PAGE).' events'));
    }

    /** @param array<string,mixed> $data */
    public static function reason(array $data): string
    {
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        $errors = is_array($error['errors'] ?? null) ? $error['errors'] : [];
        $first = is_array($errors[0] ?? null) ? $errors[0] : [];
        $reason = $first['reason'] ?? ($error['status'] ?? '');
        return is_string($reason) && preg_match('/^[A-Za-z_]{1,64}$/', $reason) === 1 ? $reason : '';
    }

    /** @param array<string,string|list<string>> $query a repeated parameter as a list */
    private static function query(array $query): string
    {
        $parts = [];
        foreach ($query as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $one) {
                $parts[] = rawurlencode($name).'='.rawurlencode($one);
            }
        }
        return implode('&', $parts);
    }
}
