<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use SchoolOs\ModuleApi\ExternalCalendar\Attendee;
use SchoolOs\ModuleApi\ExternalCalendar\BoundEvents;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarChanges;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarEvent;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarProvider;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarRef;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarRefusal;
use SchoolOs\ModuleApi\Integration\BoundInstance;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\OutboundHttp;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOs\ModuleApi\InvalidInput;
use SchoolOs\ModuleApi\Settings\Settings;

/**
 * The `core.calendar` provider on Google Calendar ({@see CalendarProvider}; the mapping: {@see EventMapping}, the calls:
 * {@see CalendarApi}). A shared calendar is addressed by its id, a person's calendar by their address (written in their
 * name through the token grant's delegation).
 *
 * - create: the event goes in at its derived id; if the id is taken (409), the event there is read: the owner's own
 *   event of the key (a cancelled one too), or another writer's event of the key ({@see EventMapping::ownership()}),
 *   is taken over and written again without notifying anyone; anything else there is refused (`forbidden`), and the
 *   remains of a moved event are `gone`;
 * - update and delete: only an event at its owner's and key's id; the event is read first (its owner, its version, the
 *   properties to remove), and the write is conditional on the etag (412: `conflict`);
 * - a write to a calendar outside `writable` is refused before any request;
 * - the guests are told only with `$notify` and someone to tell (`sendUpdates=all`): the guests written are invited, the
 *   ones taken off get a cancellation; a delete never notifies; a write of the guests keeps what the calendar knows of
 *   each guest (name, answer, optional, comment) and the guests the host is not given;
 * - changes: the first call lists the live events from `$from` on (one occurrence each, as the other listings) and its
 *   cursor is Google's sync token; a later one lists what changed since (a deleted event cancelled); an expired token
 *   (410) is `cursor_expired`;
 * - series: the series' event at its id with its rule; an id that is no series is null;
 * - bound events ({@see BoundEvents}): an event the host names by its id, its owner's or not; a write patches only the
 *   named fields and the host's properties given (its owner, key and other properties stay), conditional on its etag, and
 *   brings a cancelled one back; a delete never notifies, and an event already gone is no fault; a series' occurrences
 *   are its `instances`, the cancelled ones too.
 */
final class GoogleCalendarProvider implements CalendarProvider, BoundEvents
{
    private readonly CalendarApi $api;
    private readonly EventMapping $mapping;
    /** @var list<string> */
    private readonly array $writable;

    /** @param BoundInstance $bound the `core.calendar` instance the host built it for: its calls go out under its binding */
    public function __construct(OutboundHttp $http, Settings $settings, BoundInstance $bound, private readonly LoggerInterface $log)
    {
        $this->api = new CalendarApi($http, $settings->string('api_url'), $bound->instance, $settings->string('shared_account'));
        $zone = $settings->string('zone');
        $this->mapping = new EventMapping(in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC', $settings->string('id_namespace'),
            $settings->string('legacy_marker'), $settings->string('muted_color'), $settings->string('strong_color'));
        $writable = $settings->get('writable');
        $this->writable = array_values(array_filter(is_array($writable) ? $writable : [], 'is_string'));
    }

    public function managed(CalendarRef $calendar, string $owner, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $events = [];
        foreach ($this->api->list($calendar, ['privateExtendedProperty' => EventMapping::OWNER.'='.$owner, 'singleEvents' => 'true'] + self::window($from, $to)) as $stored) {
            $ownership = $this->mapping->ownership($stored);
            $event = $ownership !== null && $ownership[0] === $owner ? $this->mapping->event($stored, $ownership) : null;
            if ($event !== null && $event->isLive()) {
                $events[] = $event;
            }
        }
        return $events;
    }

    public function events(CalendarRef $calendar, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $events = [];
        $skipped = 0;
        foreach ($this->api->list($calendar, ['singleEvents' => 'true'] + self::window($from, $to)) as $stored) {
            $event = $this->mapping->event($stored, $this->mapping->ownership($stored));
            if ($event === null) {
                $skipped++;
            } elseif ($event->isLive()) {
                $events[] = $event;
            }
        }
        if ($skipped > 0) {
            $this->log->info('Calendar events without a usable time were skipped', ['count' => $skipped]);
        }
        return $events;
    }

    public function find(CalendarRef $calendar, string $owner, string $key): ?CalendarEvent
    {
        $stored = $this->stored($calendar, $this->mapping->id($owner, $key));
        if ($stored === null) {
            return null;
        }
        if (EventMapping::movedAway($stored)) {
            return $this->mapping->event($stored, [$owner, $key]);
        }
        $ownership = $this->mapping->ownership($stored, $owner, $key);
        return $ownership === [$owner, $key] ? $this->mapping->event($stored, $ownership) : null;
    }

    public function create(CalendarRef $calendar, CalendarEvent $event, bool $notify): CalendarEvent
    {
        [$owner, $key] = $this->writableEvent($calendar, $event);
        $id = $this->mapping->id($owner, $key);
        $body = ['id' => $id] + $this->mapping->fields($event, CalendarEvent::FIELDS, false)
            + ['extendedProperties' => ['private' => array_filter($this->mapping->properties($event), static fn (?string $v): bool => $v !== null)]];
        [$status, $data] = $this->api->call($calendar, 'POST', $this->api->events($calendar), ['sendUpdates' => self::updates($event, $notify)], $body);
        if ($status === 200) {
            return $this->read($data, [$owner, $key]);
        }
        if ($status !== 409) {
            throw $this->refusal($status, 'create');
        }
        // the id is taken: the owner's event of the key (a cancelled one too) or another writer's is taken over, nothing else
        $stored = $this->stored($calendar, $id);
        if ($stored === null) {
            throw new OutboundFailure(Outcome::transient('the event\'s id is taken, but no event is there (yet)'));
        }
        if (EventMapping::movedAway($stored)) {
            throw new CalendarRefusal(CalendarRefusal::GONE, 'the event was moved to another calendar');
        }
        if ($this->mapping->ownership($stored, $owner, $key) !== [$owner, $key]) {
            throw new CalendarRefusal(CalendarRefusal::FORBIDDEN, 'another event holds the key\'s id');
        }
        if (!isset(EventMapping::private($stored)[EventMapping::OWNER])) {
            // another writer's event: the guests added in the calendar stay, as they would on an event made here
            $event = $event->with(['attendees' => self::joined($this->mapping->event($stored, [$owner, $key])->attendees ?? [], $event->attendees)]);
        }
        return $this->patch($calendar, $id, $stored, $event, CalendarEvent::FIELDS, false, true);
    }

    public function update(CalendarRef $calendar, CalendarEvent $event, array $fields, bool $notify): CalendarEvent
    {
        [$owner, $key] = $this->writableEvent($calendar, $event);
        $stored = $this->ownStored($calendar, $event, $owner, $key);
        if ($event->version !== null && Json::string($stored['etag'] ?? null) !== $event->version) {
            throw new CalendarRefusal(CalendarRefusal::CONFLICT, 'the event changed since it was read');
        }
        return $this->patch($calendar, (string) $event->id, $stored, $event, $fields, $notify, false);
    }

    public function delete(CalendarRef $calendar, CalendarEvent $event): void
    {
        [$owner, $key] = $this->writableEvent($calendar, $event);
        $stored = $event->id === $this->mapping->id($owner, $key) ? $this->stored($calendar, $event->id) : null;
        if ($stored === null || ($stored['status'] ?? null) === 'cancelled' && !EventMapping::movedAway($stored)) {
            if ($event->id !== $this->mapping->id($owner, $key)) {
                throw new CalendarRefusal(CalendarRefusal::FORBIDDEN, 'not the owner\'s event of the key');
            }
            return;   // already gone: no fault
        }
        $stored = $this->ownStored($calendar, $event, $owner, $key, $stored);
        $etag = Json::string($stored['etag'] ?? null);
        if ($event->version !== null && $etag !== $event->version) {
            throw new CalendarRefusal(CalendarRefusal::CONFLICT, 'the event changed since it was read');
        }
        [$status] = $this->api->call($calendar, 'DELETE', $this->api->events($calendar, (string) $event->id), ['sendUpdates' => 'none'], null,
            $etag === '' ? [] : ['If-Match' => $etag]);
        if (!in_array($status, [200, 204, 404, 410], true)) {
            throw $this->refusal($status, 'delete');
        }
    }

    /** @throws CalendarRefusal|OutboundFailure */
    public function changes(CalendarRef $calendar, ?string $cursor, DateTimeImmutable $from): CalendarChanges
    {
        // Google takes no time window or filter beside a sync token; `singleEvents` stays as in the first listing
        [$status, $items, $next] = $this->api->sync($calendar, ['singleEvents' => 'true']
            + ($cursor === null ? ['timeMin' => $from->format(DATE_RFC3339)] : ['syncToken' => $cursor]));
        if ($status === 410) {
            throw new CalendarRefusal($cursor === null ? CalendarRefusal::GONE : CalendarRefusal::CURSOR_EXPIRED,
                $cursor === null ? 'the calendar is not there' : 'the calendar needs a full listing again');
        }
        $events = [];
        $skipped = 0;
        foreach ($items as $stored) {
            $event = $this->mapping->change($stored);
            if ($event === null) {
                $skipped++;
            } elseif ($cursor !== null || $event->isLive()) {
                $events[] = $event;
            }
        }
        if ($skipped > 0) {
            $this->log->info('Changed calendar events without a usable id or time were skipped', ['count' => $skipped]);
        }
        return new CalendarChanges($events, $next);
    }

    /** @throws CalendarRefusal|OutboundFailure */
    public function series(CalendarRef $calendar, string $seriesId): ?CalendarEvent
    {
        $stored = $this->stored($calendar, $seriesId);
        if ($stored === null || ($stored['status'] ?? null) === 'cancelled') {
            return null;
        }
        $event = $this->mapping->event($stored, $this->mapping->ownership($stored));
        if ($event === null) {
            return null;
        }
        try {
            $recurrence = $this->mapping->recurrence($stored, $event->start);
        } catch (InvalidInput $e) {
            throw new OutboundFailure(Outcome::permanent('the series cannot be read: '.$e->getMessage()));
        }
        return $recurrence === null ? null : $event->with(['recurrence' => $recurrence]);
    }

    /** @throws CalendarRefusal|OutboundFailure */
    public function bound(CalendarRef $calendar, string $id): ?CalendarEvent
    {
        $stored = $this->stored($calendar, $id);
        if ($stored === null) {
            // an occurrence Google keeps no more of (its series cut): cancelled, naming its series and original start
            return EventMapping::instance($id) === null ? null : $this->mapping->bound(['status' => 'cancelled'], $id);
        }
        return $this->mapping->bound($stored, $id);
    }

    /** @throws CalendarRefusal|OutboundFailure */
    public function writeBound(CalendarRef $calendar, CalendarEvent $event, array $fields, bool $notify): CalendarEvent
    {
        $id = $this->boundId($calendar, $event);
        $stored = $this->stored($calendar, $id) ?? throw new CalendarRefusal(CalendarRefusal::GONE, 'the event is not in the calendar');
        $occurrence = EventMapping::instance($id) !== null || Json::string($stored['recurringEventId'] ?? null) !== '';
        if (!$occurrence && EventMapping::movedAway($stored)) {
            throw new CalendarRefusal(CalendarRefusal::GONE, 'the event was moved to another calendar');
        }
        $etag = Json::string($stored['etag'] ?? null);
        if ($event->version !== null && $etag !== $event->version) {
            throw new CalendarRefusal(CalendarRefusal::CONFLICT, 'the event changed since it was read');
        }
        $private = [];
        foreach ($event->properties as $name => $value) {
            $private[EventMapping::PROPERTY.$name] = $value;
        }
        $body = $this->mapping->fields($event, $fields, true) + ($private === [] ? [] : ['extendedProperties' => ['private' => $private]]);
        if (in_array(CalendarEvent::ATTENDEES, $fields, true)) {
            $body['attendees'] = $this->mapping->guestsOver($event->attendees, $stored);
        }
        $revive = ($stored['status'] ?? null) === 'cancelled';
        if ($revive) {
            $body['status'] = 'confirmed';
        }
        [$status, $data] = $this->api->call($calendar, 'PATCH', $this->api->events($calendar, $id),
            ['sendUpdates' => in_array(CalendarEvent::ATTENDEES, $fields, true) ? self::updates($event, $notify, $stored) : 'none'], $body,
            $etag === '' ? [] : ['If-Match' => $etag]);
        if ($status === 200) {
            return $this->mapping->bound($data, $id) ?? throw new OutboundFailure(Outcome::uncertain('the calendar API\'s answer to a write is no event'));
        }
        throw $this->refusal($status, 'update');   // a moved event was refused above, before the write
    }

    /** @throws CalendarRefusal|OutboundFailure */
    public function deleteBound(CalendarRef $calendar, CalendarEvent $event): void
    {
        $id = $this->boundId($calendar, $event);
        [$status] = $this->api->call($calendar, 'DELETE', $this->api->events($calendar, $id), ['sendUpdates' => 'none']);
        if (in_array($status, [200, 204, 404, 410], true)) {
            return;   // deleted, or already gone: no fault
        }
        if ($status === 403 && EventMapping::movedAway($this->stored($calendar, $id) ?? [])) {
            throw new CalendarRefusal(CalendarRefusal::GONE, 'the event was moved to another calendar');
        }
        throw $this->refusal($status, 'delete');
    }

    /** @throws CalendarRefusal|OutboundFailure */
    public function occurrences(CalendarRef $calendar, string $seriesId): array
    {
        $events = [];
        foreach ($this->api->instances($calendar, $seriesId) as $stored) {
            $event = $this->mapping->bound($stored, Json::string($stored['id'] ?? null));
            if ($event !== null) {
                $events[] = $event;
            }
        }
        return $events;
    }

    /**
     * The id of a bound event to write, in a calendar it may write (refused before any request otherwise).
     */
    private function boundId(CalendarRef $calendar, CalendarEvent $event): string
    {
        if (!$this->mayWrite($calendar)) {
            throw new CalendarRefusal(CalendarRefusal::FORBIDDEN, 'the installation does not allow writing this calendar');
        }
        if ($event->id === null) {
            throw new CalendarRefusal(CalendarRefusal::GONE, 'a bound event is named by its id');
        }
        return $event->id;
    }

    /**
     * Writes the named fields and the host's properties over the stored event, conditional on its etag.
     *
     * @param array<string,mixed> $stored
     * @param list<string> $fields
     */
    private function patch(CalendarRef $calendar, string $id, array $stored, CalendarEvent $event, array $fields, bool $notify, bool $revive): CalendarEvent
    {
        $body = $this->mapping->fields($event, $fields, true) + ['extendedProperties' => ['private' => $this->mapping->properties($event, $stored)]];
        if (in_array(CalendarEvent::ATTENDEES, $fields, true)) {
            $body['attendees'] = $this->mapping->guestsOver($event->attendees, $stored);
        }
        if ($revive) {
            $body['status'] = 'confirmed';
        }
        $etag = Json::string($stored['etag'] ?? null);
        [$status, $data] = $this->api->call($calendar, 'PATCH', $this->api->events($calendar, $id),
            ['sendUpdates' => $revive ? 'none' : self::updates($event, $notify, $stored)], $body, $etag === '' ? [] : ['If-Match' => $etag]);
        if ($status === 200) {
            return $this->read($data, [(string) $event->owner, (string) $event->key]);
        }
        if ($status === 403 && EventMapping::movedAway($this->stored($calendar, $id) ?? [])) {
            throw new CalendarRefusal(CalendarRefusal::GONE, 'the event was moved to another calendar');
        }
        throw $this->refusal($status, 'update');
    }

    /**
     * The stored owner's event a write names (at its owner's and key's id, theirs).
     *
     * @param ?array<string,mixed> $stored read already
     * @return array<string,mixed>
     */
    private function ownStored(CalendarRef $calendar, CalendarEvent $event, string $owner, string $key, ?array $stored = null): array
    {
        if ($event->id !== $this->mapping->id($owner, $key)) {
            throw new CalendarRefusal(CalendarRefusal::FORBIDDEN, 'not the owner\'s event of the key');
        }
        $stored ??= $this->stored($calendar, $event->id);
        if ($stored === null) {
            throw new CalendarRefusal(CalendarRefusal::GONE, 'the event is not in the calendar');
        }
        if (EventMapping::movedAway($stored)) {
            throw new CalendarRefusal(CalendarRefusal::GONE, 'the event was moved to another calendar');
        }
        if ($this->mapping->ownership($stored, $owner, $key) !== [$owner, $key]) {
            throw new CalendarRefusal(CalendarRefusal::FORBIDDEN, 'not the owner\'s event of the key');
        }
        return $stored;
    }

    /**
     * The owner and key of an event to write, in a calendar it may write.
     *
     * @return array{string,string}
     */
    private function writableEvent(CalendarRef $calendar, CalendarEvent $event): array
    {
        if (!$this->mayWrite($calendar)) {
            throw new CalendarRefusal(CalendarRefusal::FORBIDDEN, 'the installation does not allow writing this calendar');
        }
        if ($event->owner === null || $event->key === null) {
            throw new CalendarRefusal(CalendarRefusal::FORBIDDEN, 'only a managed event (with its owner and key) is written');
        }
        return [$event->owner, $event->key];
    }

    /**
     * The stored guests (with their answers) and the event's guests not among them.
     *
     * @param list<Attendee> $stored
     * @param list<Attendee> $wanted
     * @return list<Attendee>
     */
    private static function joined(array $stored, array $wanted): array
    {
        $present = array_map(static fn (Attendee $a): string => $a->email, $stored);
        return [...$stored, ...array_values(array_filter($wanted, static fn (Attendee $a): bool => !in_array($a->email, $present, true)))];
    }

    private function mayWrite(CalendarRef $calendar): bool
    {
        foreach ($this->writable as $allowed) {
            if ($allowed === '*' || strcasecmp($allowed, $calendar->id) === 0
                || ($calendar->kind === CalendarRef::PERSONAL && str_starts_with($allowed, '@') && str_ends_with($calendar->id, strtolower($allowed)))) {
                return true;
            }
        }
        return false;
    }

    /** @return ?array<string,mixed> the event at the id, as stored (a cancelled one too) */
    private function stored(CalendarRef $calendar, string $id): ?array
    {
        [$status, $data] = $this->api->call($calendar, 'GET', $this->api->events($calendar, $id));
        if ($status === 404 || $status === 410) {
            return null;
        }
        if ($status !== 200) {
            throw $this->refusal($status, 'read');
        }
        return $data;
    }

    /**
     * @param array<string,mixed> $data
     * @param array{string,string} $ownership
     */
    private function read(array $data, array $ownership): CalendarEvent
    {
        return $this->mapping->event($data, $ownership)
            ?? throw new OutboundFailure(Outcome::uncertain('the calendar API\'s answer to a write is no event'));
    }

    private function refusal(int $status, string $what): \Throwable
    {
        return match ($status) {
            403 => new CalendarRefusal(CalendarRefusal::FORBIDDEN, "the calendar refused the $what"),
            404, 410 => new CalendarRefusal(CalendarRefusal::GONE, 'the event or its calendar is not there'),
            409, 412 => new CalendarRefusal(CalendarRefusal::CONFLICT, 'the event changed meanwhile'),
            default => new OutboundFailure(Outcome::permanent("the calendar API answered a $what with $status")),
        };
    }

    /**
     * The guests are told (`all`) only when asked and there is someone to tell: a guest of the event written (an
     * invitation), or one of the stored event's guests (a cancellation, when the write takes them off).
     *
     * @param array<string,mixed> $stored
     */
    private static function updates(CalendarEvent $event, bool $notify, array $stored = []): string
    {
        return $notify && ($event->attendees !== [] || EventMapping::visibleGuests($stored) !== []) ? 'all' : 'none';
    }

    /** @return array{timeMin:string,timeMax:string} */
    private static function window(DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        return ['timeMin' => $from->format(DATE_RFC3339), 'timeMax' => $to->format(DATE_RFC3339)];
    }
}
