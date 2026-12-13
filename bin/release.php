<?php

// What the release workflow decides and the package it builds (.github/workflows/release.yml), from the git history
// alone: no version, changelog entry or hash is written by hand anywhere.
//
//   php bin/release.php plan --releases FILE [--sha REV] [--repository OWNER/NAME] [--raise auto|minor|major] [--notes FILE]
//   php bin/release.php build --version X.Y.Z --out DIR [--sha REV]
//
// plan    Whether REV (default HEAD) needs a release, and which version. FILE is the repository's releases
//         (`gh release list --json tagName,isDraft,isPrerelease`); the last published one (the highest X.Y.Z that is
//         neither a draft nor a pre-release; an earlier release's tag vX.Y.Z counts the same) is the baseline. The package's content at REV (every file `git archive`
//         puts in the package by .gitattributes, composer.json without what Composer ignores in an installed
//         package, and the build's own inputs: .gitattributes and this file) is compared with the baseline's: the
//         same content needs no release, a different one does. The version is the baseline's raised by the largest
//         change among the commits since that touch the package, merges too (Conventional Commits: `type!:` or a
//         BREAKING CHANGE footer breaks, `feat:` adds, anything else fixes; a merge counts by its own subject, or by
//         the pull request's title under GitHub's "Merge pull request #N from …", else only its commits count), at
//         least by what the content itself shows (a new migration marked `-- destructive:` breaks, a changed `require`
//         adds), at least by --raise. 1.0.0 and above: breaks → major, adds → minor, fixes → patch. 0.x: breaks →
//         0.(y+1).0, anything else → 0.y.(z+1) (Composer's ^0.y stops at the next minor); --raise minor makes the
//         next 0.y, only --raise major leaves 0.x (1.0.0). The first release is 0.1.0. The new release's tag is X.Y.Z,
//         without a v. A tag of the version on another commit (X.Y.Z or vX.Y.Z) is skipped (the next patch), one on
//         REV is reused. Prints key=value lines (for GITHUB_OUTPUT; the
//         rest goes to stderr; verify/verify_sha: the release to verify and its commit, the last one when there is
//         nothing to release) and writes the release notes to --notes. A pull request's merge whose title is the subject
//         of one of its own commits adds no line of its own. A repository made from the template that still has the
//         template's name releases nothing (action=none, reason=uninitialized) until bin/init.php has named it.
// build   The package of REV as version X.Y.Z in DIR: `<name>-X.Y.Z.zip` (git archive of REV, its composer.json carrying
//         the version, the files' times REV's) and SHA256SUMS; the same bytes for the same commit and version.
declare(strict_types=1);

const TEMPLATE_PACKAGE = 'digiszter/module-template';
// what Composer reads only from the root package: a change of these is no change of the package a consumer installs
const ROOT_ONLY = ['version', 'require-dev', 'autoload-dev', 'config', 'scripts', 'scripts-descriptions', 'scripts-aliases',
    'repositories', 'minimum-stability', 'prefer-stable'];
// the changes' levels (how much a version moves by them depends on 0.x, see above), and --raise's
const LEVELS = [1 => 'fix', 2 => 'feature', 3 => 'breaking'];
const RAISE = ['auto' => 0, 'minor' => 2, 'major' => 3];
// what decides the package besides its files, so part of it: which files go in and how (.gitattributes: export-ignore,
// export-subst, eol) and the build itself (this file)
const BUILD_INPUTS = ['.gitattributes', 'bin/release.php'];
const CONVENTIONAL = '/^([a-z]+)(?:\([^)]*\))?(!)?: \S/';

function fail(string $message): never
{
    fwrite(STDERR, "bin/release.php: $message\n");
    exit(1);
}

/**
 * @param list<string> $args
 * @param array<string, string> $env
 */
function git(array $args, ?string $input = null, array $env = [], bool $check = true): string
{
    $process = proc_open(['git', ...$args], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
        $env === [] ? null : [...getenv(), ...$env]);
    if (!is_resource($process)) {
        fail('git does not start');
    }
    fwrite($pipes[0], $input ?? '');
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 && $check) {
        fail('git '.implode(' ', $args).': '.trim($err));
    }

    return $out;
}

function commitOf(string $rev): ?string
{
    $sha = trim(git(['rev-parse', '-q', '--verify', $rev.'^{commit}'], check: false));

    return $sha !== '' ? $sha : null;
}

function isAncestor(string $ancestor, string $of): bool
{
    $process = proc_open(['git', 'merge-base', '--is-ancestor', $ancestor, $of], [], $pipes);

    return is_resource($process) && proc_close($process) === 0;
}

/** @return array<mixed>|null composer.json at a commit, null when it has none */
function composerAt(string $commit): ?array
{
    if (trim(git(['ls-tree', '--name-only', $commit, 'composer.json'])) === '') {
        return null;
    }
    $composer = json_decode(git(['show', "$commit:composer.json"]), true);
    is_array($composer) || fail("composer.json at $commit is no JSON object");

    return $composer;
}

/**
 * composer.json as a consumer's Composer reads it: without the root-only keys, in a fixed order
 *
 * @param array<mixed>|null $composer
 */
function consumerComposer(?array $composer): string
{
    if ($composer === null) {
        return '';
    }
    $composer = array_diff_key($composer, array_flip(ROOT_ONLY));
    ksort($composer);

    return (string) json_encode($composer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * The package's files at a commit, as git archive puts them in by that commit's .gitattributes, and the build's inputs
 * (BUILD_INPUTS): path => "mode blob" (composer.json => its consumer's form's hash).
 *
 * @return array<string, string>
 */
function packageOf(string $commit): array
{
    $tar = git(['archive', '--format=tar', $commit]);
    $paths = [];
    $longName = null;
    for ($offset = 0; $offset + 512 <= strlen($tar);) {
        $header = substr($tar, $offset, 512);
        if (trim($header, "\0") === '') {
            break;
        }
        $size = (int) octdec(trim(substr($header, 124, 12), "\0 "));
        $type = $header[156];
        $body = substr($tar, $offset + 512, $size);
        $offset += 512 + (int) ceil($size / 512) * 512;
        if ($type === 'x' && preg_match('/^\d+ path=(.*)$/m', $body, $match) === 1) {
            $longName = $match[1];
            continue;
        }
        $prefix = rtrim(substr($header, 345, 155), "\0");
        $name = $longName ?? ($prefix !== '' ? "$prefix/" : '').rtrim(substr($header, 0, 100), "\0");
        $longName = null;
        if ($type === '0' || $type === "\0" || $type === '2') {
            $paths[$name] = true;
        }
    }
    $files = [];
    foreach (explode("\0", git(['ls-tree', '-r', '-z', '--full-tree', $commit])) as $line) {
        if (preg_match('/^(\d+) \w+ ([0-9a-f]+)\t(.+)$/s', $line, $match) === 1
            && (isset($paths[$match[3]]) || in_array($match[3], BUILD_INPUTS, true))) {
            $files[$match[3]] = $match[1].' '.$match[2];
        }
    }
    if (isset($files['composer.json'])) {
        $files['composer.json'] = 'composer '.hash('sha256', consumerComposer(composerAt($commit)));
    }
    ksort($files);

    return $files;
}

/**
 * @param array<int, string> $argv
 * @param list<string> $names
 *
 * @return array<string, string>
 */
function options(array $argv, array $names): array
{
    $options = [];
    for ($i = 2; $i < count($argv); $i++) {
        $name = substr($argv[$i], 2);
        in_array($name, $names, true) && isset($argv[$i + 1]) || fail("unknown option or no value: {$argv[$i]}");
        $options[$name] = $argv[++$i];
    }

    return $options;
}

/** @return array{int, int, int} */
function parsed(string $version): array
{
    preg_match('/^(\d+)\.(\d+)\.(\d+)$/', $version, $m) === 1 || fail("no X.Y.Z version: $version");

    return [(int) $m[1], (int) $m[2], (int) $m[3]];
}

/** @param array{int, int, int} $version */
function raised(array $version, int $level): string
{
    [$major, $minor, $patch] = $version;

    return match (true) {
        $major === 0 => $level === 3 ? '0.'.($minor + 1).'.0' : "0.$minor.".($patch + 1),
        $level === 3 => ($major + 1).'.0.0',
        $level === 2 => "$major.".($minor + 1).'.0',
        default => "$major.$minor.".($patch + 1),
    };
}

/** @param array<string, string> $options */
function plan(array $options): void
{
    $sha = commitOf($options['sha'] ?? 'HEAD') ?? fail('no such commit: '.($options['sha'] ?? 'HEAD'));
    $raise = RAISE[$options['raise'] ?? 'auto'] ?? fail('--raise: auto, minor or major');
    $composer = composerAt($sha) ?? fail('there is no composer.json');
    $package = is_string($composer['name'] ?? null) ? $composer['name'] : fail('composer.json has no name');
    // a fresh repository made from the template: nothing of its own yet, so nothing is skipped; its first release
    // after bin/init.php has everything
    if ($package === TEMPLATE_PACKAGE && ($options['repository'] ?? TEMPLATE_PACKAGE) !== TEMPLATE_PACKAGE) {
        emit(['package' => $package, 'action' => 'none', 'reason' => 'uninitialized', 'base' => '', 'verify' => '', 'verify_sha' => '']);
        fwrite(STDERR, "::notice::the package still has the template's name: run bin/init.php, commit and push; nothing is released before\n");

        return;
    }
    if (array_key_exists('version', $composer)) {
        fail('composer.json has a "version": the release tag is the version (Composer skips a tag that disagrees); remove it');
    }

    $releases = json_decode((string) @file_get_contents($options['releases'] ?? fail('--releases FILE is needed')), true);
    is_array($releases) || fail('--releases: no JSON list of releases');
    $published = [];
    foreach ($releases as $release) {
        $tag = is_array($release) && is_string($release['tagName'] ?? null) ? $release['tagName'] : '';
        // X.Y.Z, or vX.Y.Z as the earlier releases are tagged
        if (preg_match('/^v?(\d+)\.(\d+)\.(\d+)$/', $tag, $m) === 1 && ($release['isDraft'] ?? false) !== true
            && ($release['isPrerelease'] ?? false) !== true) {
            $published[$tag] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        }
    }
    uasort($published, static fn (array $a, array $b): int => $b <=> $a);
    $base = array_key_first($published);
    $extra = is_array($composer['extra'] ?? null) && is_array($composer['extra']['school-os-module'] ?? null) ? $composer['extra']['school-os-module'] : [];
    $out = ['package' => $package, 'archive' => substr($package, (int) strrpos($package, '/') + 1),
        'module' => is_string($extra['module'] ?? null) ? $extra['module'] : ''];
    $baseCommit = null;
    if ($base !== null) {
        $baseCommit = commitOf("refs/tags/$base") ?? fail("the release $base has no tag in this clone (fetch the tags)");
        // released already (a late or repeated run), unless asked to release the last release's commit once more; the
        // last release is verified on its own commit (a run that stopped after publishing it is completed)
        if (isAncestor($sha, $baseCommit) && ($raise === 0 || $sha !== $baseCommit)) {
            emit($out + ['action' => 'none', 'base' => $base, 'verify' => $base, 'verify_sha' => $baseCommit]);
            fwrite(STDERR, "$sha is in $base already: nothing to release\n");

            return;
        }
        isAncestor($baseCommit, $sha) || fail("$sha does not descend from the last release $base ($baseCommit)");
    }

    $now = packageOf($sha);
    $then = $baseCommit !== null ? packageOf($baseCommit) : [];
    $changed = array_keys(array_diff_assoc($now, $then) + array_diff_assoc($then, $now));
    sort($changed);
    if ($changed === [] && $raise === 0) {
        // nothing new, but the last release is verified (its run may have stopped after publishing, before verifying)
        emit($out + ['action' => 'none', 'base' => (string) $base, 'verify' => (string) $base, 'verify_sha' => (string) $baseCommit]);
        fwrite(STDERR, "the package is the same as $base's: nothing to release\n");

        return;
    }

    // the commits since the baseline that change the package, each with its own level
    $level = $raise;
    $lines = [];
    // subject => true for each commit listed in the notes: a pull request's title that only repeats one is not listed again
    $listed = [];
    $range = $baseCommit !== null ? "$baseCommit..$sha" : $sha;
    foreach (array_filter(explode("\n", git(['rev-list', '--reverse', $range]))) as $commit) {
        $parents = explode(' ', trim(git(['log', '-1', '--format=%P', $commit])));
        // a merge changes what it brings into its first parent
        $diff = count($parents) > 1 ? [$parents[0], $commit] : ['--no-commit-id', '--root', $commit];
        $touched = false;
        foreach (array_filter(explode("\0", git(['diff-tree', '--name-only', '-r', '-z', ...$diff]))) as $path) {
            $touched = $touched || ($path === 'composer.json'
                ? consumerComposer(composerAt($commit)) !== consumerComposer(commitOf("$commit^") !== null ? composerAt("$commit^") : null)
                : isset($now[$path]) || isset($then[$path]));
        }
        if (!$touched) {
            continue;
        }
        [$subject, $body] = explode("\0", git(['log', '-1', '--format=%s%x00%b', $commit])) + [1 => ''];
        if (count($parents) > 1 && preg_match(CONVENTIONAL, $subject) !== 1) {
            // GitHub's merge of a pull request: its title is the body's first line; any other merge is its commits
            [$title, $rest] = explode("\n", $body, 2) + [1 => ''];
            if (preg_match('/^Merge pull request #\d+ /', $subject) !== 1 || preg_match(CONVENTIONAL, $title) !== 1) {
                continue;
            }
            [$subject, $body] = [$title, $rest];
        }
        if (preg_match(CONVENTIONAL, $subject, $m) !== 1) {
            fwrite(STDERR, "::warning::$commit: \"$subject\" is no Conventional Commits subject: taken as a fix\n");
            $m = ['', 'fix', ''];
        }
        $level = max($level, ($m[2] ?? '') === '!' || preg_match('/^BREAKING[ -]CHANGE: /m', $body) === 1 ? 3 : ($m[1] === 'feat' ? 2 : 1));
        if (count($parents) > 1 && isset($listed[$subject]) && array_filter(explode("\n", git(['log', '--format=%s', ...array_slice($parents, 1), '--not', $parents[0]])),
            static fn (string $brought): bool => $brought === $subject) !== []) {
            continue;   // the pull request's title is its own commit's subject, listed already
        }
        $listed[$subject] = true;
        $lines[] = "- $subject (".substr($commit, 0, 7).')';
    }

    // what the content shows by itself: a new destructive migration breaks, a changed requirement adds
    $migrations = [];
    foreach ($changed as $path) {
        if (str_starts_with($path, 'database/migrations/') && !isset($then[$path])) {
            $destructive = preg_match('/^--\s*destructive:\s*(.*)$/m', git(['show', "$sha:$path"]), $m) === 1;
            $level = max($level, $destructive ? 3 : 1);
            $migrations[] = '`'.basename($path).'`'.($destructive ? ' (destructive: '.trim($m[1]).')' : '');
        }
    }
    $required = static fn (?array $c): string => implode(', ', array_map(static fn (mixed $constraint, int|string $name): string
        => '`'.$name.' '.(is_string($constraint) ? $constraint : '?').'`', is_array($c['require'] ?? null) ? $c['require'] : [],
        array_keys(is_array($c['require'] ?? null) ? $c['require'] : [])));
    if ($baseCommit !== null && $required(composerAt($baseCommit)) !== $required($composer)) {
        $level = max($level, 2);
        $lines[] = '- It requires '.$required($composer).'.';
    }
    $level = max($level, 1);

    // 0.x: --raise major makes 1.0.0, --raise minor the next 0.y
    $version = match (true) {
        $base === null => $raise === 3 ? '1.0.0' : '0.1.0',
        $published[$base][0] === 0 && $raise === 3 => '1.0.0',
        $published[$base][0] === 0 && $raise === 2 => raised($published[$base], 3),
        default => raised($published[$base], $level),
    };
    // a version is never made again: neither of its tags may be on another commit
    while (($taken = tagElsewhere($version, $sha)) !== null) {
        fwrite(STDERR, "::warning::the tag $taken is on ".commitOf("refs/tags/$taken").", not on $sha, and has no release: $version is skipped\n");
        $version = raised(parsed($version), 1);
    }
    if ($base === null) {
        array_unshift($lines, '- The first release.');
    }
    if ($lines === []) {
        $lines[] = $changed === [] ? "- The same package as $base, released as asked (".array_search($raise, RAISE, true).').'
            : '- The package changed: '.implode(', ', array_map(static fn (string $p): string => "`$p`", $changed)).'.';
    }
    if ($migrations !== []) {
        $lines[] = '';
        $lines[] = 'Migrations: '.implode(', ', $migrations).'.';
    }
    if (isset($options['notes'])) {
        file_put_contents($options['notes'], implode("\n", $lines)."\n");
    }
    emit($out + ['action' => 'release', 'version' => $version, 'tag' => $version, 'base' => (string) $base,
        'level' => $base === null ? 'first' : LEVELS[$level], 'verify' => $version, 'verify_sha' => $sha]);
    fwrite(STDERR, "release $version (".($base === null ? 'the first release' : LEVELS[$level]." after $base")
        .'; the package changed in '.count($changed)." files)\n");
}

/** a tag of the version (X.Y.Z, or an earlier release's vX.Y.Z) on another commit than $sha, null when there is none */
function tagElsewhere(string $version, string $sha): ?string
{
    foreach ([$version, "v$version"] as $tag) {
        $tagged = commitOf("refs/tags/$tag");
        if ($tagged !== null && $tagged !== $sha) {
            return $tag;
        }
    }

    return null;
}

/** @param array<string, string> $values */
function emit(array $values): void
{
    foreach ($values as $key => $value) {
        fwrite(STDOUT, "$key=$value\n");
    }
}

/** @param array<string, string> $options */
function build(array $options): void
{
    $sha = commitOf($options['sha'] ?? 'HEAD') ?? fail('no such commit');
    $version = $options['version'] ?? '';
    preg_match('/^\d+\.\d+\.\d+$/', $version) === 1 || fail('--version X.Y.Z is needed');
    $out = $options['out'] ?? fail('--out DIR is needed');
    is_dir($out) || mkdir($out, 0777, true) || fail("cannot make $out");

    // composer.json with the version after its type (objects stay objects)
    $composer = json_decode(git(['show', "$sha:composer.json"]));
    $composer instanceof stdClass || fail('composer.json is no JSON object');
    $versioned = new stdClass();
    foreach (get_object_vars($composer) as $key => $value) {
        $key !== 'version' || fail('composer.json has a "version"');
        $versioned->{$key} = $value;
        if ($key === 'type') {
            $versioned->version = $version;
        }
    }
    $versioned->version ??= $version;
    $json = json_encode($versioned, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    preg_match('/^(\d+) blob /', git(['ls-tree', $sha, 'composer.json']), $mode) === 1 || fail('composer.json is no file');

    // a commit of REV's tree with that composer.json, REV's dates: git archive puts the same bytes for it every time
    $index = tempnam(sys_get_temp_dir(), 'release-index');
    is_string($index) || fail('no temporary file');
    unlink($index);
    $env = ['GIT_INDEX_FILE' => $index];
    git(['read-tree', $sha], env: $env);
    $blob = trim(git(['hash-object', '-w', '--stdin'], $json));
    git(['update-index', '--cacheinfo', "{$mode[1]},$blob,composer.json"], env: $env);
    $tree = trim(git(['write-tree'], env: $env));
    @unlink($index);
    $date = trim(git(['log', '-1', '--format=%ct +0000', $sha]));
    $commit = trim(git(['commit-tree', $tree, '-p', $sha, '-m', $version], env: ['GIT_AUTHOR_NAME' => 'release',
        'GIT_AUTHOR_EMAIL' => 'release@example.org', 'GIT_AUTHOR_DATE' => $date, 'GIT_COMMITTER_NAME' => 'release',
        'GIT_COMMITTER_EMAIL' => 'release@example.org', 'GIT_COMMITTER_DATE' => $date]));

    $name = is_string($composer->name ?? null) ? $composer->name : fail('composer.json has no name');
    $zip = substr($name, (int) strrpos($name, '/') + 1)."-$version.zip";
    git(['archive', '--format=zip', '--prefix='.substr($zip, 0, -4).'/', '-o', "$out/$zip", $commit]);
    file_put_contents("$out/SHA256SUMS", hash_file('sha256', "$out/$zip")."  $zip\n");
    fwrite(STDOUT, "$zip\n");
}

match ($argv[1] ?? '') {
    'plan' => plan(options($argv, ['releases', 'sha', 'repository', 'raise', 'notes'])),
    'build' => build(options($argv, ['version', 'out', 'sha'])),
    default => fail('usage: php bin/release.php plan|build … (see its header)'),
};
