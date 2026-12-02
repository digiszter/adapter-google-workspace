<?php
// The sample Google Calendar API and its token endpoint over TLS for the host trial: the adapter's own
// FakeGoogleCalendarApi behind a self-signed certificate, and a token endpoint that checks the JWT bearer assertion
// (RS256, signed with the key whose public half the trial writes to <shared>/sa-public.pem; issuer, audience, scope,
// subject) and issues short tokens. An API call without an issued token is a 401; `Bearer by-hand` is a person's change
// (and `POST /trial/expire-sync` by hand drops every sync token, as Google may).
// Writes its public key's pin to <shared>/pin, every call to <shared>/calls.log and the events and the invited guests after
// each call to <shared>/events.json and <shared>/invited.json. School OS never calls a loopback address, so it listens on
// a private one.
// Usage: php host-trial/mock-server.php <adapter dir> <host dir> <shared dir> <address> <port>
declare(strict_types=1);

[, $adapter, $host, $shared, $address, $port] = $argv;
require $host.'/vendor/autoload.php';
require $adapter.'/src/Json.php';
require $adapter.'/tests/Support/FakeGoogleCalendarApi.php';

use SchoolOsAdapter\GoogleWorkspace\Tests\Support\FakeGoogleCalendarApi;

const ISSUER = 'calendar-sync@example-project.example.org';
const SCOPE = 'https://www.googleapis.com/auth/calendar.events';

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'calendar.example.test'], $key), null, $key, 1);
openssl_x509_export_to_file($cert, $shared.'/cert.pem');
openssl_pkey_export_to_file($key, $shared.'/key.pem');
$public = openssl_pkey_get_details($key)['key'];
$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $public), true);
file_put_contents($shared.'/pin', 'sha256//'.base64_encode(hash('sha256', $der, true)));

$google = new FakeGoogleCalendarApi();
$tokens = [];
$b64 = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true);
$token = static function (string $body) use (&$tokens, $shared, $address, $port, $b64): array {
    parse_str($body, $form);
    $parts = explode('.', (string) ($form['assertion'] ?? ''));
    $publicKey = @file_get_contents($shared.'/sa-public.pem');
    if (($form['grant_type'] ?? '') !== 'urn:ietf:params:oauth:grant-type:jwt-bearer' || count($parts) !== 3 || $publicKey === false
        || openssl_verify($parts[0].'.'.$parts[1], $b64($parts[2]), $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
        return [400, ['error' => 'invalid_grant'], 'TOKEN refused: signature'];
    }
    $claims = json_decode($b64($parts[1]), true);
    $now = time();
    if (($claims['iss'] ?? '') !== ISSUER || ($claims['aud'] ?? '') !== "https://$address:$port/token" || ($claims['scope'] ?? '') !== SCOPE
        || ($claims['exp'] ?? 0) < $now || ($claims['iat'] ?? 0) > $now + 60) {
        return [400, ['error' => 'invalid_grant'], 'TOKEN refused: claims'];
    }
    $issued = 'tok-'.bin2hex(random_bytes(8));
    $tokens[$issued] = (string) ($claims['sub'] ?? '');
    return [200, ['access_token' => $issued, 'token_type' => 'Bearer', 'expires_in' => 3600], 'TOKEN sub='.($claims['sub'] ?? '-')];
};

$context = stream_context_create(['ssl' => ['local_cert' => $shared.'/cert.pem', 'local_pk' => $shared.'/key.pem']]);
$server = stream_socket_server('ssl://'.$address.':'.$port, $no, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "no server: $error\n");
    exit(1);
}
file_put_contents($shared.'/events.json', '{}');
file_put_contents($shared.'/ready', '1');
while (true) {
    $client = @stream_socket_accept($server, 600);
    if ($client === false) {
        continue;
    }
    $head = '';
    while (!str_contains($head, "\r\n\r\n") && ($line = fgets($client)) !== false) {
        $head .= $line;
    }
    if ($head === '') {
        file_put_contents($shared.'/handshakes.log', "closed before a request\n", FILE_APPEND);
        fclose($client);
        continue;
    }
    preg_match('/^content-length:\s*(\d+)/mi', $head, $m);
    $body = isset($m[1]) && (int) $m[1] > 0 ? (string) stream_get_contents($client, (int) $m[1]) : '';
    [$method, $target] = explode(' ', explode("\r\n", $head)[0]) + ['', ''];
    $headers = [];
    foreach (array_slice(explode("\r\n", trim($head)), 1) as $line) {
        [$name, $value] = array_map('trim', explode(':', $line, 2) + [1 => '']);
        $headers[implode('-', array_map('ucfirst', explode('-', strtolower($name))))] = $value;
    }
    if ($method === 'POST' && $target === '/token') {
        [$status, $answer, $log] = $token($body);
        $answer = (string) json_encode($answer);
    } else {
        $bearer = preg_match('/^Bearer (\S+)$/', $headers['Authorization'] ?? '', $t) === 1 ? $t[1] : '';
        $who = $bearer === 'by-hand' ? 'by-hand' : (isset($tokens[$bearer]) ? 'token('.$tokens[$bearer].')' : 'no-token');
        if ($who === 'by-hand' && $method === 'POST' && $target === '/trial/expire-sync') {
            $google->expireSyncTokens();
            [$status, $answer] = [204, ''];
        } elseif ($who === 'no-token') {
            [$status, $answer] = [401, '{"error":{"errors":[{"reason":"authError"}]}}'];
        } else {
            $response = $google->send('core.calendar', 'trial', $method, 'https://calendar.example.test'.$target,
                array_intersect_key($headers, ['If-Match' => 1]), $body);
            [$status, $answer] = [$response->getStatusCode(), (string) $response->getBody()];
        }
        $log = "$method ".strtok($target, '?')." $who $status";
    }
    file_put_contents($shared.'/calls.log', $log."\n", FILE_APPEND);
    file_put_contents($shared.'/events.json', json_encode($google->events));
    file_put_contents($shared.'/invited.json', json_encode($google->invited));
    fwrite($client, "HTTP/1.1 $status X\r\nContent-Type: application/json\r\nContent-Length: ".strlen($answer)."\r\nConnection: close\r\n\r\n".$answer);
    fclose($client);
}
