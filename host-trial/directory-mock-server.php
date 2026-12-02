<?php
// The sample Admin SDK Directory API, Groups Settings API and token endpoint over TLS for the directory host trial: the
// adapter's own FakeGoogleDirectoryApi behind a self-signed certificate, and a token endpoint that checks the JWT bearer
// assertion (RS256, signed with a key of its issuer, whose public halves the trial writes to <shared>/keys/<issuer>/*.pem;
// audience, lifetime) and issues short tokens carrying the assertion's issuer, subject and scopes. An API call without an
// issued token is a 401, one whose token's scopes do not allow it (FakeGoogleDirectoryApi::allows()) a 403
// `insufficientPermissions`: the least privilege of each binding is the token's, as at Google.
// `/trial/seed` (`Bearer by-hand`) takes the sample organisation's state, `/trial/faults` the next answers' faults.
// Writes its public key's pin to <shared>/pin, every call to <shared>/calls.log and the state after each call to
// <shared>/state.json. School OS never calls a loopback address, so it listens on a private one.
// Usage: php host-trial/directory-mock-server.php <adapter dir> <host dir> <shared dir> <address> <port>
declare(strict_types=1);

[, $adapter, $host, $shared, $address, $port] = $argv;
require $host.'/vendor/autoload.php';
require $adapter.'/src/Json.php';
require $adapter.'/tests/Support/FakeGoogleDirectoryApi.php';

use SchoolOs\ModuleApi\Integration\OutboundFailure;
use SchoolOs\ModuleApi\Integration\Outcome;
use SchoolOsAdapter\GoogleWorkspace\Tests\Support\FakeGoogleDirectoryApi;

const DOMAINS = ['example.org', 'students.example.org', 'branch.example.org'];

$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'directory.example.test'], $key), null, $key, 1);
openssl_x509_export_to_file($cert, $shared.'/cert.pem');
openssl_pkey_export_to_file($key, $shared.'/key.pem');
$public = openssl_pkey_get_details($key)['key'];
$der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $public), true);
file_put_contents($shared.'/pin', 'sha256//'.base64_encode(hash('sha256', $der, true)));
@mkdir($shared.'/keys', 0700, true);

$google = new FakeGoogleDirectoryApi(DOMAINS);
/** @var array<string,array{iss:string,sub:string,scopes:list<string>}> $tokens */
$tokens = [];
$b64 = static fn (string $part): string => (string) base64_decode(strtr($part, '-_', '+/'), true);
$token = static function (string $body) use (&$tokens, $shared, $address, $port, $b64): array {
    parse_str($body, $form);
    $parts = explode('.', (string) ($form['assertion'] ?? ''));
    $claims = count($parts) === 3 ? json_decode($b64($parts[1]), true) : null;
    $issuer = is_array($claims) && is_string($claims['iss'] ?? null) && preg_match('/^[a-z0-9.@-]+$/', $claims['iss']) === 1 ? $claims['iss'] : '';
    // every key the issuer has (two while one is rotated)
    $valid = $issuer !== '' && array_filter(glob($shared.'/keys/'.$issuer.'/*.pem') ?: [],
        static fn (string $file): bool => openssl_verify($parts[0].'.'.$parts[1], $b64($parts[2]), (string) file_get_contents($file), OPENSSL_ALGO_SHA256) === 1) !== [];
    if (($form['grant_type'] ?? '') !== 'urn:ietf:params:oauth:grant-type:jwt-bearer' || !$valid) {
        return [400, ['error' => 'invalid_grant'], 'TOKEN refused: signature'];
    }
    $now = time();
    if (($claims['aud'] ?? '') !== "https://$address:$port/token" || ($claims['exp'] ?? 0) < $now || ($claims['iat'] ?? 0) > $now + 60) {
        return [400, ['error' => 'invalid_grant'], 'TOKEN refused: claims'];
    }
    $issued = 'tok-'.bin2hex(random_bytes(8));
    $scopes = array_values(array_filter(explode(' ', (string) ($claims['scope'] ?? ''))));
    $tokens[$issued] = ['iss' => $issuer, 'sub' => (string) ($claims['sub'] ?? ''), 'scopes' => $scopes];
    return [200, ['access_token' => $issued, 'token_type' => 'Bearer', 'expires_in' => 3600], "TOKEN iss=$issuer sub=".($claims['sub'] ?? '-')];
};
$seed = static function (array $operations) use (&$google): void {
    foreach ($operations as $op) {
        match ($op[0] ?? '') {
            'reset' => $google = new FakeGoogleDirectoryApi(DOMAINS),
            'user' => $google->seedUser((string) $op[1], (string) ($op[2] ?? 'Sample'), (string) ($op[3] ?? 'Teacher'), (array) ($op[4] ?? [])),
            'group' => $google->seedGroup((string) $op[1], array_values((array) ($op[2] ?? [])), isset($op[3]) ? (bool) $op[3] : null),
            default => throw new InvalidArgumentException('unknown seed operation'),
        };
    }
};
$state = static function () use (&$google): string {
    return (string) json_encode(['users' => $google->users, 'groups' => $google->groups, 'members' => $google->members,
        'settings' => $google->settings, 'passwordsSet' => $google->passwordsSet]);
};

$context = stream_context_create(['ssl' => ['local_cert' => $shared.'/cert.pem', 'local_pk' => $shared.'/key.pem']]);
$server = stream_socket_server('ssl://'.$address.':'.$port, $no, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if ($server === false) {
    fwrite(STDERR, "no server: $error\n");
    exit(1);
}
file_put_contents($shared.'/state.json', $state());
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
    $bearer = preg_match('/^Bearer (\S+)$/', $headers['Authorization'] ?? '', $t) === 1 ? $t[1] : '';
    $extra = '';
    $log = null;
    if ($method === 'POST' && $target === '/token') {
        [$status, $answer, $log] = $token($body);
        $answer = (string) json_encode($answer);
    } elseif (str_starts_with($target, '/trial/') && $bearer === 'by-hand') {
        $data = (array) json_decode($body, true);
        if ($target === '/trial/seed') {
            $seed($data);
        } elseif ($target === '/trial/faults') {
            $google->faults = array_values(array_filter($data['faults'] ?? [], 'is_array'));
            $google->loseAnswers = (int) ($data['lose'] ?? 0);
        }
        [$status, $answer] = [200, $state()];
    } else {
        $grant = $tokens[$bearer] ?? null;
        $url = 'https://directory.example.test'.$target;
        $path = strtok($target, '?');
        if ($grant === null) {
            [$status, $answer] = [401, '{"error":{"code":401,"message":"Invalid Credentials","errors":[{"reason":"authError"}]}}'];
        } elseif (array_intersect($grant['scopes'], FakeGoogleDirectoryApi::allows($method, $url)) === []) {
            [$status, $answer] = [403, '{"error":{"code":403,"message":"Request had insufficient authentication scopes.","errors":[{"reason":"insufficientPermissions"}]}}'];
        } else {
            try {
                $response = $google->send('core.directory', 'trial', $method, $url, [], $body);
                [$status, $answer] = [$response->getStatusCode(), (string) $response->getBody()];
                $after = $response->getHeaderLine('Retry-After');
                $extra = $after === '' ? '' : "Retry-After: $after\r\n";
            } catch (OutboundFailure $e) {
                // a lost answer: the call was done, the connection closes without one
                file_put_contents($shared.'/calls.log', "$method $path ".($grant['iss'] ?? '-')." lost\n", FILE_APPEND);
                file_put_contents($shared.'/state.json', $state());
                fclose($client);
                continue;
            }
        }
        $log = "$method $path ".($grant['iss'] ?? 'no-token')." $status";
    }
    file_put_contents($shared.'/calls.log', $log."\n", FILE_APPEND);
    file_put_contents($shared.'/state.json', $state());
    fwrite($client, "HTTP/1.1 $status X\r\nContent-Type: application/json\r\n{$extra}Content-Length: ".strlen($answer)."\r\nConnection: close\r\n\r\n".$answer);
    fclose($client);
}
