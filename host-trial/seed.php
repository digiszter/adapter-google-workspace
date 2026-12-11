<?php
// The trial's sample data: in the developer host's synthetic database a room of its own (a number the sample school's
// rooms do not have, so a title naming it names no other room) and three bookings (the first two shown at the
// porter's desk, tomorrow and the day after; the third not), and in the sample calendar the built-in writer's events (the
// first booking's, and one of a booking long gone) and a person's own event. With `clean`, only the removal.
// Usage: php host-trial/seed.php [clean]   (run in the host directory, with MOCK_ADDRESS)
declare(strict_types=1);
require getcwd().'/bootstrap.php';
require __DIR__.'/lib.php';

use Digiszter\Core\Database\Db;
use Digiszter\Core\Time\Dates;

$db = Db::fromConfig();
$db->execute("DELETE f FROM teremfoglalasok f JOIN termek t ON t.teremid = f.teremid WHERE t.nev = 'Sample room 909'");
$db->execute("DELETE FROM termek WHERE nev = 'Sample room 909'");
$db->execute("DELETE FROM calendar_sync_state WHERE instance = 'porter'");
$db->execute("DELETE FROM utemezett_feladatok WHERE nev = 'naptarszinkron'");
if (($argv[1] ?? '') === 'clean') {
    echo "  cleaned\n";
    exit(0);
}
$db->execute("INSERT INTO termek (nev, szam, aktiv, tipus) VALUES ('Sample room 909', '909', 1, 'terem')");
$room = (int) $db->fetch("SELECT teremid FROM termek WHERE nev = 'Sample room 909'")['teremid'];
$user = (int) ($db->fetch('SELECT MIN(felhasznaloid) AS id FROM digiszter_felhasznalok')['id'] ?? 1);
$day = static fn (int $days): string => (new DateTimeImmutable('now', Dates::zone()))->modify("+$days days")->format('Y-m-d');
$ids = [];
foreach ([['Sample meeting', 1, 1], ['Sample visit', 2, 1], ['Not at the desk', 1, 0]] as [$title, $days, $desk]) {
    $db->execute("INSERT INTO teremfoglalasok (teremid, datum, kezdes, vege, cim, felhasznaloid, allapot, portan, vendegek, letrehozva)
        VALUES (?, ?, '08:00', '09:30', ?, ?, 'jovahagyva', ?, 'Sample Guest', UNIX_TIMESTAMP())", [$room, $day($days), $title, $user, $desk]);
    $ids[] = (int) $db->fetch('SELECT MAX(foglalasid) AS id FROM teremfoglalasok')['id'];
}
file_put_contents(trial_shared().'/bookings.json', json_encode($ids));
// the built-in writer's events: the first booking's (its id from the key, its marker and hash) and an orphaned one's
$former = static fn (string $key, string $title, string $date): array => ['id' => 'dg'.sha1($key), 'summary' => $title,
    'start' => ['dateTime' => $date.'T08:00:00', 'timeZone' => 'Europe/Budapest'], 'end' => ['dateTime' => $date.'T09:30:00', 'timeZone' => 'Europe/Budapest'],
    'transparency' => 'transparent', 'extendedProperties' => ['private' => ['digiszter' => 'porta', 'hash' => 'sample']]];
$ok = trial_call('POST', 'calendars/'.rawurlencode(TRIAL_CALENDAR).'/events', $former('porta|'.$ids[0], 'Sample Guest – Old title', $day(1)))[0] === 200
    && trial_call('POST', 'calendars/'.rawurlencode(TRIAL_CALENDAR).'/events', $former('porta|999999', 'Sample Guest – Gone', $day(1)))[0] === 200
    && trial_call('POST', 'calendars/'.rawurlencode(TRIAL_CALENDAR).'/events', ['id' => 'personal0001', 'summary' => 'A person\'s own note',
        'start' => ['date' => $day(1)], 'end' => ['date' => $day(2)]])[0] === 200;
echo $ok ? "  1 room, 3 bookings, 3 calendar events\n" : "  the sample calendar refused the events\n";
exit($ok ? 0 : 1);
