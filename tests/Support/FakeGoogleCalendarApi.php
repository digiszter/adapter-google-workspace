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
 * The Google Calendar API in memory, behind the host's outbound port, as far as the adapter uses it: like the host, only
 * https under the allowlist, and the token stays a `{token…}` placeholder (the host puts it in). Events per calendar with
 * an etag that changes on every write; insert with a client id (409 when taken, a deleted one too); get (a deleted event
 * is still there, `cancelled`); a listing filtered by private extended properties and the time window (the end after
 * `timeMin`, the start before `timeMax`), without the deleted ones, paged by `maxResults`; patch (the given top-level
 * fields replace the stored ones, `start`/`end` and the private properties are merged with the stored ones and a null
 * removes; `date` and `dateTime` together is a 400; `If-Match` with another etag is a 412); delete (410 when gone,
 * `If-Match` too). {@see move()} moves an event to another calendar as Google does: a cancelled remainder without its
 * title, organizer and properties stays, its insert there is 409, its patch and delete 403. A listing's last page gives
 * a sync token; a listing with it gives the events changed since, deleted ones too (with a time window or a filter it is
 * a 400; after {@see expireSyncTokens()} a 410). A series is what a test puts: its master (with `recurrence`) and its
 * occurrences (with `recurringEventId`); `singleEvents=true` lists the occurrences, never the master, and a series'
 * `instances` are its occurrences (the deleted ones only with `showDeleted=true`; an unknown series 404). Every call is
 * kept; the next answers can be faults ({@see $faults}: a status with a body, or an outcome thrown as the host would).
 */
final class FakeGoogleCalendarApi implements OutboundHttp
{
    public const BASE = 'https://calendar.example.test/calendar/v3/';

    /** @var array<string,array<string,array<string,mixed>>> calendar → id → event */
    public array $events = [];
    /** @var list<array{function:string,instance:string,method:string,url:string,headers:array<string,string>,body:?array<string,mixed>}> */
    public array $calls = [];
    /** @var list<array{int,array<string,mixed>,array<string,string>}|Outcome> */
    public array $faults = [];
    /** @var list<string> the guests invited (an insert or patch with `sendUpdates=all`) */
    public array $invited = [];
    /** @var list<string> the guests told of their cancellation (taken off by a patch with `sendUpdates=all`) */
    public array $cancelled = [];
    /** @var array<string,array<string,true>> calendar → the ids moved away from it */
    private array $movedAway = [];
    private int $etag = 0;
    /** @var array<string,array<string,int>> calendar → id → the etag counter at its last change */
    private array $changed = [];
    private int $syncGeneration = 1;

    public function send(string $function, string $instance, string $method, string $url, array $headers = [], string $body = ''): ResponseInterface
    {
        if (!str_starts_with($url, self::BASE) || str_contains($url, '..')) {
            throw new OutboundFailure(Outcome::permanent('refused: not an https address of its allowlist'));
        }
        $decoded = $body === '' ? null : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $decoded = is_array($decoded) ? Json::object($decoded) : null;
        $this->calls[] = ['function' => $function, 'instance' => $instance, 'method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $decoded];
        $fault = array_shift($this->faults);
        if ($fault instanceof Outcome) {
            throw new OutboundFailure($fault);
        }
        [$status, $answer, $answerHeaders] = $fault ?? $this->respond($method, $url, $headers, $decoded);
        return new Response($status, ['Content-Type' => 'application/json'] + $answerHeaders, $answer === [] ? '' : (string) json_encode($answer));
    }

    /** @param array<string,mixed> $event an event as a person or another program stored it */
    public function put(string $calendar, array $event): void
    {
        $event['etag'] = '"'.(++$this->etag).'"';
        $event['status'] ??= 'confirmed';
        $event['organizer'] ??= ['email' => $calendar];
        $this->events[$calendar][Json::string($event['id'] ?? null)] = $event;
        $this->changed[$calendar][Json::string($event['id'] ?? null)] = $this->etag;
    }

    /** Every sync token given so far expires (Google's `fullSyncRequired`). */
    public function expireSyncTokens(): void
    {
        $this->syncGeneration++;
    }

    public function move(string $from, string $to, string $id): void
    {
        $event = $this->events[$from][$id];
        $this->events[$to][$id] = ['organizer' => ['email' => $to]] + $event;
        $this->events[$from][$id] = ['id' => $id, 'status' => 'cancelled', 'etag' => '"'.(++$this->etag).'"', 'start' => $event['start'], 'end' => $event['end']];
        $this->movedAway[$from][$id] = true;
        $this->changed[$from][$id] = $this->etag;
        $this->changed[$to][$id] = $this->etag;
    }

    /** @return list<string> the addresses called, in order */
    public function urls(): array
    {
        return array_map(static fn (array $c): string => $c['url'], $this->calls);
    }

    /** @return list<string> the methods and paths of the writes, in order */
    public function writes(): array
    {
        return array_values(array_map(static fn (array $c): string => $c['method'].' '.(string) parse_url($c['url'], PHP_URL_PATH),
            array_filter($this->calls, static fn (array $c): bool => $c['method'] !== 'GET')));
    }

    /** @return array<string,array<string,mixed>> the calendar's live events */
    public function live(string $calendar): array
    {
        return array_filter($this->events[$calendar] ?? [], static fn (array $e): bool => ($e['status'] ?? '') !== 'cancelled');
    }

    /**
     * @param array<string,string> $headers
     * @param ?array<string,mixed> $body
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function respond(string $method, string $url, array $headers, ?array $body): array
    {
        $path = substr((string) parse_url($url, PHP_URL_PATH), strlen((string) parse_url(self::BASE, PHP_URL_PATH)));
        $query = [];
        foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
            if ($pair !== '') {
                [$name, $value] = array_map('rawurldecode', explode('=', $pair, 2) + [1 => '']);
                $query[$name][] = $value;
            }
        }
        if (preg_match('~^calendars/([^/]+)/events(?:/([^/]+))?(/instances)?$~', $path, $m) !== 1) {
            return self::error(404, 'notFound');
        }
        $calendar = rawurldecode($m[1]);
        $id = isset($m[2]) ? rawurldecode($m[2]) : null;
        $this->events[$calendar] ??= [];
        $events = &$this->events[$calendar];
        if (($m[3] ?? '') !== '') {
            if ($method !== 'GET' || $id === null || !isset($events[$id]['recurrence'])) {
                return self::error(404, 'notFound');
            }
            $deleted = ($query['showDeleted'][0] ?? '') === 'true';
            $items = array_values(array_filter($events, static fn (array $e): bool => ($e['recurringEventId'] ?? null) === $id
                && ($deleted || ($e['status'] ?? '') !== 'cancelled')));
            return [200, ['kind' => 'calendar#events', 'items' => $items], []];
        }
        $match = $headers['If-Match'] ?? null;
        if ($method === 'GET' && $id === null) {
            return $this->listing($calendar, $events, $query);
        }
        if ($method === 'GET') {
            return isset($events[$id]) ? [200, $events[$id], []] : self::error(404, 'notFound');
        }
        if ($method === 'POST' && $id === null && $body !== null) {
            $new = Json::string($body['id'] ?? null);
            $new = $new === '' ? 'x'.(++$this->etag) : $new;
            if (isset($events[$new])) {
                return self::error(409, 'duplicate');
            }
            $this->invite($query, $body);
            $this->put($calendar, $body + ['id' => $new]);
            return [200, $events[$new], []];
        }
        if ($id === null || !isset($events[$id])) {
            return self::error(404, 'notFound');
        }
        if (isset($this->movedAway[$calendar][$id])) {
            return self::error(403, 'forbidden');
        }
        if ($match !== null && $match !== ($events[$id]['etag'] ?? null)) {
            return self::error(412, 'conditionNotMet');
        }
        if ($method === 'PATCH' && $body !== null) {
            $stored = $events[$id];
            foreach (['start', 'end'] as $edge) {
                if (is_array($body[$edge] ?? null)) {
                    $merged = array_filter(Json::object($body[$edge]) + Json::objectAt($stored[$edge] ?? null), static fn (mixed $v): bool => $v !== null);
                    if (isset($merged['date'], $merged['dateTime'])) {
                        return self::error(400, 'invalid');
                    }
                    $body[$edge] = $merged;
                }
            }
            $properties = Json::objectAt($body['extendedProperties'] ?? null);
            if (is_array($properties['private'] ?? null)) {
                $body['extendedProperties'] = ['private' => array_filter(Json::object($properties['private'])
                    + Json::strings(Json::objectAt($stored['extendedProperties'] ?? null)['private'] ?? null), static fn (mixed $v): bool => $v !== null)];
            }
            if (array_key_exists('colorId', $body) && $body['colorId'] === null) {
                unset($body['colorId'], $stored['colorId']);
            }
            $this->invite($query, $body);
            if (($query['sendUpdates'][0] ?? 'none') === 'all' && is_array($body['attendees'] ?? null)) {
                $emails = static fn (mixed $list): array => array_map(static fn (mixed $g): string => Json::string(Json::objectAt($g)['email'] ?? null), is_array($list) ? $list : []);
                array_push($this->cancelled, ...array_values(array_diff($emails($stored['attendees'] ?? null), $emails($body['attendees']))));
            }
            $this->put($calendar, $body + $stored);
            return [200, $events[$id], []];
        }
        if ($method === 'DELETE') {
            if (($events[$id]['status'] ?? '') === 'cancelled') {
                return self::error(410, 'deleted');
            }
            $events[$id]['status'] = 'cancelled';
            $events[$id]['etag'] = '"'.(++$this->etag).'"';
            $this->changed[$calendar][$id] = $this->etag;
            return [204, [], []];
        }
        return self::error(400, 'invalid');
    }

    /**
     * @param array<string,array<string,mixed>> $events
     * @param array<string,list<string>> $query
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private function listing(string $calendar, array $events, array $query): array
    {
        $since = null;
        if (isset($query['syncToken'][0])) {
            if (isset($query['timeMin']) || isset($query['timeMax']) || isset($query['privateExtendedProperty'])) {
                return self::error(400, 'invalid');
            }
            if (preg_match('/^sync\.(\d+)\.(\d+)$/', $query['syncToken'][0], $m) !== 1 || (int) $m[1] !== $this->syncGeneration) {
                return self::error(410, 'fullSyncRequired');
            }
            $since = (int) $m[2];
        }
        $changed = $this->changed[$calendar] ?? [];
        $items = array_values(array_filter($events, static function (array $e) use ($query, $since, $changed): bool {
            if (($query['singleEvents'][0] ?? '') === 'true' && isset($e['recurrence'])) {
                return false;
            }
            if ($since !== null) {
                return ($changed[Json::string($e['id'] ?? null)] ?? 0) > $since;
            }
            $private = Json::strings(Json::objectAt($e['extendedProperties'] ?? null)['private'] ?? null);
            foreach ($query['privateExtendedProperty'] ?? [] as $filter) {
                [$name, $value] = explode('=', $filter, 2) + [1 => ''];
                if (($private[$name] ?? null) !== $value) {
                    return false;
                }
            }
            return ($e['status'] ?? '') !== 'cancelled'
                && (!isset($query['timeMin'][0]) || self::moment(Json::objectAt($e['end'] ?? null)) > strtotime($query['timeMin'][0]))
                && (!isset($query['timeMax'][0]) || self::moment(Json::objectAt($e['start'] ?? null)) < strtotime($query['timeMax'][0]));
        }));
        $size = (int) ($query['maxResults'][0] ?? 250);
        $offset = (int) ($query['pageToken'][0] ?? 0);
        $page = array_slice($items, $offset, $size);
        return [200, ['kind' => 'calendar#events', 'items' => $page] + ($offset + $size < count($items) ? ['nextPageToken' => (string) ($offset + $size)]
            : ['nextSyncToken' => 'sync.'.$this->syncGeneration.'.'.$this->etag]), []];
    }

    /**
     * @param array<string,list<string>> $query
     * @param array<string,mixed> $body
     */
    private function invite(array $query, array $body): void
    {
        if (($query['sendUpdates'][0] ?? 'none') === 'all') {
            foreach (is_array($body['attendees'] ?? null) ? $body['attendees'] : [] as $guest) {
                $this->invited[] = Json::string(Json::objectAt($guest)['email'] ?? null);
            }
        }
    }

    /** @param array<string,mixed> $edge */
    private static function moment(array $edge): int
    {
        if (is_string($edge['date'] ?? null)) {
            return (int) strtotime($edge['date'].'T00:00:00 UTC');
        }
        if (!is_string($edge['dateTime'] ?? null)) {
            return 0;
        }
        $zone = Json::string($edge['timeZone'] ?? null);
        return (new \DateTimeImmutable($edge['dateTime'], new \DateTimeZone($zone === '' ? 'UTC' : $zone)))->getTimestamp();
    }

    /** @return array{int,array<string,mixed>,array<string,string>} */
    private static function error(int $status, string $reason): array
    {
        return [$status, ['error' => ['code' => $status, 'errors' => [['reason' => $reason]], 'message' => $reason]], []];
    }
}
