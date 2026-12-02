<?php
// The calendar's changes and a series, read through the host's adapters: the bound porter instance's adapter as the
// host's container builds it, its calls through the host's outbound port and token grant. No host job reads them yet, so
// this script is their caller. A person's changes are made by hand in the sample calendar meanwhile.
// Usage: php <adapter>/host-trial/changes.php   (in the host directory, with MOCK_SHARED and MOCK_ADDRESS)
declare(strict_types=1);
require getcwd().'/bootstrap.php';
require __DIR__.'/lib.php';

use Digiszter\Core\Database\Db;
use Digiszter\Core\ModuleHost\HostAdapters;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarEvent;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarProvider;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarRef;
use SchoolOs\ModuleApi\ExternalCalendar\CalendarRefusal;

$ok = true;
$expect = static function (bool $condition, string $what) use (&$ok): void {
    echo ($condition ? '  ok   ' : '  FAIL ').$what."\n";
    $ok = $ok && $condition;
};
$events = 'calendars/'.rawurlencode(TRIAL_CALENDAR).'/events';
$calendar = CalendarRef::shared(TRIAL_CALENDAR);
$from = new DateTimeImmutable('-1 day');
$ids = static fn (array $list): array => array_map(static fn (CalendarEvent $e): string => (string) $e->id, $list);
file_put_contents(trial_shared().'/calls.log', '');

$provider = HostAdapters::core(Db::fromConfig())->adapter(CalendarProvider::FUNCTION, CalendarProvider::class, 'porter',
    [CalendarProvider::CHANGES, CalendarProvider::SERIES]);
$first = $provider->changes($calendar, null, $from);
$expect(in_array('personal0001', $ids($first->events), true) && count(array_filter($first->events, static fn (CalendarEvent $e): bool => $e->isManaged())) === 1
    && array_filter($first->events, static fn (CalendarEvent $e): bool => !$e->isLive()) === [],
    'without a cursor: the live events, the host\'s one and the foreign ones ('.count($first->events).'), and a cursor');

// a person's changes: an event edited, a series with a removed occurrence added, an event added and deleted
$day = (new DateTimeImmutable('+3 days'))->format('Y-m-d');
$compact = str_replace('-', '', $day);
$at = static fn (string $time): array => ['dateTime' => $day.'T'.$time, 'timeZone' => 'Europe/Budapest'];
$made = [
    trial_call('PATCH', $events.'/personal0001', ['summary' => 'Changed by hand']),
    trial_call('POST', $events, ['id' => 'series0001', 'summary' => 'Weekly by hand', 'start' => $at('10:00:00'), 'end' => $at('11:00:00'),
        'recurrence' => ['RRULE:FREQ=WEEKLY;COUNT=4', "EXDATE;TZID=Europe/Budapest:{$compact}T100000"]]),
    trial_call('POST', $events, ['id' => 'series0001_'.$compact, 'summary' => 'Weekly by hand', 'start' => $at('10:00:00'), 'end' => $at('11:00:00'),
        'recurringEventId' => 'series0001', 'originalStartTime' => $at('10:00:00')]),
    trial_call('POST', $events, ['id' => 'byhand0001', 'summary' => 'Added by hand', 'start' => ['date' => $day],
        'end' => ['date' => (new DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d')]]),
    trial_call('DELETE', $events.'/byhand0001'),
];
$expect(array_map(static fn (array $answer): int => $answer[0], $made) === [200, 200, 200, 200, 204], 'changed by hand');

$next = $provider->changes($calendar, $first->cursor, $from);
$changed = [];
foreach ($next->events as $event) {
    $changed[(string) $event->id] = $event;
}
ksort($changed);
$expect(array_keys($changed) === ['byhand0001', 'personal0001', 'series0001_'.$compact], 'after the cursor: exactly the changed events, not the series itself: '
    .implode(', ', array_keys($changed)));
$expect(($changed['personal0001']->title ?? '') === 'Changed by hand' && ($changed['byhand0001']->status ?? '') === CalendarEvent::CANCELLED
    && ($changed['series0001_'.$compact]->series ?? '') === 'series0001', 'the edit, the delete as cancelled, the occurrence naming its series');
$expect($provider->changes($calendar, $next->cursor, $from)->events === [], 'nothing changed since: nothing listed');

$series = $provider->series($calendar, 'series0001');
$expect($series !== null && $series->recurrence?->rule === 'FREQ=WEEKLY;COUNT=4' && count($series->recurrence->exceptions) === 1
    && $series->recurrence->exceptions[0]->local === $day.'T10:00:00', 'the series in one: its rule and its removed occurrence');

$expect(trial_call('POST', '/trial/expire-sync')[0] === 204, 'the calendar drops its sync tokens');
try {
    $provider->changes($calendar, $next->cursor, $from);
    $expect(false, 'an expired cursor is refused');
} catch (CalendarRefusal $e) {
    $expect($e->reason === CalendarRefusal::CURSOR_EXPIRED, 'an expired cursor is refused: '.$e->reason);
}

$calls = trial_calls();
$host = array_values(array_filter($calls, static fn (string $c): bool => !str_contains($c, ' by-hand ')));
$expect(array_values(array_filter($host, static fn (string $c): bool => str_starts_with($c, 'TOKEN'))) === ['TOKEN sub=robot@example.org']
    && array_filter($host, static fn (string $c): bool => !str_starts_with($c, 'TOKEN') && !str_starts_with($c, 'GET /calendar/v3/'.$events.' token(robot@example.org) ')
        && !str_starts_with($c, 'GET /calendar/v3/'.$events.'/series0001 token(robot@example.org) ')) === [],
    'only reads, with the host\'s token for the acting account ('.count($host).' calls)');

foreach (['series0001', 'series0001_'.$compact] as $id) {
    trial_call('DELETE', $events.'/'.$id);
}
exit($ok ? 0 : 1);
