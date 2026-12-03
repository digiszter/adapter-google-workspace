<?php
// The teacher's and a booking label's calendar through the same installed adapter, each under its own binding instance
// (`teacher`, `label`): the built-in writer's events taken over at their ids (keys beginning with the owner, and keys that
// do not: `substitution|…`-like and a booking group's), new events created at the ids the built-in writer derives, a
// guest invited by the calendar, a person's event left alone, and a second round that writes nothing. Then a bound event
// (`linked`, `linked-gone`): an event made in the label's calendar by hand and bound by the host to a booking of its own;
// the booking's fields and guest written over it in place (the event stays the calendar's, with what people added there),
// and the booking cancelled: the host's guest taken off first, then the event deleted. And an event made in the label's
// calendar by hand (`watched`): the host's watcher job reads the calendar through the adapter's changes and brings it in as
// a booking bound to it, writing nothing; the label's round after it writes nothing either.
// Usage: php <adapter>/host-trial/instances.php seed|teacher|teacher-again|label|label-again|linked|linked-again|watched|linked-gone|clean
//   (in the host directory, with MOCK_SHARED and MOCK_ADDRESS; `seed` after seed.php: it books in its sample room)
declare(strict_types=1);
require getcwd().'/bootstrap.php';
require __DIR__.'/lib.php';

use Digiszter\Core\Database\Db;
use Digiszter\Core\Time\Dates;
use Digiszter\Domain\Orarend\NaptarValtozas;
use Digiszter\Domain\Orarend\TeacherCalendarSync;

const TEACHER = 'teacher@staff.example.test';
const LABEL_CALENDAR = 'label@group.calendar.example.test';
const LABEL = 'Sample label';
const GUEST = 'guest@staff.example.test';
const HAND = 'hand@example.org';
const LINKED = 'linked0003';
const WATCHED = 'watched0004';

$ok = true;
$expect = static function (bool $condition, string $what) use (&$ok): void {
    echo ($condition ? '  ok   ' : '  FAIL ').$what."\n";
    $ok = $ok && $condition;
};
$db = Db::fromConfig();
$zone = Dates::zone();
$day = static fn (int $days): string => (new DateTimeImmutable('now', $zone))->modify("+$days days")->format('Y-m-d');
$at = static fn (string $date, string $time): array => ['dateTime' => $date.'T'.$time.':00', 'timeZone' => 'Europe/Budapest'];
$path = static fn (string $calendar): string => '/calendar/v3/calendars/'.rawurlencode($calendar).'/events';
$writes = static fn (): array => array_values(array_filter(trial_calls(), static fn (string $c): bool => preg_match('/^(POST|PATCH|PUT|DELETE) \/calendar/', $c) === 1));
$id = static fn (string $key): string => 'dg'.sha1($key);
$live = static fn (array $events): array => array_filter($events, static fn (array $e): bool => ($e['status'] ?? '') !== 'cancelled');
$state = static fn (): array => (array) json_decode((string) @file_get_contents(trial_shared().'/instances.json'), true);

// the teacher's day as the host's timetable gives it: a lesson, a substitution and a duty (only the first key begins with the owner)
$teacherKeys = ['orarend|tanar:1|'.$day(1).'|1|sample', 'helyettesites|tanar:1|'.$day(1).'|2', 'felugyelet|tanar:1|'.$day(1).'|3'];
$teacherRows = static fn (): array => array_map(static fn (string $key, int $n): array => ['key' => $key, 'event' => ['summary' => "Sample lesson $n",
    'start' => $at($day(1), sprintf('%02d:00', 7 + $n)), 'end' => $at($day(1), sprintf('%02d:45', 7 + $n)), 'location' => '101']], $teacherKeys, [1, 2, 3]);
$teacherSync = static function () use ($db, $teacherRows, $zone): void {
    $from = (new DateTimeImmutable('today', $zone));
    $result = TeacherCalendarSync::standard($db)->sync(TEACHER, $teacherRows(), $from, $from->modify('+3 days'), new DateTimeImmutable('now', $zone));
    echo '  '.json_encode($result)."\n";
};
$labelRound = static function () use ($db, $state): void {
    $db->execute('INSERT INTO google_naptar_valtozasok (tanarid, tol, ig, probalkozas, letrehozva) VALUES (?, CURDATE(), CURDATE(), 0, UNIX_TIMESTAMP())',
        [NaptarValtozas::LABEL_BOOKINGS.$state()['label']]);
    passthru('php bin/orarend_naptar.php --varolista', $code);
    echo "  exit $code\n";
};

switch ($argv[1] ?? '') {
    case 'seed':
        $room = (int) ($db->fetch("SELECT teremid FROM termek WHERE nev = 'Sample room 101'")['teremid'] ?? 0);
        $user = (int) ($db->fetch('SELECT MIN(felhasznaloid) AS id FROM digiszter_felhasznalok')['id'] ?? 1);
        $db->execute('INSERT INTO foglalas_cimkek (nev, google_naptar, aktiv, iras) VALUES (?, ?, 1, 1)', [LABEL, LABEL_CALENDAR]);
        $label = (int) $db->fetch('SELECT cimkeid FROM foglalas_cimkek WHERE nev = ?', [LABEL])['cimkeid'];
        $group = 9000 + random_int(1, 999);
        $book = static function (string $title, string $time, ?int $group, string $note) use ($db, $room, $user, $label, $day): int {
            $db->execute("INSERT INTO teremfoglalasok (teremid, datum, kezdes, vege, cim, felhasznaloid, allapot, cimkeid, csoportid, megjegyzes, letrehozva)
                VALUES (?, ?, ?, ?, ?, ?, 'jovahagyva', ?, ?, ?, UNIX_TIMESTAMP())",
                [$room, $day(2), $time, sprintf('%02d:00', (int) $time + 1), $title, $user, $label, $group, $note]);
            return (int) $db->fetch('SELECT MAX(foglalasid) AS id FROM teremfoglalasok')['id'];
        };
        $single = $book('Sample single', '08:00', null, '');
        $members = [$book('Sample group', '10:00', $group, ''), $book('Sample group', '10:00', $group, '')];
        $invited = $book('Sample invitation', '12:00', null, 'With @'.GUEST);
        $db->execute('INSERT INTO teremfoglalas_meghivottak (foglalasid, email) VALUES (?, ?)', [$invited, GUEST]);
        file_put_contents(trial_shared().'/instances.json', json_encode(['label' => $label, 'single' => $single, 'group' => $group,
            'members' => $members, 'invited' => $invited]));
        // the built-in writers' events: a teacher's lesson and substitution, a booking's and a booking group's, each with its marker
        $former = static fn (string $key, string $marker, string $date, string $start): array => ['id' => 'dg'.sha1($key), 'summary' => 'Old title',
            'start' => $at($date, $start), 'end' => $at($date, '23:00'), 'extendedProperties' => ['private' => ['digiszter' => $marker, 'hash' => 'sample']]];
        $made = [
            trial_call('POST', 'calendars/'.rawurlencode(TEACHER).'/events', $former($teacherKeys[0], 'orarend', $day(1), '08:00')),
            trial_call('POST', 'calendars/'.rawurlencode(TEACHER).'/events', $former($teacherKeys[1], 'orarend', $day(1), '09:00')),
            trial_call('POST', 'calendars/'.rawurlencode(LABEL_CALENDAR).'/events', $former('cimke|'.$single, 'cimke', $day(2), '08:00')),
            trial_call('POST', 'calendars/'.rawurlencode(LABEL_CALENDAR).'/events', $former('cimke-csoport|'.$group, 'cimke', $day(2), '10:00')),
            trial_call('POST', 'calendars/'.rawurlencode(LABEL_CALENDAR).'/events', ['id' => 'personal0002', 'summary' => 'Added by hand',
                'start' => $at($day(2), '14:00'), 'end' => $at($day(2), '15:00')]),
        ];
        $expect(array_map(static fn (array $answer): int => $answer[0], $made) === [200, 200, 200, 200, 200],
            '4 bookings of a label (one single, a group of two, one with a guest), 4 built-in writers\' events and a person\'s event');
        file_put_contents(trial_shared().'/calls.log', '');
        break;
    case 'teacher':
        $teacherSync();
        $p = $path(TEACHER);
        $expect(array_values(array_filter(trial_calls(), static fn (string $c): bool => str_starts_with($c, 'TOKEN'))) === ['TOKEN sub='.TEACHER],
            'one token, for the teacher');
        $expect($writes() === ["POST $p token(".TEACHER.') 409', "PATCH $p/".$id($teacherKeys[0]).' token('.TEACHER.') 200',
            "POST $p token(".TEACHER.') 409', "PATCH $p/".$id($teacherKeys[1]).' token('.TEACHER.') 200', "POST $p token(".TEACHER.') 200'],
            'the lesson and the substitution taken over at their ids, the duty created: '.implode(' | ', $writes()));
        $events = $live(trial_events(TEACHER));
        $expect(array_keys($events) === array_map($id, $teacherKeys), 'no second event: the built-in writer\'s ids, also for the keys not beginning with the owner');
        $expect(array_map(static fn (array $e): string => $e['summary'].'|'.($e['extendedProperties']['private']['sos_owner'] ?? '').'|'
            .($e['extendedProperties']['private']['digiszter'] ?? ''), array_values($events)) === ['Sample lesson 1|orarend|orarend', 'Sample lesson 2|orarend|orarend',
            'Sample lesson 3|orarend|orarend'], 'the host\'s titles, its owner, the built-in writer\'s marker kept (the way back stays open)');
        break;
    case 'teacher-again':
    case 'label-again':
    case 'linked-again':
        file_put_contents(trial_shared().'/calls.log', '');
        $argv[1] === 'teacher-again' ? $teacherSync() : $labelRound();
        $expect($writes() === [], 'nothing written');
        break;
    case 'label':
        $s = $state();
        $labelRound();
        $p = $path(LABEL_CALENDAR);
        $robot = 'token(robot@example.org)';
        $single = $id('cimke|'.$s['single']);
        $group = $id('cimke-csoport|'.$s['group']);
        $invited = $id('cimke|'.$s['invited']);
        $expect($writes() === ["POST $p $robot 409", "PATCH $p/$single $robot 200", "POST $p $robot 409", "PATCH $p/$group $robot 200", "POST $p $robot 200"],
            'the booking\'s and the group\'s built-in writer events taken over at their ids, the new one created: '.implode(' | ', $writes()));
        $events = $live(trial_events(LABEL_CALENDAR));
        ksort($events);
        $expected = [$single, $group, $invited, 'personal0002'];
        sort($expected);
        $expect(array_keys($events) === $expected, 'no second event; the person\'s event left alone');
        $expect(str_contains((string) ($events[$group]['summary'] ?? ''), 'Sample group') && ($events[$group]['extendedProperties']['private']['sos_key'] ?? '')
            === 'cimke-csoport|'.$s['group'] && ($events[$group]['extendedProperties']['private']['digiszter'] ?? '') === 'cimke', 'the group\'s one event, under its key, the built-in writer\'s marker kept');
        $expect(array_column($events[$invited]['attendees'] ?? [], 'email') === [GUEST] && (array) json_decode((string) @file_get_contents(trial_shared().'/invited.json'), true) === [GUEST],
            'the guest of the booking\'s note on its event, invited by the calendar once');
        $expect(($events['personal0002']['summary'] ?? '') === 'Added by hand' && !isset($events['personal0002']['extendedProperties']), 'the person\'s event untouched');
        break;
    case 'linked':
        // a booking bound to an event made in the calendar (as an import binds them): first seen with a fingerprint not its own
        $s = $state();
        $room = (int) ($db->fetch("SELECT teremid FROM termek WHERE nev = 'Sample room 101'")['teremid'] ?? 0);
        $user = (int) ($db->fetch('SELECT MIN(felhasznaloid) AS id FROM digiszter_felhasznalok')['id'] ?? 1);
        $db->execute("INSERT INTO teremfoglalasok (teremid, datum, kezdes, vege, cim, felhasznaloid, allapot, cimkeid, megjegyzes, letrehozva)
            VALUES (?, ?, '16:00', '17:00', 'Sample linked', ?, 'jovahagyva', ?, ?, UNIX_TIMESTAMP())", [$room, $day(2), $user, $s['label'], 'With @'.GUEST]);
        $booking = (int) $db->fetch('SELECT MAX(foglalasid) AS id FROM teremfoglalasok')['id'];
        $db->execute('INSERT INTO teremfoglalas_meghivottak (foglalasid, email) VALUES (?, ?)', [$booking, GUEST]);
        $made = trial_call('POST', 'calendars/'.rawurlencode(LABEL_CALENDAR).'/events', ['id' => LINKED, 'summary' => 'Made by hand', 'description' => 'Their notes',
            'start' => $at($day(2), '15:30'), 'end' => $at($day(2), '17:00'), 'attendees' => [['email' => HAND]], 'extendedProperties' => ['private' => ['their' => 'kept']]]);
        $db->execute("INSERT INTO teremfoglalas_google (foglalasid, naptar, esemeny, lenyomat, google_lenyomat, importalt) VALUES (?, ?, ?, 'imported', '', 1)",
            [$booking, LABEL_CALENDAR, LINKED]);
        file_put_contents(trial_shared().'/instances.json', json_encode($s + ['linked' => $booking]));
        file_put_contents(trial_shared().'/calls.log', '');
        $labelRound();
        $p = $path(LABEL_CALENDAR).'/'.LINKED;
        $robot = 'token(robot@example.org)';
        $expect($made[0] === 200 && $writes() === ["PATCH $p $robot 200", "PATCH $p $robot 200"],
            'the bound event written in place: its fields, then the host\'s guest; nothing created: '.implode(' | ', $writes()));
        $event = trial_events(LABEL_CALENDAR)[LINKED] ?? [];
        $private = $event['extendedProperties']['private'] ?? [];
        $expect(str_contains((string) ($event['summary'] ?? ''), 'Sample linked') && ($event['start']['dateTime'] ?? '') === $day(2).'T16:00:00'
            && ($event['description'] ?? '') === 'Their notes', 'the booking\'s title and time over it, its description kept');
        $expect(array_column($event['attendees'] ?? [], 'email') === [HAND, GUEST] && array_slice((array) json_decode((string) @file_get_contents(trial_shared().'/invited.json'), true), 1)
            === [HAND, GUEST], 'the guest of the booking\'s note added, the one added by hand kept (the guest list sent with its invitations)');
        $expect(($private['their'] ?? '') === 'kept' && ($private['sos_p_guests'] ?? '') === GUEST && !isset($private['sos_owner'], $private['sos_key']),
            'the calendar\'s properties kept, the host\'s guest marked; it stays the calendar\'s event (no owner, no key)');
        break;
    case 'watched':
        // made in the calendar by hand, naming the sample room: the watcher brings it in (in the importer's name), the rest is listed
        $s = $state();
        $made = trial_call('POST', 'calendars/'.rawurlencode(LABEL_CALENDAR).'/events', ['id' => WATCHED, 'summary' => '101. Made in the calendar',
            'start' => $at($day(3), '09:00'), 'end' => $at($day(3), '10:00')]);
        file_put_contents(trial_shared().'/calls.log', '');
        passthru('php bin/utemezo.php --futtat cimkenaptar-figyelo', $code);
        $booking = $db->fetch("SELECT f.foglalasid, f.allapot, f.kezdes, f.vege, f.cimkeid, g.importalt FROM teremfoglalasok f JOIN teremfoglalas_google g USING (foglalasid)
            WHERE f.cim = 'Made in the calendar' AND f.datum = ? AND g.naptar = ? AND g.esemeny = ?", [$day(3), LABEL_CALENDAR, WATCHED]);
        $expect($made[0] === 200 && $code === 0 && $writes() === [], 'the watcher ran with the integration off and the binding on, and only read: '.implode(' | ', $writes()));
        $expect($booking !== null && [$booking['allapot'], $booking['kezdes'], $booking['vege'], (int) $booking['cimkeid'], (int) $booking['importalt']]
            === ['jovahagyva', '09:00', '10:00', $s['label'], 1], 'the event brought in as an approved booking of the label, bound to it as imported');
        $expect($db->fetch("SELECT 1 AS x FROM teremfoglalas_google_jelzesek WHERE cimkeid = ? AND ok = 'nincs_terem' AND cim = 'Added by hand' AND lezarva IS NULL", [$s['label']]) !== null,
            'the person\'s event (no room in its title) listed as not brought in');
        file_put_contents(trial_shared().'/calls.log', '');
        $labelRound();
        $expect($writes() === [], 'the label\'s round leaves the brought-in event alone (the same fingerprints): '.implode(' | ', $writes()));
        break;
    case 'linked-gone':
        $s = $state();
        $db->execute("UPDATE teremfoglalasok SET allapot = 'lemondva' WHERE foglalasid = ?", [$s['linked']]);
        file_put_contents(trial_shared().'/calls.log', '');
        $labelRound();
        $p = $path(LABEL_CALENDAR).'/'.LINKED;
        $robot = 'token(robot@example.org)';
        $expect($writes() === ["PATCH $p $robot 200", "DELETE $p $robot 204"], 'the cancelled booking\'s event: the host\'s guest off, then deleted: '.implode(' | ', $writes()));
        $event = trial_events(LABEL_CALENDAR)[LINKED] ?? [];
        $expect(($event['status'] ?? '') === 'cancelled' && array_column($event['attendees'] ?? [], 'email') === [HAND], 'deleted, the hand guest left');
        break;
    case 'clean':
        $label = (int) ($db->fetch('SELECT cimkeid FROM foglalas_cimkek WHERE nev = ?', [LABEL])['cimkeid'] ?? 0);
        $db->execute('DELETE m FROM teremfoglalas_meghivottak m JOIN teremfoglalasok f USING (foglalasid) WHERE f.cimkeid = ?', [$label]);
        $db->execute('DELETE g FROM teremfoglalas_google g JOIN teremfoglalasok f USING (foglalasid) WHERE f.cimkeid = ?', [$label]);
        $db->execute('DELETE FROM teremfoglalasok WHERE cimkeid = ?', [$label]);
        $db->execute('DELETE FROM foglalas_cimkek WHERE cimkeid = ?', [$label]);
        $db->execute('DELETE FROM google_naptar_valtozasok WHERE tanarid = ?', [NaptarValtozas::LABEL_BOOKINGS.$label]);
        $db->execute('DELETE FROM teremfoglalas_google_jelzesek WHERE cimkeid = ?', [$label]);
        $db->execute("DELETE FROM calendar_sync_state WHERE instance IN ('teacher', 'label')");
        echo "  cleaned\n";
        break;
    default:
        fwrite(STDERR, "usage: instances.php seed|teacher|teacher-again|label|label-again|linked|linked-again|watched|linked-gone|clean\n");
        exit(2);
}
exit($ok ? 0 : 1);
