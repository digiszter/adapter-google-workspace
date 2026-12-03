<?php
// The trial's checks: what the sample calendar holds (<shared>/events.json), what it was asked (<shared>/calls.log) and
// what School OS decides from its settings. Run in the host directory, with MOCK_SHARED and MOCK_ADDRESS.
// Usage: php <adapter>/host-trial/check.php first|quiet|byhand|restored|cancel|cancelled|nowrite|notoken|handback
declare(strict_types=1);
require getcwd().'/bootstrap.php';
require __DIR__.'/lib.php';

use Digiszter\Core\Database\Db;
use Digiszter\Core\ModuleHost\IntegrationBindings;
use Digiszter\Domain\Termek\PortaCalendar;
use Digiszter\Domain\Termek\PorterCalendarSync;

$ok = true;
$expect = static function (bool $condition, string $what) use (&$ok): void {
    echo ($condition ? '  ok   ' : '  FAIL ').$what."\n";
    $ok = $ok && $condition;
};
$events = trial_events();
$calls = trial_calls();
$writes = array_values(array_filter($calls, static fn (string $c): bool => preg_match('/^(POST|PATCH|PUT|DELETE) \/calendar/', $c) === 1));
[$first, $second] = trial_bookings();
$a = PortaCalendar::eventId($first);
$b = PortaCalendar::eventId($second);
$path = '/calendar/v3/calendars/'.rawurlencode(TRIAL_CALENDAR).'/events';
$private = static fn (string $id): array => (array) ($events[$id]['extendedProperties']['private'] ?? []);
$live = static fn (string $id): bool => isset($events[$id]) && ($events[$id]['status'] ?? '') !== 'cancelled';
$who = static fn (string $c): string => explode(' ', $c)[2] ?? '';

switch ($argv[1]) {
    case 'first':
        $expect(array_values(array_filter($calls, static fn (string $c): bool => str_starts_with($c, 'TOKEN'))) === ['TOKEN sub=robot@example.org'],
            'one token, for the acting account');
        $expect(array_filter($calls, static fn (string $c): bool => !str_starts_with($c, 'TOKEN') && $who($c) !== 'token(robot@example.org)') === [],
            'every API call with the host\'s token');
        $expect(count($writes) === 3 && in_array("POST $path token(robot@example.org) 409", $writes, true) && in_array("PATCH $path/$a token(robot@example.org) 200", $writes, true)
            && in_array("POST $path token(robot@example.org) 200", $writes, true), 'the built-in writer\'s event taken over in one write, the new one created: '.implode(' | ', $writes));
        $expect(($events[$a]['summary'] ?? '') === 'Sample Guest – Sample meeting' && $private($a)['sos_key'] === 'porta|'.$first && $private($a)['digiszter'] === 'porta',
            'the built-in writer\'s event at its id: the booking\'s title, its key, its marker kept');
        $expect($live($b) && $private($b)['sos_owner'] === 'porta' && $private($b)['digiszter'] === 'porta' && ($events[$b]['transparency'] ?? '') === 'transparent',
            'the new event at the id the built-in writer derives, with its marker, not busy');
        $expect(count(array_filter($events, static fn (array $e): bool => ($e['status'] ?? '') !== 'cancelled')) === 4, 'no second event: 4 live');
        $expect($live(PortaCalendar::eventId(999999)) && $live('personal0001'), 'an orphaned event of the built-in writer and the person\'s event are left alone');
        break;
    case 'quiet':
        $expect($writes === [], 'nothing written');
        $expect(count(array_filter($calls, static fn (string $c): bool => str_starts_with($c, 'TOKEN'))) === 1, 'one token for the whole run');
        break;
    case 'byhand':
        $expect(trial_call('PATCH', 'calendars/'.rawurlencode(TRIAL_CALENDAR).'/events/'.$a, ['summary' => 'Changed by hand', 'colorId' => '3'])[0] === 200, 'changed by hand');
        file_put_contents(trial_shared().'/calls.log', '');
        break;
    case 'restored':
        $expect($writes === ["PATCH $path/$a token(robot@example.org) 200"], 'one write: '.implode(' | ', $writes));
        $expect(($events[$a]['summary'] ?? '') === 'Sample Guest – Sample meeting' && ($events[$a]['colorId'] ?? '') === '3',
            'the title is the booking\'s again; the colour the person chose stays');
        break;
    case 'cancel':
        Db::fromConfig()->execute('UPDATE teremfoglalasok SET portan = 0 WHERE foglalasid = ?', [$second]);
        echo "  the second booking no longer at the desk\n";
        break;
    case 'cancelled':
        $expect($writes === ["DELETE $path/$b token(robot@example.org) 204"], 'one delete: '.implode(' | ', $writes));
        $expect(!$live($b) && $live($a) && $live('personal0001') && $live(PortaCalendar::eventId(999999)), 'only that event deleted');
        break;
    case 'nowrite':
    case 'notoken':
        $expect($writes === [], 'nothing written');
        if ($argv[1] === 'notoken') {
            $expect($calls === [], 'not a single call: the host refused the subject before any request');
        }
        $row = Db::fromConfig()->fetch("SELECT eredmeny, uzenet FROM utemezett_feladatok WHERE nev = 'naptarszinkron'") ?: [];
        echo '  '.json_encode($row, JSON_UNESCAPED_UNICODE)."\n";
        $expect(($row['eredmeny'] ?? '') !== 'ok', 'the job failed');
        break;
    case 'handback':
        // the binding switched off: the built-in writer is the porter calendar's writer again, and finds the events
        $expect(!PorterCalendarSync::takesOver(IntegrationBindings::configured()), 'the switched-off binding gives the calendar back');
        $expect($private($a)['digiszter'] === PortaCalendar::MARKER && $events[$a]['id'] === PortaCalendar::eventId($first),
            'the built-in writer lists it by its marker and matches it by its id');
        break;
}
exit($ok ? 0 : 1);
