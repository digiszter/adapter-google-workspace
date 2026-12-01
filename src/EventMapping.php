<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace;

use DateTimeImmutable;
use DateTimeZone;
use SchoolOs\ModuleApi\ExternalCalendar\Attendee;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarEvent;
use SchoolOs\ModuleApi\ExternalCalendar\EventTime;
use SchoolOs\ModuleApi\InvalidInput;

/**
 * Google's event resource ↔ the port's {@see CalendarEvent}; no Google field reaches the host. The private extended
 * properties carry the owner (`sos_owner`), the key (`sos_key`) and the host's properties (`sos_p_<name>`); the other
 * private properties are left as they are. An event's id is derived from its owner and key ({@see id()}), so a create
 * is idempotent and a former writer's event of the same key is found at the same id. A timed event is written as its
 * wall time with its zone (`dateTime` without an offset, `timeZone`), read back in the zone it names; the tone is the
 * event colour; `busy` is the transparency; the version is the etag.
 */
final class EventMapping
{
    public const OWNER = 'sos_owner';
    public const KEY = 'sos_key';
    public const PROPERTY = 'sos_p_';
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
     * already begins with `<owner>|` (the host's keys do; the ids of the former writer), else of `<owner>|<key>`; with
     * a namespace, of `<namespace>|…`.
     */
    public function id(string $owner, string $key): string
    {
        $name = str_starts_with($key, $owner.'|') ? $key : $owner.'|'.$key;
        return 'dg'.sha1($this->namespace === '' ? $name : $this->namespace.'|'.$name);
    }

    /**
     * Whose the stored event is: [owner, key] of the host's event, of the asked owner's and key's event of a former writer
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
            if ($ownership !== null && str_starts_with($name, self::PROPERTY) && preg_match(CalendarEvent::NAME, substr($name, strlen(self::PROPERTY))) === 1
                && strlen($value) <= 1024 && count($properties) < 10) {
                $properties[substr($name, strlen(self::PROPERTY))] = $value;
            }
        }
        $attendees = [];
        foreach (is_array($stored['attendees'] ?? null) ? $stored['attendees'] : [] as $guest) {
            $guest = Json::objectAt($guest);
            $email = strtolower(Json::string($guest['email'] ?? null));
            if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false && strlen($email) <= 254 && !isset($attendees[$email]) && count($attendees) < 100) {
                $attendees[$email] = new Attendee($email, self::RESPONSES[Json::string($guest['responseStatus'] ?? null)] ?? null);
            }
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
     * The private properties of the host's event: its owner, key and properties (with the former writer's marker, when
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
            $private[self::PROPERTY.$name] = $value;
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
