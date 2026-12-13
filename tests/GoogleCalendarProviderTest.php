<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use SchoolOs\ModuleApi\ExternalCalendar\Attendee;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarProvider;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarEvent;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarRef;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarRefusal;
use SchoolOs\ModuleApi\ExternalCalendar\EventTime;
use SchoolOs\ModuleApi\Integration\BoundInstance;
use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOs\ModuleTestkit\CalendarConformance;
use SchoolOs\ModuleTestkit\FakeSettings;
use SchoolOsAdapter\GoogleWorkspace\EventMapping;
use SchoolOsAdapter\GoogleWorkspace\GoogleCalendarProvider;
use SchoolOsAdapter\GoogleWorkspace\GoogleWorkspaceModule;
use SchoolOsAdapter\GoogleWorkspace\Tests\Support\FakeGoogleCalendarApi;

/**
 * The provider against the Google Calendar API in memory: the shared invariants of the port, the ids and the takeover
 * of another writer's events (and the way back), the mapping of the fields, and Google's answers.
 */
final class GoogleCalendarProviderTest extends TestCase
{
    private const SHARED = 'porter@group.calendar.example.test';
    private const ZONE = 'Europe/Budapest';

    private FakeGoogleCalendarApi $google;

    protected function setUp(): void
    {
        $this->google = new FakeGoogleCalendarApi();
    }

    /** @param array<string,mixed> $settings */
    private function provider(array $settings = [], string $instance = 'porter'): GoogleCalendarProvider
    {
        return new GoogleCalendarProvider($this->google, FakeSettings::of(new GoogleWorkspaceModule(), $settings + [
            'api_url' => FakeGoogleCalendarApi::BASE, 'writable' => [self::SHARED, '@staff.example.test'], 'zone' => self::ZONE,
        ]), new BoundInstance(CalendarProvider::FUNCTION, $instance), new NullLogger());
    }

    /** @return array<string,mixed> the event at the id in the shared calendar, as stored */
    private function stored(?string $id, string $calendar = self::SHARED): array
    {
        return $this->google->events[$calendar][(string) $id] ?? [];
    }

    private function found(GoogleCalendarProvider $provider, CalendarRef $calendar, string $key): CalendarEvent
    {
        $event = $provider->find($calendar, 'porta', $key);
        $this->assertNotNull($event, $key);
        return $event;
    }

    /**
     * @param array{title?: string, description?: string, busy?: bool, tone?: ?string, attendees?: list<Attendee>, owner?: string,
     *     properties?: array<string,string>} $changes
     */
    private function event(string $key, string $start = '2026-12-07T08:00', array $changes = []): CalendarEvent
    {
        $begin = EventTime::at($start, self::ZONE);
        return (new CalendarEvent('Sample meeting', $begin, EventTime::of($begin->instant()->modify('+90 minutes'), self::ZONE), location: '101',
            busy: false, owner: 'porta', key: $key))->with($changes);
    }

    public function testTheSharedInvariantsHoldInASharedAndAPersonalCalendar(): void
    {
        $day = new DateTimeImmutable('2026-12-07T12:00:00+01:00');
        $capabilities = GoogleWorkspaceModule::CAPABILITIES;
        $invited = fn (): array => $this->google->invited;
        $this->assertSame([], CalendarConformance::problems($this->provider(), CalendarRef::shared(self::SHARED), $day, $capabilities,
            CalendarRef::shared('other@group.calendar.example.test'), $invited));
        $this->assertSame([], CalendarConformance::problems($this->provider(), CalendarRef::personal('teacher@staff.example.test'), $day, $capabilities,
            CalendarRef::personal('someone@elsewhere.example.test'), $invited));
        $this->assertSame(['guest@example.org', 'guest@example.org'], $this->google->invited, 'one invitation per calendar, not again on the second create');
        $this->assertSame([], $this->google->live(self::SHARED), 'it cleaned up');
    }

    public function testTheTokenIsTheHostsAndTheCallsGoUnderTheBoundInstance(): void
    {
        $this->provider(['shared_account' => 'robot@staff.example.test'])->create(CalendarRef::shared(self::SHARED), $this->event('porta|1'), false);
        $this->provider()->find(CalendarRef::shared(self::SHARED), 'porta', 'porta|1');
        $this->provider()->find(CalendarRef::personal('Teacher@Staff.example.test'), 'porta', 'porta|1');
        $this->assertSame(['Bearer {token:robot@staff.example.test}', 'Bearer {token}', 'Bearer {token:teacher@staff.example.test}'],
            array_map(static fn (array $c): string => $c['headers']['Authorization'], $this->google->calls));
        $this->assertSame([['core.calendar', 'porter']], array_values(array_unique(array_map(static fn (array $c): array => [$c['function'], $c['instance']],
            $this->google->calls), SORT_REGULAR)));
        $this->assertStringStartsWith(FakeGoogleCalendarApi::BASE.'calendars/teacher%40staff.example.test/events/', $this->google->calls[2]['url']);
        // one installed adapter, another bound instance: its calls go under that instance's binding
        $this->provider([], 'teacher')->find(CalendarRef::shared(self::SHARED), 'porta', 'porta|1');
        $this->assertSame(['core.calendar', 'teacher'], [$this->google->calls[3]['function'], $this->google->calls[3]['instance']]);
    }

    public function testAFormerWritersEventIsTakenOverAtItsIdAndTheWayBackStaysOpen(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $legacyId = 'dg'.sha1('porta|7');
        $this->google->put(self::SHARED, ['id' => $legacyId, 'summary' => 'Old title', 'start' => ['dateTime' => '2026-12-07T08:00:00+01:00'],
            'end' => ['dateTime' => '2026-12-07T09:30:00+01:00'], 'extendedProperties' => ['private' => ['legacy' => 'porta', 'hash' => 'abc']]]);
        $this->google->put(self::SHARED, ['id' => 'dg'.sha1('porta|8'), 'summary' => 'Other owner', 'start' => ['date' => '2026-12-07'],
            'end' => ['date' => '2026-12-08'], 'extendedProperties' => ['private' => ['legacy' => 'other']]]);
        $without = $this->provider();
        $this->assertNull($without->find($calendar, 'porta', 'porta|7'), 'without the marker setting another writer\'s event is foreign');
        try {
            $without->create($calendar, $this->event('porta|7'), false);
            $this->fail('a foreign event at the id');
        } catch (CalendarRefusal $e) {
            $this->assertSame(CalendarRefusal::FORBIDDEN, $e->reason);
        }

        $provider = $this->provider(['legacy_marker' => 'legacy']);
        $found = $provider->find($calendar, 'porta', 'porta|7');
        $this->assertSame([$legacyId, 'porta', 'porta|7', 'Old title', ['legacy_hash' => 'abc'], CalendarEvent::CONFIRMED],
            [$found?->id, $found?->owner, $found?->key, $found?->title, $found?->properties, $found?->status],
            'the marker is translated to the key, the other writer\'s marks are read as legacy_<name>');
        $this->assertSame([], $provider->managed($calendar, 'porta', new DateTimeImmutable('2026-12-07'), new DateTimeImmutable('2026-12-08')),
            'not listed before it has a key');
        $this->google->calls = [];
        $taken = $provider->create($calendar, $this->event('porta|7', changes: ['properties' => ['fingerprint' => 'f1']]), false);
        $this->assertSame(['POST /calendar/v3/calendars/'.rawurlencode(self::SHARED).'/events', 'PATCH /calendar/v3/calendars/'.rawurlencode(self::SHARED).'/events/'.$legacyId],
            $this->google->writes(), 'one insert refused, one write over it: no second event');
        $this->assertSame([$legacyId, 'Sample meeting', ['fingerprint' => 'f1']], [$taken->id, $taken->title, $taken->properties]);
        $private = EventMapping::private($this->stored($legacyId));
        ksort($private);
        $this->assertSame(['hash' => 'abc', 'legacy' => 'porta', 'sos_key' => 'porta|7', 'sos_owner' => 'porta', 'sos_p_fingerprint' => 'f1'],
            $private, 'the other writer\'s marker stays: that writer finds it again');
        $this->assertSame(['porta|7'], self::keys($provider->managed($calendar, 'porta', new DateTimeImmutable('2026-12-07'), new DateTimeImmutable('2026-12-08'))));
        $this->assertNull($provider->find($calendar, 'porta', 'porta|8'), 'another owner\'s marked event stays foreign');

        // a new event: at the id the other writer derives from the key, with its marker (it lists by the marker and matches by the id)
        $new = $provider->create($calendar, $this->event('porta|9'), false);
        $this->assertSame('dg'.sha1('porta|9'), $new->id);
        $this->assertSame('porta', EventMapping::private($this->stored($new->id))['legacy'] ?? null);
        // the other writer takes it back (its own write over the event), and the adapter takes it over again
        $this->google->put(self::SHARED, ['extendedProperties' => ['private' => ['legacy' => 'porta', 'hash' => 'x']], 'summary' => 'Rewritten']
            + $this->stored($new->id));
        $this->assertSame('Rewritten', $provider->find($calendar, 'porta', 'porta|9')?->title);
    }

    public function testAFormerWritersEventIsTakenOverWithItsMarksOnlyWhenNoFieldIsWritten(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $legacyId = 'dg'.sha1('porta|7');
        $this->google->put(self::SHARED, ['id' => $legacyId, 'summary' => 'Edited in the calendar', 'colorId' => '3', 'start' => ['dateTime' => '2026-12-07T08:00:00+01:00'],
            'end' => ['dateTime' => '2026-12-07T09:30:00+01:00'], 'extendedProperties' => ['private' => ['legacy' => 'porta', 'hash' => 'abc']]]);
        $provider = $this->provider(['legacy_marker' => 'legacy']);
        $found = $provider->find($calendar, 'porta', 'porta|7');
        $this->assertNotNull($found);
        $mark = count($this->google->calls);
        $taken = $provider->update($calendar, $found->with(['properties' => ['fingerprint' => 'f1'] + $found->properties]), [], false);
        $this->assertSame([['PATCH', ['extendedProperties' => ['private' => ['sos_owner' => 'porta', 'sos_key' => 'porta|7', 'legacy' => 'porta', 'sos_p_fingerprint' => 'f1']]], 'none']],
            array_map(static fn (array $c): array => [$c['method'], $c['body'], self::query($c['url'])['sendUpdates'] ?? null],
                array_values(array_filter(array_slice($this->google->calls, $mark), static fn (array $c): bool => $c['method'] !== 'GET'))),
            'only the marks: no field, no legacy_ property written back, no one told');
        $stored = $this->stored($legacyId);
        $this->assertSame(['Edited in the calendar', '3', 'abc'], [$stored['summary'] ?? null, $stored['colorId'] ?? null, EventMapping::private($stored)['hash'] ?? null]);
        $this->assertSame(['fingerprint' => 'f1'], $taken->properties, 'once the host\'s, the other writer\'s marks are no more read');
    }

    public function testTakingOverAFormerWritersEventKeepsTheGuestsAddedInTheCalendar(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $legacyId = 'dg'.sha1('porta|7');
        $this->google->put(self::SHARED, ['id' => $legacyId, 'summary' => 'Old title', 'start' => ['dateTime' => '2026-12-07T08:00:00+01:00'],
            'end' => ['dateTime' => '2026-12-07T09:30:00+01:00'], 'attendees' => [['email' => 'added@example.org', 'responseStatus' => 'accepted'],
                ['email' => 'host-guest@example.org', 'responseStatus' => 'needsAction']],
            'extendedProperties' => ['private' => ['legacy' => 'porta']]]);
        $provider = $this->provider(['legacy_marker' => 'legacy']);
        $taken = $provider->create($calendar, $this->event('porta|7', changes: ['attendees' => [new Attendee('host-guest@example.org'),
            new Attendee('new-guest@example.org')]]), false);
        $this->assertSame([['added@example.org', Attendee::ACCEPTED], ['host-guest@example.org', Attendee::NEEDS_ACTION], ['new-guest@example.org', null]],
            array_map(static fn (Attendee $a): array => [$a->email, $a->response], $taken->attendees), 'the guest added in the calendar stays, with its answer');
        $this->assertStringContainsString('sendUpdates=none', $this->google->calls[count($this->google->calls) - 1]['url'], 'a takeover invites no one');

        // the host's own event (a cancelled one revived) is written as the host wants it
        $this->google->put(self::SHARED, ['attendees' => [['email' => 'added@example.org']], 'status' => 'cancelled'] + $this->stored($legacyId));
        $revived = $provider->create($calendar, $this->event('porta|7'), false);
        $this->assertSame([], $revived->attendees);
    }

    public function testWithAFormerWritersMarkerAKeyNotBeginningWithItsOwnerKeepsTheFormerWritersId(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        // the other writer derives every id from the key alone, also where the key names something else than the owner
        $legacyId = 'dg'.sha1('substitution|3|2026-12-07');
        $this->google->put(self::SHARED, ['id' => $legacyId, 'summary' => 'Old title', 'start' => ['dateTime' => '2026-12-07T08:00:00+01:00'],
            'end' => ['dateTime' => '2026-12-07T09:30:00+01:00'], 'extendedProperties' => ['private' => ['legacy' => 'timetable']]]);
        $provider = $this->provider(['legacy_marker' => 'legacy']);
        $found = $provider->find($calendar, 'timetable', 'substitution|3|2026-12-07');
        $this->assertSame([$legacyId, 'timetable', 'substitution|3|2026-12-07'], [$found?->id, $found?->owner, $found?->key]);
        $this->google->calls = [];
        $taken = $provider->create($calendar, $this->event('substitution|3|2026-12-07', changes: ['owner' => 'timetable']), false);
        $this->assertSame([$legacyId, 'Sample meeting'], [$taken->id, $taken->title], 'taken over at its id, not written as a new event');
        $this->assertSame(['POST /calendar/v3/calendars/'.rawurlencode(self::SHARED).'/events', 'PATCH /calendar/v3/calendars/'.rawurlencode(self::SHARED).'/events/'.$legacyId],
            $this->google->writes());
        $new = $provider->create($calendar, $this->event('group|5', changes: ['owner' => 'timetable']), false);
        $this->assertSame('dg'.sha1('group|5'), $new->id, 'a new event at the id the other writer derives');
        // without the marker the owner keeps the ids of two owners apart
        $this->assertSame('dg'.sha1('timetable|group|6'), $this->provider()->create($calendar, $this->event('group|6', changes: ['owner' => 'timetable']), false)->id);
    }

    public function testIdsKeepOwnersApartAndANamespaceKeepsInstallationsApart(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $a = $this->provider()->create($calendar, $this->event('timed', changes: ['owner' => 'first']), false);
        $b = $this->provider()->create($calendar, $this->event('timed', changes: ['owner' => 'second']), false);
        $c = $this->provider(['id_namespace' => 'school_b'])->create($calendar, $this->event('porta|7'), false);
        $this->assertSame(['dg'.sha1('first|timed'), 'dg'.sha1('second|timed'), 'dg'.sha1('school_b|porta|7')], [$a->id, $b->id, $c->id]);
        foreach ([$a->id, $b->id, $c->id] as $id) {
            $this->assertMatchesRegularExpression('/^[a-v0-9]{5,1024}$/', (string) $id, 'Google\'s base32hex alphabet');
        }
    }

    public function testTheFieldsAreWrittenAndReadInThePortsTerms(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $event = $this->event('porta|1', '2027-03-28T01:30', ['description' => "Line one\nLine two", 'busy' => true, 'tone' => CalendarEvent::MUTED,
            'attendees' => [new Attendee('guest@example.org')]]);
        $created = $provider->create($calendar, $event, true);
        $body = $this->google->calls[0]['body'] ?? [];
        $this->assertSame([['dateTime' => '2027-03-28T01:30:00', 'timeZone' => self::ZONE], ['dateTime' => '2027-03-28T03:00:00', 'timeZone' => self::ZONE], 'opaque', '8'],
            [$body['start'], $body['end'], $body['transparency'], $body['colorId']], 'the wall time with its zone (across the clock change), never UTC');
        $this->assertStringContainsString('sendUpdates=all', $this->google->calls[0]['url']);
        $this->assertSame([], $created->differences($event));
        $this->assertSame(['guest@example.org'], $this->google->invited);

        // a person answers, and changes the colour in Google: what the port has no word for is not given back
        $this->google->put(self::SHARED, ['attendees' => [['email' => 'Guest@Example.org', 'responseStatus' => 'accepted']], 'colorId' => '3']
            + $this->stored($created->id));
        $read = $this->found($provider, $calendar, 'porta|1');
        $this->assertSame([Attendee::ACCEPTED, null], [$read->attendees[0]->response, $read->tone]);

        $allDay = $provider->update($calendar, $read->with(['start' => EventTime::allDay('2027-03-29'), 'end' => EventTime::allDay('2027-03-30'),
            'tone' => CalendarEvent::STRONG]), [CalendarEvent::TIME, CalendarEvent::TONE], false);
        $this->assertSame([['date' => '2027-03-29'], ['date' => '2027-03-30'], CalendarEvent::STRONG, '6'],
            [$allDay->start->data(), $this->stored($created->id)['end'] ?? null, $allDay->tone, $this->stored($created->id)['colorId'] ?? null],
            'timed to all-day: the other edge field removed, else Google refuses (400)');
        $cleared = $provider->update($calendar, $allDay->with(['tone' => null]), [CalendarEvent::TONE], false);
        $this->assertSame([null, false], [$cleared->tone, isset($this->stored($created->id)['colorId'])], 'a cleared tone is the calendar\'s colour');
        $last = $this->google->calls[count($this->google->calls) - 1];
        $this->assertStringContainsString('sendUpdates=none', $last['url']);
        $this->assertSame(['id', 'owner', 'key', 'version', 'status', 'title', 'start', 'end', 'location', 'description', 'busy', 'attendees'],
            array_keys($cleared->data()), 'no Google field reaches the host');
    }

    public function testTheGuestsTakenOffAreToldAndWhatTheCalendarKnowsOfAGuestStays(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $created = $provider->create($calendar, $this->event('porta|9', changes: ['attendees' => [new Attendee('guest@example.org')]]), true);
        $this->assertSame(['guest@example.org'], $this->google->invited);
        // in the calendar: the guest answered and is marked optional, a person added a guest with a name, and one the host cannot read
        $this->google->put(self::SHARED, ['attendees' => [
            ['email' => 'Guest@Example.org', 'displayName' => 'Sample Guest', 'optional' => true, 'comment' => 'late', 'responseStatus' => 'accepted'],
            ['email' => 'not an address', 'responseStatus' => 'needsAction'],
            ['email' => 'hand@example.org', 'displayName' => 'Sample Hand', 'additionalGuests' => 2],
        ]] + $this->stored($created->id));
        $read = $this->found($provider, $calendar, 'porta|9');
        $this->assertSame(['guest@example.org', 'hand@example.org'], array_map(static fn (Attendee $a): string => $a->email, $read->attendees));

        // a new guest: invited, the others written as the calendar keeps them
        $provider->update($calendar, $read->with(['attendees' => [...$read->attendees, new Attendee('new@example.org')]]), [CalendarEvent::ATTENDEES], true);
        $last = $this->google->calls[count($this->google->calls) - 1];
        $this->assertStringContainsString('sendUpdates=all', $last['url']);
        $this->assertSame([
            ['email' => 'Guest@Example.org', 'displayName' => 'Sample Guest', 'optional' => true, 'comment' => 'late', 'responseStatus' => 'accepted'],
            ['email' => 'hand@example.org', 'displayName' => 'Sample Hand', 'additionalGuests' => 2],
            ['email' => 'new@example.org'],
            ['email' => 'not an address', 'responseStatus' => 'needsAction'],
        ], $last['body']['attendees'] ?? null, 'only who is a guest changes');

        // the host's guests taken off, the last of the readable ones too: they are told (a cancellation), the unreadable one stays
        $read = $this->found($provider, $calendar, 'porta|9');
        $provider->update($calendar, $read->with(['attendees' => [new Attendee('hand@example.org')]]), [CalendarEvent::ATTENDEES], true);
        $this->assertSame(['guest@example.org', 'new@example.org'], array_map('strtolower', $this->google->cancelled));
        $read = $this->found($provider, $calendar, 'porta|9');
        $provider->update($calendar, $read->with(['attendees' => []]), [CalendarEvent::ATTENDEES], true);
        $last = $this->google->calls[count($this->google->calls) - 1];
        $this->assertStringContainsString('sendUpdates=all', $last['url'], 'the last guest taken off is told too');
        $this->assertSame([['email' => 'not an address', 'responseStatus' => 'needsAction']], $last['body']['attendees'] ?? null);
        $this->assertSame(['guest@example.org', 'new@example.org', 'hand@example.org'], array_map('strtolower', $this->google->cancelled));

        // without notify nobody is told; with nobody to tell, neither
        $this->google->put(self::SHARED, ['attendees' => [['email' => 'quiet@example.org']]] + $this->stored($created->id));
        $read = $this->found($provider, $calendar, 'porta|9');
        $provider->update($calendar, $read->with(['attendees' => []]), [CalendarEvent::ATTENDEES], false);
        $this->assertStringContainsString('sendUpdates=none', $this->google->calls[count($this->google->calls) - 1]['url']);
        $read = $this->found($provider, $calendar, 'porta|9');
        $provider->update($calendar, $read->with(['attendees' => []]), [CalendarEvent::ATTENDEES], true);
        $this->assertStringContainsString('sendUpdates=none', $this->google->calls[count($this->google->calls) - 1]['url']);

        // a bound event the same way: its last host guest taken off is told
        $this->google->put(self::SHARED, ['id' => 'linked9', 'summary' => 'Made by hand', 'start' => ['dateTime' => '2026-12-08T10:00:00', 'timeZone' => self::ZONE],
            'end' => ['dateTime' => '2026-12-08T11:00:00', 'timeZone' => self::ZONE], 'attendees' => [['email' => 'bound@example.org', 'displayName' => 'Sample Bound']]]);
        $bound = $provider->bound($calendar, 'linked9');
        $this->assertNotNull($bound);
        $provider->writeBound($calendar, $bound->with(['attendees' => []]), [CalendarEvent::ATTENDEES], true);
        $this->assertStringContainsString('sendUpdates=all', $this->google->calls[count($this->google->calls) - 1]['url']);
        $this->assertSame('bound@example.org', $this->google->cancelled[count($this->google->cancelled) - 1]);
    }

    public function testForeignEventsAreReadButNeverWritten(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $this->google->put(self::SHARED, ['id' => 'foreign1', 'summary' => "Staff\u{0007} meeting", 'start' => ['dateTime' => '2026-12-07T10:00:00Z'],
            'end' => ['dateTime' => '2026-12-07T10:00:00Z']]);
        $this->google->put(self::SHARED, ['id' => 'foreign2', 'summary' => 'No time']);
        $provider = $this->provider();
        $events = $provider->events($calendar, new DateTimeImmutable('2026-12-07T00:00:00Z'), new DateTimeImmutable('2026-12-08T00:00:00Z'));
        $this->assertSame([['foreign1', null, 'Staff meeting', '2026-12-07T11:00:00', self::ZONE, '2026-12-07T11:01:00']],
            array_map(static fn (CalendarEvent $e): array => [$e->id, $e->owner, $e->title, $e->start->local, $e->start->zone, $e->end->local], $events),
            'a foreign event within the port\'s rules; one without a time is left out');
        $foreign = $events[0];
        foreach (['update' => fn () => $provider->update($calendar, $foreign->with(['owner' => 'porta', 'key' => 'porta|1']), [CalendarEvent::TITLE], false),
            'delete' => fn () => $provider->delete($calendar, $foreign->with(['owner' => 'porta', 'key' => 'porta|1'])),
            'write unmanaged' => fn () => $provider->create($calendar, $foreign, false)] as $case => $write) {
            try {
                $write();
                $this->fail($case);
            } catch (CalendarRefusal $e) {
                $this->assertSame(CalendarRefusal::FORBIDDEN, $e->reason, $case);
            }
        }
        $this->assertSame([], $this->google->writes(), 'not a single write');
        $this->assertCount(2, $this->google->live(self::SHARED));
    }

    public function testAWriteOutsideTheWritableCalendarsSendsNothing(): void
    {
        foreach ([CalendarRef::shared('other@group.calendar.example.test'), CalendarRef::personal('someone@elsewhere.example.test'),
            CalendarRef::personal('staff.example.test@evil.example.test')] as $calendar) {
            try {
                $this->provider()->create($calendar, $this->event('porta|1'), false);
                $this->fail($calendar->id);
            } catch (CalendarRefusal $e) {
                $this->assertSame(CalendarRefusal::FORBIDDEN, $e->reason);
            }
        }
        try {
            $this->provider(['writable' => []])->create(CalendarRef::shared(self::SHARED), $this->event('porta|1'), false);
            $this->fail('the default only reads');
        } catch (CalendarRefusal $e) {
            $this->assertSame(CalendarRefusal::FORBIDDEN, $e->reason);
        }
        $this->assertSame([], $this->google->calls);
        // `*`: every calendar, the shared ones and the persons' (the token grant still names the accounts)
        $every = $this->provider(['writable' => ['*']]);
        $this->assertSame('Sample meeting', $every->create(CalendarRef::shared('other@group.calendar.example.test'), $this->event('porta|1'), false)->title);
        $this->assertSame('Sample meeting', $every->create(CalendarRef::personal('someone@elsewhere.example.test'), $this->event('porta|2'), false)->title);
    }

    public function testVersionsMovedEventsAndDeletes(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $created = $provider->create($calendar, $this->event('porta|1'), false);
        $this->google->put(self::SHARED, ['summary' => 'Edited in Google'] + $this->google->events[self::SHARED][(string) $created->id]);
        foreach (['update' => fn () => $provider->update($calendar, $created->with(['title' => 'Mine']), [CalendarEvent::TITLE], false),
            'delete' => fn () => $provider->delete($calendar, $created)] as $case => $write) {
            try {
                $write();
                $this->fail($case);
            } catch (CalendarRefusal $e) {
                $this->assertSame(CalendarRefusal::CONFLICT, $e->reason, $case);
            }
        }
        $this->assertSame('Edited in Google', $this->stored($created->id)['summary'] ?? null);

        $provider->delete($calendar, $this->found($provider, $calendar, 'porta|1'));
        $provider->delete($calendar, $created);
        $this->assertSame(CalendarEvent::CANCELLED, $provider->find($calendar, 'porta', 'porta|1')?->status);
        $revived = $provider->create($calendar, $this->event('porta|1', changes: ['attendees' => [new Attendee('guest@example.org')]]), true);
        $this->assertSame([CalendarEvent::CONFIRMED, $created->id, []], [$revived->status, $revived->id, $this->google->invited],
            'a cancelled event of the key is revived, without an invitation');

        $this->google->move(self::SHARED, 'elsewhere@group.calendar.example.test', (string) $created->id);
        $this->assertSame(CalendarEvent::MOVED, $this->found($provider, $calendar, 'porta|1')->status);
        foreach (['create' => fn () => $provider->create($calendar, $this->event('porta|1'), false),
            'update' => fn () => $provider->update($calendar, $revived, [CalendarEvent::TITLE], false),
            'delete' => fn () => $provider->delete($calendar, $revived)] as $case => $write) {
            try {
                $write();
                $this->fail($case);
            } catch (CalendarRefusal $e) {
                $this->assertSame(CalendarRefusal::GONE, $e->reason, $case);
            }
        }
        $this->assertSame('Sample meeting', $this->stored($created->id, 'elsewhere@group.calendar.example.test')['summary'] ?? null, 'never followed');
    }

    public function testGooglesFaultsBecomeTheHostsOutcomes(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $from = new DateTimeImmutable('2026-12-07');
        $to = new DateTimeImmutable('2026-12-08');
        $limit = self::fault(...);
        /** @var array<string,array{array{int,array<string,mixed>,array<string,string>}|Outcome,string,string,?int}> $cases */
        $cases = [
            'rate limit' => [$limit(429, 'rateLimitExceeded', ['Retry-After' => '30']), 'read', Outcome::TRANSIENT, 30],
            'a 403 rate limit' => [$limit(403, 'userRateLimitExceeded'), 'read', Outcome::TRANSIENT, null],
            'a refused token' => [$limit(401, 'authError'), 'read', Outcome::TRANSIENT, null],
            'a read without an answer' => [$limit(503, 'backendError'), 'read', Outcome::TRANSIENT, null],
            'a write without an answer' => [$limit(500, 'backendError'), 'write', Outcome::UNCERTAIN, null],
            'a malformed request' => [$limit(400, 'invalid'), 'write', Outcome::PERMANENT, null],
            'the host held it' => [Outcome::transient('the restore mode holds it', 300), 'write', Outcome::TRANSIENT, 300],
            'the host lost the answer' => [Outcome::uncertain('no answer'), 'write', Outcome::UNCERTAIN, null],
        ];
        foreach ($cases as $case => [$fault, $call, $kind, $retryAfter]) {
            $this->google->faults = [$fault];
            try {
                $call === 'read' ? $this->provider()->managed($calendar, 'porta', $from, $to) : $this->provider()->create($calendar, $this->event('porta|1'), false);
                $this->fail($case);
            } catch (OutboundFailure $e) {
                $this->assertSame($kind, $e->outcome->kind, $case);
                $this->assertSame($retryAfter, $e->outcome->retryAfter, $case);
                $this->assertStringNotContainsString('detail', $e->outcome->reason, 'Google\'s text stays out');
            }
        }
        // an uncertain write is read back by the host: the event is either there once, or not at all
        $this->google->faults = [];
        $this->assertNull($this->provider()->find($calendar, 'porta', 'porta|1'));
    }

    public function testChangesAreReadAfterACursor(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $own = $provider->create($calendar, $this->event('porta|1'), false);
        $this->google->put(self::SHARED, ['id' => 'foreign1', 'summary' => 'A person\'s event', 'start' => ['dateTime' => '2026-12-08T10:00:00', 'timeZone' => self::ZONE],
            'end' => ['dateTime' => '2026-12-08T11:00:00', 'timeZone' => self::ZONE]]);
        $this->google->put(self::SHARED, ['id' => 'past1', 'summary' => 'Before the window', 'start' => ['date' => '2026-11-02'], 'end' => ['date' => '2026-11-03']]);
        $this->google->put(self::SHARED, ['id' => 'gone1', 'summary' => 'Deleted before', 'status' => 'cancelled', 'start' => ['date' => '2026-12-09'], 'end' => ['date' => '2026-12-10']]);

        // without a cursor: the live events from the day on, managed and foreign, and the first cursor
        $first = $provider->changes($calendar, null, new DateTimeImmutable('2026-12-01'));
        $this->assertSame([(string) $own->id, 'foreign1'], array_map(static fn (CalendarEvent $e): ?string => $e->id, $first->events));
        $this->assertSame(['porta', 'porta|1'], [$first->events[0]->owner, $first->events[0]->key]);
        $this->assertNull($first->events[1]->owner);
        $this->assertStringContainsString('timeMin=2026-12-01', $this->google->urls()[count($this->google->urls()) - 1]);

        // the host's update, a person's change and a person's delete; nothing else
        $provider->update($calendar, $this->found($provider, $calendar, 'porta|1')->with(['title' => 'Moved meeting']), [CalendarEvent::TITLE], false);
        $this->google->put(self::SHARED, ['summary' => 'Changed by hand'] + $this->stored('foreign1'));
        $this->google->put(self::SHARED, ['id' => 'new1', 'summary' => 'Added by hand', 'start' => ['date' => '2027-03-01'], 'end' => ['date' => '2027-03-02']]);
        $this->google->send('core.calendar', 'porter', 'DELETE', FakeGoogleCalendarApi::BASE.'calendars/'.rawurlencode(self::SHARED).'/events/past1');
        $before = count($this->google->calls);
        $next = $provider->changes($calendar, $first->cursor, new DateTimeImmutable('2026-12-01'));
        $byId = [];
        foreach ($next->events as $event) {
            $byId[(string) $event->id] = $event;
        }
        ksort($byId);
        $this->assertSame([(string) $own->id, 'foreign1', 'new1', 'past1'], array_keys($byId));
        $this->assertSame('Moved meeting', $byId[(string) $own->id]->title);
        $this->assertSame('porta|1', $byId[(string) $own->id]->key);
        $this->assertSame('Changed by hand', $byId['foreign1']->title);
        $this->assertSame(CalendarEvent::CANCELLED, $byId['past1']->status, 'a deleted event, outside the first window too');
        $sync = $this->google->calls[$before]['url'];
        $this->assertStringContainsString('syncToken=', $sync);
        $this->assertStringNotContainsString('timeMin', $sync, 'Google refuses a window beside a sync token');
        $this->assertNotSame($first->cursor, $next->cursor);

        // nothing changed: nothing listed
        $this->assertSame([], $provider->changes($calendar, $next->cursor, new DateTimeImmutable('2026-12-01'))->events);
    }

    public function testAnExpiredCursorIsRefusedAndAFullListingStartsAgain(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $provider->create($calendar, $this->event('porta|1'), false);
        $cursor = $provider->changes($calendar, null, new DateTimeImmutable('2026-12-01'))->cursor;
        $this->google->expireSyncTokens();
        try {
            $provider->changes($calendar, $cursor, new DateTimeImmutable('2026-12-01'));
            $this->fail('expired');
        } catch (CalendarRefusal $e) {
            $this->assertSame(CalendarRefusal::CURSOR_EXPIRED, $e->reason);
        }
        $again = $provider->changes($calendar, null, new DateTimeImmutable('2026-12-01'));
        $this->assertCount(1, $again->events);
        $this->assertSame([], $provider->changes($calendar, $again->cursor, new DateTimeImmutable('2026-12-01'))->events);
        // the faults of a read stay the host's outcomes
        $this->google->faults = [self::fault(503, 'backendError')];
        try {
            $provider->changes($calendar, $again->cursor, new DateTimeImmutable('2026-12-01'));
            $this->fail('no answer');
        } catch (OutboundFailure $e) {
            $this->assertSame(Outcome::TRANSIENT, $e->outcome->kind);
        }
    }

    public function testASeriesIsReadAsOneEventAndItsOccurrencesNameIt(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $at = static fn (string $local): array => ['dateTime' => $local, 'timeZone' => self::ZONE];
        $this->google->put(self::SHARED, ['id' => 'weekly1', 'summary' => 'Weekly meeting', 'start' => $at('2027-01-05T08:00:00'), 'end' => $at('2027-01-05T09:00:00'),
            'recurrence' => ['RRULE:WKST=MO;FREQ=WEEKLY;BYDAY=TU;UNTIL=20270615T000000Z', 'EXDATE;TZID=Europe/Budapest:20270112T080000,20270119T080000',
                'EXDATE:20270126T070000Z']]);
        $this->google->put(self::SHARED, ['id' => 'weekly1_20270105T070000Z', 'summary' => 'Weekly meeting', 'start' => $at('2027-01-05T08:00:00'),
            'end' => $at('2027-01-05T09:00:00'), 'recurringEventId' => 'weekly1', 'originalStartTime' => $at('2027-01-05T08:00:00')]);
        $this->google->put(self::SHARED, ['id' => 'days1', 'summary' => 'Every day', 'start' => ['date' => '2027-01-04'], 'end' => ['date' => '2027-01-05'],
            'recurrence' => ['RRULE:FREQ=DAILY;COUNT=5', 'EXDATE;VALUE=DATE:20270106']]);

        $listed = $provider->events($calendar, new DateTimeImmutable('2027-01-05'), new DateTimeImmutable('2027-01-06'));
        $this->assertSame(['weekly1_20270105T070000Z'], array_map(static fn (CalendarEvent $e): ?string => $e->id, $listed), 'occurrences, never the series');
        $this->assertSame('weekly1', $listed[0]->series);
        $this->assertTrue(EventTime::at('2027-01-05T08:00', self::ZONE)->equals($listed[0]->originalStart ?? EventTime::allDay('1970-01-01')));

        $series = $provider->series($calendar, 'weekly1');
        $this->assertNotNull($series);
        $this->assertSame('Weekly meeting', $series->title);
        $this->assertSame('FREQ=WEEKLY;WKST=MO;BYDAY=TU;UNTIL=20270615T000000Z', $series->recurrence?->rule);
        $this->assertSame([['date' => null, 'local' => '2027-01-12T08:00:00', 'zone' => self::ZONE], ['date' => null, 'local' => '2027-01-19T08:00:00', 'zone' => self::ZONE],
            ['date' => null, 'local' => '2027-01-26T08:00:00', 'zone' => self::ZONE]],
            array_map(static fn (EventTime $t): array => ['date' => $t->date, 'local' => $t->local, 'zone' => $t->zone], $series->recurrence->exceptions ?? []));
        $days = $provider->series($calendar, 'days1');
        $this->assertSame('FREQ=DAILY;COUNT=5', $days?->recurrence?->rule);
        $this->assertSame(['2027-01-06'], array_map(static fn (EventTime $t): ?string => $t->date, $days->recurrence->exceptions ?? []));
        $this->assertNull($provider->series($calendar, 'weekly1_20270105T070000Z'), 'an occurrence is no series');
        $this->assertNull($provider->series($calendar, 'nothere'));

        // a deleted occurrence among the changes: cancelled, at its series and original start
        $cursor = $provider->changes($calendar, null, new DateTimeImmutable('2027-01-01'))->cursor;
        $this->google->put(self::SHARED, ['id' => 'weekly1_20270105T070000Z', 'status' => 'cancelled', 'recurringEventId' => 'weekly1',
            'originalStartTime' => $at('2027-01-05T08:00:00')]);
        $changes = $provider->changes($calendar, $cursor, new DateTimeImmutable('2027-01-01'))->events;
        $this->assertCount(1, $changes);
        $this->assertSame([CalendarEvent::CANCELLED, 'weekly1'], [$changes[0]->status, $changes[0]->series]);

        // a series the port cannot carry is no series read wrong
        $this->google->put(self::SHARED, ['id' => 'extra1', 'summary' => 'With extra dates', 'start' => ['date' => '2027-01-04'], 'end' => ['date' => '2027-01-05'],
            'recurrence' => ['RRULE:FREQ=WEEKLY', 'RDATE;VALUE=DATE:20270107']]);
        try {
            $provider->series($calendar, 'extra1');
            $this->fail('RDATE');
        } catch (OutboundFailure $e) {
            $this->assertSame(Outcome::PERMANENT, $e->outcome->kind);
        }
    }

    public function testBoundEventsAreReadWrittenAndDeletedOnlyByTheirIds(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $at = static fn (string $local): array => ['dateTime' => $local, 'timeZone' => self::ZONE];
        $this->google->put(self::SHARED, ['id' => 'linked1', 'summary' => 'Made by hand', 'location' => 'Hall', 'description' => 'Their notes',
            'start' => $at('2026-12-07T10:00:00'), 'end' => $at('2026-12-07T11:00:00'), 'attendees' => [['email' => 'hand@example.org']],
            'extendedProperties' => ['private' => ['their' => 'kept']]]);

        $read = $provider->bound($calendar, 'linked1');
        $this->assertNotNull($read);
        $this->assertSame(['linked1', null, null, 'Made by hand', CalendarEvent::CONFIRMED], [$read->id, $read->owner, $read->key, $read->title, $read->status]);
        $begin = EventTime::at('2026-12-07T12:00', self::ZONE);
        $written = $provider->writeBound($calendar, $read->with(['title' => '101 – Sample', 'location' => '101', 'start' => $begin,
            'end' => EventTime::at('2026-12-07T13:00', self::ZONE), 'description' => 'not named']), [CalendarEvent::TITLE, CalendarEvent::LOCATION, CalendarEvent::TIME], false);
        $this->assertSame(['PATCH /calendar/v3/calendars/'.rawurlencode(self::SHARED).'/events/linked1'], $this->google->writes());
        $call = $this->google->calls[count($this->google->calls) - 1];
        $this->assertSame(['summary', 'location', 'start', 'end'], array_keys($call['body'] ?? []), 'only the named fields');
        $this->assertStringContainsString('sendUpdates=none', $call['url']);
        $this->assertSame($read->version, $call['headers']['If-Match'] ?? null, 'conditional on the etag read');
        $stored = $this->stored('linked1');
        $this->assertSame(['101 – Sample', '101', 'Their notes', ['their' => 'kept']], [$stored['summary'], $stored['location'], $stored['description'],
            EventMapping::private($stored)]);
        $this->assertSame([null, null, '101 – Sample'], [$written->owner, $written->key, $written->title], 'it stays the calendar\'s');

        // the host's guests and its properties: the invitation only with the guests written and notify; the hand guest stays
        $guests = $provider->writeBound($calendar, $written->with(['attendees' => [new Attendee('hand@example.org'), new Attendee('guest@example.org')],
            'properties' => ['guests' => 'guest@example.org']]), [CalendarEvent::ATTENDEES], true);
        $this->assertSame(['guests' => 'guest@example.org'], $guests->properties);
        $this->assertSame(['hand@example.org', 'guest@example.org'], $this->google->invited, 'the guest list written with sendUpdates=all');
        $this->assertSame(['sos_p_guests' => 'guest@example.org', 'their' => 'kept'], EventMapping::private($this->stored('linked1')), 'the other properties stay');
        $listed = $provider->events($calendar, new DateTimeImmutable('2026-12-07T00:00:00Z'), new DateTimeImmutable('2026-12-08T00:00:00Z'));
        $this->assertSame([['guests' => 'guest@example.org']], array_map(static fn (CalendarEvent $e): array => $e->properties, $listed),
            'the listing gives the host\'s properties of an event it does not own too');
        try {
            $provider->writeBound($calendar, $guests->with(['version' => '"stale"']), [CalendarEvent::TITLE], false);
            $this->fail('stale');
        } catch (CalendarRefusal $e) {
            $this->assertSame(CalendarRefusal::CONFLICT, $e->reason);
        }

        // deleted without notifying anyone, twice is no fault; read back cancelled, and written to life again
        $count = count($this->google->writes());
        $provider->deleteBound($calendar, $guests);
        $provider->deleteBound($calendar, $guests);
        $this->assertStringContainsString('sendUpdates=none', $this->google->calls[count($this->google->calls) - 1]['url']);
        $cancelled = $provider->bound($calendar, 'linked1');
        $this->assertNotNull($cancelled);
        $this->assertSame(CalendarEvent::CANCELLED, $cancelled->status);
        $back = $provider->writeBound($calendar, $cancelled->with(['title' => '101 – Back']), [CalendarEvent::TITLE], false);
        $this->assertSame([CalendarEvent::CONFIRMED, '101 – Back'], [$back->status, $this->stored('linked1')['summary']]);
        $this->assertCount($count + 3, $this->google->writes());

        // moved to another calendar: read as moved, its write and its delete gone
        $this->google->move(self::SHARED, 'other@group.calendar.example.test', 'linked1');
        $this->assertSame(CalendarEvent::MOVED, $provider->bound($calendar, 'linked1')?->status);
        foreach (['write' => fn () => $provider->writeBound($calendar, $back, [CalendarEvent::TITLE], false), 'delete' => fn () => $provider->deleteBound($calendar, $back)] as $case => $call) {
            try {
                $call();
                $this->fail($case);
            } catch (CalendarRefusal $e) {
                $this->assertSame(CalendarRefusal::GONE, $e->reason, $case);
            }
        }

        // outside the writable calendars: refused before any request
        $count = count($this->google->calls);
        $outside = CalendarRef::shared('other@group.calendar.example.test');
        foreach (['write' => fn () => $provider->writeBound($outside, $back, [CalendarEvent::TITLE], false), 'delete' => fn () => $provider->deleteBound($outside, $back)] as $case => $call) {
            try {
                $call();
                $this->fail($case);
            } catch (CalendarRefusal $e) {
                $this->assertSame(CalendarRefusal::FORBIDDEN, $e->reason, $case);
            }
        }
        $this->assertCount($count, $this->google->calls, 'not a single call');
        $this->assertNull($provider->bound($calendar, 'nothere'));
    }

    public function testABoundOccurrenceNamesItsSeriesAndASeriesGivesItsStoredOccurrences(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        $at = static fn (string $local): array => ['dateTime' => $local, 'timeZone' => self::ZONE];
        $this->google->put(self::SHARED, ['id' => 'count1', 'summary' => 'Three times', 'start' => $at('2027-01-05T08:00:00'), 'end' => $at('2027-01-05T09:00:00'),
            'recurrence' => ['RRULE:FREQ=WEEKLY;COUNT=3']]);
        foreach (['20270105T070000Z' => '2027-01-05', '20270112T070000Z' => '2027-01-12', '20270119T070000Z' => '2027-01-19'] as $suffix => $day) {
            $this->google->put(self::SHARED, ['id' => 'count1_'.$suffix, 'summary' => 'Three times', 'start' => $at($day.'T08:00:00'), 'end' => $at($day.'T09:00:00'),
                'recurringEventId' => 'count1', 'originalStartTime' => $at($day.'T08:00:00')]);
        }
        // one occurrence deleted in the calendar: Google keeps its id, its series and its original start, nothing else
        $this->google->events[self::SHARED]['count1_20270112T070000Z'] = ['id' => 'count1_20270112T070000Z', 'status' => 'cancelled', 'etag' => '"x"',
            'recurringEventId' => 'count1', 'originalStartTime' => $at('2027-01-12T08:00:00')];

        $this->assertSame(['count1_20270105T070000Z' => CalendarEvent::CONFIRMED, 'count1_20270112T070000Z' => CalendarEvent::CANCELLED,
            'count1_20270119T070000Z' => CalendarEvent::CONFIRMED], array_column(array_map(static fn (CalendarEvent $e): array => [$e->id, $e->status],
            $provider->occurrences($calendar, 'count1')), 1, 0), 'every stored occurrence, the deleted one too');
        $this->assertSame([], $provider->occurrences($calendar, 'nothere'));

        $deleted = $provider->bound($calendar, 'count1_20270112T070000Z');
        $this->assertSame([CalendarEvent::CANCELLED, 'count1'], [$deleted?->status, $deleted?->series], 'a deleted occurrence is cancelled, not moved');
        // an occurrence the series keeps no more (its rule cut): cancelled, its series and original start from its id
        $cut = $provider->bound($calendar, 'count1_20270126T070000Z');
        $this->assertNotNull($cut);
        $this->assertSame([CalendarEvent::CANCELLED, 'count1', '2027-01-26T08:00:00'], [$cut->status, $cut->series, $cut->originalStart?->local]);
        $day = $provider->bound($calendar, 'daily1_20270126');
        $this->assertSame(['daily1', '2027-01-26'], [$day?->series, $day?->originalStart?->date]);
    }

    public function testAListingIsReadPageByPage(): void
    {
        $calendar = CalendarRef::shared(self::SHARED);
        $provider = $this->provider();
        for ($i = 1; $i <= 260; $i++) {
            $provider->create($calendar, $this->event('porta|'.$i), false);
        }
        $before = count($this->google->urls());
        $this->assertCount(260, $provider->managed($calendar, 'porta', new DateTimeImmutable('2026-12-07'), new DateTimeImmutable('2026-12-08')));
        $urls = array_slice($this->google->urls(), $before);
        $this->assertCount(2, $urls);
        $this->assertStringContainsString('privateExtendedProperty=sos_owner%3Dporta', $urls[0] ?? '');
        $this->assertStringContainsString('pageToken=250', $urls[1] ?? '');
    }

    /**
     * @param array<string,string> $headers
     * @return array{int,array<string,mixed>,array<string,string>}
     */
    private static function fault(int $status, string $reason, array $headers = []): array
    {
        return [$status, ['error' => ['errors' => [['reason' => $reason]], 'message' => 'detail']], $headers];
    }

    /** @return array<string,string> the query of a called address */
    private static function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $strings = [];
        foreach ($query as $name => $value) {
            $strings[(string) $name] = is_string($value) ? $value : '';
        }
        return $strings;
    }

    /**
     * @param list<CalendarEvent> $events
     * @return list<?string>
     */
    private static function keys(array $events): array
    {
        $keys = [];
        foreach ($events as $event) {
            $keys[] = $event->key;
        }
        return $keys;
    }
}
