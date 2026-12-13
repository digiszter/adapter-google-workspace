<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

use DateTimeImmutable;
use DateTimeZone;
use SchoolOs\ModuleApi\ExternalCalendar\Attendee;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarEvent;
use SchoolOs\ModuleApi\ExternalCalendar\EventRecurrence;
use SchoolOs\ModuleApi\ExternalCalendar\EventTime;
use SchoolOs\ModuleApi\InvalidInput;

/**
 * Google's event resource ↔ the port's {@see CalendarEvent}; no Google field reaches the host. The private extended
 * properties carry the owner (`sos_owner`), the key (`sos_key`) and the host's properties (`sos_p_<name>`); the other
 * private properties are left as they are; another writer's event read at a key's id gives that writer's private
 * properties as `legacy_<name>`, read only (never written). An event's id is derived from its owner and key ({@see id()}), so a create
 * is idempotent and another writer's event of the same key is found at the same id. A timed event is written as its
 * wall time with its zone (`dateTime` without an offset, `timeZone`), read back in the zone it names; the tone is the
 * event colour; `busy` is the transparency; the version is the etag. A series' rule is its `recurrence`: one `RRULE`
 * and its `EXDATE`s (the port has no place for an `RDATE` or an `EXRULE`).
 */
final class EventMapping
{
    public const OWNER = 'sos_owner';
    public const KEY = 'sos_key';
    public const PROPERTY = 'sos_p_';
    /** The prefix of another writer's private properties on an event of its read at a key's id. */
    public const LEGACY = 'legacy_';
    private const RESPONSES = ['accepted' => Attendee::ACCEPTED, 'declined' => Attendee::DECLINED, 'tentative' => Attendee::TENTATIVE,
        'needsAction' => Attendee::NEEDS_ACTION];

    public function __construct(
        private readonly string $zone = 'UTC',
        private readonly string $namespace = '',
        private readonly string $legacyMarker = '',
        private readonly string $mutedColor = '8',
        private readonly string $strongColor = '6',
    ) {
    }

    /**
     * The id of an owner's event of a key: `dg` and a SHA-1 in hex (Google's base32hex alphabet), of the key when it
     * already begins with `<owner>|`, or when another writer's marker is set (its ids are of the key alone, whatever the
     * key begins with), else of `<owner>|<key>`; with a namespace, of `<namespace>|…`.
     */
    public function id(string $owner, string $key): string
    {
        $name = $this->legacyMarker !== '' || str_starts_with($key, $owner.'|') ? $key : $owner.'|'.$key;
        return 'dg'.sha1($this->namespace === '' ? $name : $this->namespace.'|'.$name);
    }

    /**
     * Whose the stored event is: [owner, key] of the host's event, of the asked owner's and key's event of another writer
     * (its marker names the owner, it has no key, and it is at that key's id), or null (foreign).
     *
     * @param array<string,mixed> $stored
     * @return ?array{string,string}
     */
    public function ownership(array $stored, ?string $owner = null, ?string $key = null): ?array
    {
        $private = self::private($stored);
        if (isset($private[self::OWNER], $private[self::KEY])) {
            return [$private[self::OWNER], $private[self::KEY]];
        }
        if ($this->legacyMarker !== '' && $owner !== null && $key !== null && !isset($private[self::OWNER])
            && ($private[$this->legacyMarker] ?? null) === $owner && Json::string($stored['id'] ?? null) === $this->id($owner, $key)) {
            return [$owner, $key];
        }
        return null;
    }

    /**
     * A moved event's remains: Google keeps a cancelled copy without its title, organizer and properties where it was.
     *
     * @param array<string,mixed> $stored
     */
    public static function movedAway(array $stored): bool
    {
        return ($stored['status'] ?? null) === 'cancelled' && !isset($stored['summary'], $stored['organizer']) && self::private($stored) === [];
    }

    /**
     * The port's event of a stored one (a foreign one's texts trimmed to the port's limits); null when it has no usable
     * time.
     *
     * @param array<string,mixed> $stored
     * @param ?array{string,string} $ownership
     */
    public function event(array $stored, ?array $ownership): ?CalendarEvent
    {
        $moved = self::movedAway($stored);
        $start = self::edge(Json::objectAt($stored['start'] ?? null), $this->zone);
        $end = self::edge(Json::objectAt($stored['end'] ?? null), $this->zone);
        if ($start === null || $end === null || $start->isAllDay() !== $end->isAllDay()) {
            if (!$moved) {
                return null;
            }
            // what Google keeps of a moved event may lack its times: a placeholder day
            [$start, $end] = [EventTime::allDay('1970-01-01'), EventTime::allDay('1970-01-02')];
        }
        if ($end->instant() <= $start->instant()) {
            $end = $start->isAllDay() ? EventTime::allDay($start->instant()->modify('+1 day')->format('Y-m-d'))
                : EventTime::of($start->instant()->modify('+1 minute'), (string) $start->zone);
        }
        $private = self::private($stored);
        $properties = [];
        foreach ($private as $name => $value) {
            if (str_starts_with($name, self::PROPERTY) && preg_match(CalendarEvent::NAME, substr($name, strlen(self::PROPERTY))) === 1
                && strlen($value) <= 1024 && count($properties) < 10) {
                $properties[substr($name, strlen(self::PROPERTY))] = $value;
            }
        }
        if ($ownership !== null && $this->legacyMarker !== '' && !isset($private[self::OWNER])) {
            // another writer's event taken over: its own marks, read only, so the host can tell what that writer wrote
            foreach ($private as $name => $value) {
                if ($name !== $this->legacyMarker && preg_match(CalendarEvent::NAME, self::LEGACY.$name) === 1 && strlen($value) <= 1024
                    && count($properties) < 10) {
                    $properties[self::LEGACY.$name] = $value;
                }
            }
        }
        $attendees = [];
        foreach (self::visibleGuests($stored) as $email => $guest) {
            $attendees[$email] = new Attendee($email, self::RESPONSES[Json::string($guest['responseStatus'] ?? null)] ?? null);
        }
        $color = Json::string($stored['colorId'] ?? null);
        $series = Json::string($stored['recurringEventId'] ?? null);
        $original = $series === '' ? null : self::edge(Json::objectAt($stored['originalStartTime'] ?? null), $this->zone);
        $id = Json::string($stored['id'] ?? null);
        $etag = Json::string($stored['etag'] ?? null);
        try {
            return new CalendarEvent(
                self::text(Json::string($stored['summary'] ?? null), 1024),
                $start,
                $end,
                self::text(Json::string($stored['location'] ?? null), 1024),
                self::text(Json::string($stored['description'] ?? null), 8192, true),
                ($stored['transparency'] ?? 'opaque') !== 'transparent',
                $color === '' ? null : ($color === $this->mutedColor ? CalendarEvent::MUTED : ($color === $this->strongColor ? CalendarEvent::STRONG : null)),
                array_values($attendees),
                $ownership[0] ?? null,
                $ownership[1] ?? null,
                $properties,
                preg_match('/^[\x21-\x7E]{1,1024}$/', $id) === 1 ? $id : null,
                preg_match('/^[\x21-\x7E]{1,1024}$/', $etag) === 1 ? $etag : null,
                $moved ? CalendarEvent::MOVED : (($stored['status'] ?? 'confirmed') === 'cancelled' ? CalendarEvent::CANCELLED : CalendarEvent::CONFIRMED),
                $original === null || preg_match('/^[\x21-\x7E]{1,1024}$/', $series) !== 1 ? null : $series,
                $original === null || preg_match('/^[\x21-\x7E]{1,1024}$/', $series) !== 1 ? null : $original,
            );
        } catch (InvalidInput) {
            return null;
        }
    }

    /**
     * A changed event of a sync listing: a live one as {@see event()} reads it, a deleted one
     * {@see CalendarEvent::CANCELLED} (Google gives little more than its id; a deleted occurrence its series and original
     * start, which stand for its time too). Null when it has no usable id or time.
     *
     * @param array<string,mixed> $stored
     */
    public function change(array $stored): ?CalendarEvent
    {
        if (($stored['status'] ?? null) !== 'cancelled') {
            return $this->event($stored, $this->ownership($stored));
        }
        $original = Json::objectAt($stored['originalStartTime'] ?? null);
        $placeholder = $original !== [] ? $original : ['date' => '1970-01-01'];
        $event = $this->event($stored + ['start' => $placeholder, 'end' => $placeholder], $this->ownership($stored));
        return $event?->with(['status' => CalendarEvent::CANCELLED]);
    }

    /**
     * A bound event as stored ({@see \SchoolOs\ModuleApi\ExternalCalendar\BoundEvents}): {@see event()} with its owner
     * and key if it has them. An occurrence of a series names the series and its original start, from its id when Google
     * keeps no more of it (`<series>_<YYYYMMDD>` or `<series>_<YYYYMMDD>T<HHMMSS>Z`), and a cancelled one is cancelled,
     * never moved (a series moves as a whole). Null when it has no usable time.
     *
     * @param array<string,mixed> $stored
     */
    public function bound(array $stored, string $id): ?CalendarEvent
    {
        $stored['id'] = $id;
        $instance = self::instance($id);
        if (Json::string($stored['recurringEventId'] ?? null) === '' && $instance !== null) {
            $stored['recurringEventId'] = $instance[0];
            $stored['originalStartTime'] = $instance[1];
        }
        $occurrence = Json::string($stored['recurringEventId'] ?? null) !== '';
        if (($stored['status'] ?? null) === 'cancelled' && !isset($stored['start'], $stored['end'])) {
            // Google keeps little more than the id of a deleted occurrence: its original start stands for its time
            $original = Json::objectAt($stored['originalStartTime'] ?? null);
            $stored['start'] = $stored['end'] = $original !== [] ? $original : ['date' => '1970-01-01'];
        }
        $event = $this->event($stored, $this->ownership($stored));
        return $occurrence && $event?->status === CalendarEvent::MOVED ? $event->with(['status' => CalendarEvent::CANCELLED]) : $event;
    }

    /**
     * The series and the original start an occurrence's id names (Google's `<series>_<YYYYMMDD>[T<HHMMSS>Z]`); null when
     * the id is no occurrence's.
     *
     * @return ?array{string,array<string,string>}
     */
    public static function instance(string $id): ?array
    {
        if (preg_match('/^(.+)_(\d{4})(\d{2})(\d{2})(?:T(\d{2})(\d{2})(\d{2})Z)?$/', $id, $m) !== 1) {
            return null;
        }
        $day = $m[2].'-'.$m[3].'-'.$m[4];
        return [$m[1], isset($m[5], $m[6], $m[7]) ? ['dateTime' => $day.'T'.$m[5].':'.$m[6].':'.$m[7].'Z'] : ['date' => $day]];
    }

    /**
     * A series' rule and its removed occurrences (an `EXDATE` without a zone is in the series' zone, a UTC one is read in
     * it), null when the event is no series.
     *
     * @param array<string,mixed> $stored
     * @throws InvalidInput when the series has a rule the port cannot carry
     */
    public function recurrence(array $stored, EventTime $start): ?EventRecurrence
    {
        $rules = [];
        $exceptions = [];
        foreach (is_array($stored['recurrence'] ?? null) ? $stored['recurrence'] : [] as $line) {
            $line = trim(Json::string($line));
            [$head, $value] = explode(':', $line, 2) + [1 => ''];
            $parameters = explode(';', $head);
            $name = strtoupper(array_shift($parameters));
            if ($name === 'RRULE') {
                $rules[] = $value;
            } elseif ($name === 'EXDATE') {
                array_push($exceptions, ...self::dates($parameters, $value, $start->zone ?? $this->zone));
            } elseif ($line !== '') {
                throw new InvalidInput("A series' $name is not carried by the port.");
            }
        }
        if ($rules === []) {
            return null;
        }
        if (count($rules) > 1) {
            throw new InvalidInput('A series with more than one rule is not carried by the port.');
        }
        // FREQ first, as the port's rule is written
        $parts = explode(';', $rules[0]);
        usort($parts, static fn (string $a, string $b): int => (int) !str_starts_with($a, 'FREQ=') <=> (int) !str_starts_with($b, 'FREQ='));
        return new EventRecurrence(implode(';', $parts), $exceptions);
    }

    /**
     * The resource's fields of the event's named fields ({@see CalendarEvent::FIELDS}); for a patch a cleared field is a
     * null (Google's way of removing it).
     *
     * @param list<string> $fields
     * @return array<string,mixed>
     */
    public function fields(CalendarEvent $event, array $fields, bool $patch): array
    {
        $body = [];
        foreach ($fields as $field) {
            match ($field) {
                CalendarEvent::TITLE => $body['summary'] = $event->title,
                CalendarEvent::LOCATION => $body['location'] = $event->location,
                CalendarEvent::DESCRIPTION => $body['description'] = $event->description,
                CalendarEvent::BUSY => $body['transparency'] = $event->busy ? 'opaque' : 'transparent',
                CalendarEvent::TONE => $body['colorId'] = $event->tone === null ? null
                    : ($event->tone === CalendarEvent::MUTED ? $this->mutedColor : $this->strongColor),
                CalendarEvent::TIME => [$body['start'], $body['end']] = [self::time($event->start, $patch), self::time($event->end, $patch)],
                CalendarEvent::ATTENDEES => $body['attendees'] = array_map(static fn (Attendee $a): array => array_filter(['email' => $a->email,
                    'responseStatus' => $a->response === null ? null : array_search($a->response, self::RESPONSES, true)]), $event->attendees),
                default => throw new InvalidInput("Unknown event field: $field"),
            };
        }
        return $patch ? $body : array_filter($body, static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The stored guests the host is given, by their lower-case address: a valid address, once, at most 100; each as the
     * calendar stores it.
     *
     * @param array<string,mixed> $stored
     * @return array<string,array<string,mixed>>
     */
    public static function visibleGuests(array $stored): array
    {
        $guests = [];
        foreach (is_array($stored['attendees'] ?? null) ? $stored['attendees'] : [] as $guest) {
            $guest = Json::objectAt($guest);
            $email = strtolower(Json::string($guest['email'] ?? null));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 254 && !isset($guests[$email]) && count($guests) < 100) {
                $guests[$email] = $guest;
            }
        }
        return $guests;
    }

    /**
     * The guest list written over a stored event: each of the host's guests as the calendar stores it when it is there
     * (with what the calendar knows of them: the name, the answer, optional or not, a comment, the extra guests), a new
     * one by its address; and the stored guests the host is not given ({@see visibleGuests()}: an address it cannot read,
     * one over the limit) as they are. A write of the guests changes only who is a guest.
     *
     * @param list<Attendee> $attendees
     * @param array<string,mixed> $stored
     * @return list<array<string,mixed>>
     */
    public function guestsOver(array $attendees, array $stored): array
    {
        $visible = self::visibleGuests($stored);
        $list = [];
        $written = [];
        foreach ($attendees as $attendee) {
            $list[] = $visible[$attendee->email] ?? array_filter(['email' => $attendee->email,
                'responseStatus' => $attendee->response === null ? null : array_search($attendee->response, self::RESPONSES, true)]);
            $written[$attendee->email] = true;
        }
        foreach (is_array($stored['attendees'] ?? null) ? $stored['attendees'] : [] as $guest) {
            $guest = Json::objectAt($guest);
            $email = strtolower(Json::string($guest['email'] ?? null));
            if (!isset($visible[$email]) && !isset($written[$email])) {
                $list[] = $guest;
            }
        }
        return $list;
    }

    /**
     * The private properties of the host's event: its owner, key and properties (with the other writer's marker, when
     * set); a property the stored event has and the event no more is removed (null).
     *
     * @param array<string,mixed> $stored
     * @return array<string,?string>
     */
    public function properties(CalendarEvent $event, array $stored = []): array
    {
        $private = [self::OWNER => (string) $event->owner, self::KEY => (string) $event->key];
        if ($this->legacyMarker !== '') {
            $private[$this->legacyMarker] = (string) $event->owner;
        }
        foreach (self::private($stored) as $name => $value) {
            if (str_starts_with($name, self::PROPERTY)) {
                $private[$name] = null;
            }
        }
        foreach ($event->properties as $name => $value) {
            if (!str_starts_with($name, self::LEGACY)) {
                $private[self::PROPERTY.$name] = $value;
            }
        }
        return $private;
    }

    /**
     * @param array<string,mixed> $stored
     * @return array<string,string>
     */
    public static function private(array $stored): array
    {
        return Json::strings(Json::objectAt(Json::objectAt($stored['extendedProperties'] ?? null)['private'] ?? null));
    }

    /** @return array<string,?string> */
    private static function time(EventTime $time, bool $patch): array
    {
        $edge = $time->isAllDay() ? ['date' => $time->date, 'dateTime' => null, 'timeZone' => null]
            : ['date' => null, 'dateTime' => $time->local, 'timeZone' => $time->zone];
        return $patch ? $edge : array_filter($edge, static fn (?string $value): bool => $value !== null);
    }

    /**
     * The dates of an `EXDATE` line: `VALUE=DATE` (or eight digits) a day, else a wall time in its `TZID` (the series'
     * zone without one), or a UTC time (`Z`) read in the series' zone.
     *
     * @param list<string> $parameters
     * @return list<EventTime>
     */
    private static function dates(array $parameters, string $value, string $zone): array
    {
        $named = $zone;
        $day = false;
        foreach ($parameters as $parameter) {
            [$key, $setting] = explode('=', $parameter, 2) + [1 => ''];
            $key = strtoupper($key);
            if ($key === 'TZID' && in_array($setting, DateTimeZone::listIdentifiers(), true)) {
                $named = $setting;
            } elseif ($key === 'VALUE') {
                $day = strtoupper($setting) === 'DATE';
            }
        }
        $times = [];
        foreach (array_filter(explode(',', $value)) as $date) {
            if ($day || preg_match('/^\d{8}$/', $date) === 1) {
                $times[] = EventTime::allDay(substr($date, 0, 4).'-'.substr($date, 4, 2).'-'.substr($date, 6, 2));
                continue;
            }
            $utc = str_ends_with($date, 'Z');
            $instant = DateTimeImmutable::createFromFormat('!Ymd\THis', rtrim($date, 'Z'), new DateTimeZone($utc ? 'UTC' : $named));
            if ($instant === false) {
                throw new InvalidInput("An EXDATE is not a date: $date");
            }
            $times[] = EventTime::of($instant, $utc ? $zone : $named);
        }
        return $times;
    }

    /** @param array<string,mixed> $edge */
    private static function edge(array $edge, string $zone): ?EventTime
    {
        try {
            if (is_string($edge['date'] ?? null)) {
                return EventTime::allDay($edge['date']);
            }
            if (!is_string($edge['dateTime'] ?? null)) {
                return null;
            }
            $named = Json::string($edge['timeZone'] ?? null);
            $zone = in_array($named, DateTimeZone::listIdentifiers(), true) ? $named : $zone;
            return EventTime::of(new DateTimeImmutable($edge['dateTime'], new DateTimeZone($zone)), $zone);
        } catch (InvalidInput|\Exception) {
            return null;
        }
    }

    /** A text within the port's limits: no control characters (a description keeps its lines), at most `$max` bytes. */
    private static function text(string $value, int $max, bool $lines = false): string
    {
        $value = (string) preg_replace($lines ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', '', mb_scrub($value, 'UTF-8'));
        return strlen($value) <= $max ? $value : mb_strcut($value, 0, $max, 'UTF-8');
    }
}
