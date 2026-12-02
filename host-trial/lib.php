<?php
// The trial's shared helpers: the sample calendar's address, a person's call to it, and what it holds and was asked.
declare(strict_types=1);

const TRIAL_CALENDAR = 'porter@group.calendar.example.test';

function trial_shared(): string
{
    return (string) getenv('MOCK_SHARED');
}

/**
 * A person's call to the sample calendar (not School OS's: `Bearer by-hand`); a path beginning with / is the sample
 * server's own (`/trial/expire-sync`).
 *
 * @param ?array<string,mixed> $body
 * @return array{int,array<string,mixed>}
 */
function trial_call(string $method, string $path, ?array $body = null): array
{
    $context = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        'http' => ['method' => $method, 'ignore_errors' => true, 'header' => "Content-Type: application/json\r\nAuthorization: Bearer by-hand\r\n",
            'content' => $body === null ? '' : json_encode($body)]]);
    $answer = (string) file_get_contents('https://'.getenv('MOCK_ADDRESS').(str_starts_with($path, '/') ? $path : '/calendar/v3/'.$path), false, $context);
    $status = (int) (explode(' ', $http_response_header[0] ?? '')[1] ?? 0);
    return [$status, (array) json_decode($answer, true)];
}

/** @return array<string,array<string,mixed>> a sample calendar's events (the porter's, unless named), cancelled ones too */
function trial_events(string $calendar = TRIAL_CALENDAR): array
{
    return (array) (json_decode((string) file_get_contents(trial_shared().'/events.json'), true)[$calendar] ?? []);
}

/** @return list<string> the calls since the log was emptied */
function trial_calls(): array
{
    return array_values(array_filter(explode("\n", (string) file_get_contents(trial_shared().'/calls.log'))));
}

/** @return list<int> the sample bookings' ids */
function trial_bookings(): array
{
    return (array) json_decode((string) file_get_contents(trial_shared().'/bookings.json'), true);
}
