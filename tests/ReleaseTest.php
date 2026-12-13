<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace\Tests;

use PHPUnit\Framework\TestCase;

/**
 * What the release workflow decides (bin/release.php) on a synthetic package's git history: what is released and as
 * which version, what is not, and the package it builds. The releases are given as `gh release list` gives them.
 */
final class ReleaseTest extends TestCase
{
    private string $repo = '';

    protected function setUp(): void
    {
        $this->repo = sys_get_temp_dir().'/release-test-'.bin2hex(random_bytes(6));
        mkdir($this->repo);
        $this->git('init', '-q', '-b', 'main');
        $this->write([
            '.gitattributes' => "/.github export-ignore\n/tests export-ignore\n/composer.lock export-ignore\n/README.md export-ignore\n/CHANGELOG.md export-ignore\n",
            'composer.json' => $this->composer(),
            'composer.lock' => "{}\n",
            'README.md' => "# trips\n",
            'src/Trips.php' => "<?php\n// trips\n",
            'database/migrations/202701010900_create_trips.sql' => "CREATE TABLE trips (id int);\n",
            'tests/TripsTest.php' => "<?php\n",
            '.github/workflows/ci.yml' => "name: CI\n",
        ]);
        $this->commit('feat: the trips');
    }

    protected function tearDown(): void
    {
        if ($this->repo !== '' && is_dir($this->repo)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->repo, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                assert($item instanceof \SplFileInfo);
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->repo);
        }
    }

    public function testTheFirstReleaseIsZeroOneZeroAndItsPackageIsTheSameEveryTime(): void
    {
        $plan = $this->plan([]);
        $this->assertSame(['action' => 'release', 'version' => '0.1.0', 'tag' => '0.1.0', 'level' => 'first', 'base' => ''],
            $this->only($plan, 'action', 'version', 'tag', 'level', 'base'), 'the tag is the version, without a v');
        $this->assertSame(['acme/trips', 'trips', 'Acme\\Trips\\TripsModule'], [$plan['out']['package'], $plan['out']['archive'], $plan['out']['module']]);
        $this->assertStringContainsString('- The first release.', $plan['notes']);
        $this->assertStringContainsString('- feat: the trips (', $plan['notes']);
        $this->assertStringContainsString('Migrations: `202701010900_create_trips.sql`.', $plan['notes']);

        $first = $this->build('0.1.0');
        $this->assertSame([], array_diff_assoc($first, $this->build('0.1.0')), 'the same commit and version give the same bytes');
        $zip = $this->repo.'/.git/dist/trips-0.1.0.zip';
        $this->assertSame(hash_file('sha256', $zip)."  trips-0.1.0.zip\n", $first['SHA256SUMS']);
        $composer = json_decode((string) file_get_contents("phar://$zip/trips-0.1.0/composer.json"), true);
        $this->assertIsArray($composer);
        $this->assertSame('0.1.0', $composer['version'], 'the version is in the package\'s composer.json only');
        $this->assertSame(['name', 'type', 'version'], array_slice(array_keys($composer), 0, 3));
        $this->assertFileExists("phar://$zip/trips-0.1.0/src/Trips.php");
        $this->assertFileDoesNotExist("phar://$zip/trips-0.1.0/tests/TripsTest.php");
        $this->assertFileDoesNotExist("phar://$zip/trips-0.1.0/README.md");
    }

    public function testWhatTheInstallationDoesNotGetIsNotReleased(): void
    {
        $this->release('0.1.0');
        $released = $this->head();
        $this->assertSame(['action' => 'none', 'verify' => '0.1.0', 'verify_sha' => $released], $this->only($this->plan(), 'action', 'verify', 'verify_sha'),
            'the released commit itself: its release is verified');

        $this->write(['composer.lock' => "{\"content-hash\": \"2\"}\n"]);
        $this->commit('chore(deps): the lock of a new module API');
        $this->assertSame('none', $this->plan()['out']['action'], 'a lock only');

        $this->write(['.github/workflows/ci.yml' => "name: CI\non: push\n", 'tests/TripsTest.php' => "<?php\n// more\n",
            'README.md' => "# trips\n\nMore words.\n", 'CHANGELOG.md' => "# Changelog\n"]);
        $this->commit('ci: a step');
        $this->write(['composer.json' => $this->composer(['require-dev' => ['phpunit/phpunit' => '^11.5'],
            'config' => ['sort-packages' => true]])]);
        $this->commit('chore(deps): the development tools');
        $plan = $this->plan();
        $this->assertSame(['action' => 'none', 'verify' => '0.1.0', 'verify_sha' => $released], $this->only($plan, 'action', 'verify', 'verify_sha'),
            'CI, tests, the README, the development requirements: nothing to release, the last release is verified on its commit');
    }

    public function testAChangeOfThePackageIsReleasedAsItsLargestCommitSays(): void
    {
        $this->release('0.1.0');
        $this->write(['tests/TripsTest.php' => "<?php\n// a test\n"]);
        $this->commit('feat!: a test helper that is no part of the package');
        $this->write(['src/Trips.php' => "<?php\n// trips, fixed\n"]);
        $this->commit('fix: the trips list');
        $this->write(['src/Day.php' => "<?php\n// a day\n"]);
        $this->commit('feat(trips): a day view');
        $plan = $this->plan();
        $this->assertSame(['action' => 'release', 'version' => '0.1.1', 'level' => 'feature', 'base' => '0.1.0', 'verify' => '0.1.1', 'verify_sha' => $this->head()],
            $this->only($plan, 'action', 'version', 'level', 'base', 'verify', 'verify_sha'), 'on 0.x an addition is a patch; the new release is verified on its commit');
        $this->assertStringContainsString('- fix: the trips list (', $plan['notes']);
        $this->assertStringContainsString('- feat(trips): a day view (', $plan['notes']);
        $this->assertStringNotContainsString('test helper', $plan['notes'], 'a commit that misses the package is not in the notes');

        $this->write(['src/Trips.php' => "<?php\n// trips, renamed\n"]);
        $this->commit('refactor!: the trips are renamed');
        $this->assertSame(['0.2.0', 'breaking'], [$this->plan()['out']['version'], $this->plan()['out']['level']],
            'on 0.x a break is the next minor');

        $this->release('0.2.0');
        $this->write(['src/Other.php' => "<?php\n"]);
        $this->commit('Some words without a type');
        $plan = $this->plan(['0.2.0']);
        $this->assertSame('0.2.1', $plan['out']['version']);
        $this->assertStringContainsString('is no Conventional Commits subject: taken as a fix', $plan['err']);
    }

    public function testFromOneZeroZeroOnACommitSaysMajorMinorOrPatchAndTheContentCanRaiseIt(): void
    {
        $this->release('1.0.0');
        $this->write(['src/Trips.php' => "<?php\n// fixed\n"]);
        $this->commit('fix: a fix');
        $this->assertSame('1.0.1', $this->plan(['1.0.0'])['out']['version']);
        $this->write(['src/Day.php' => "<?php\n"]);
        $this->commit('feat: a day');
        $this->assertSame('1.1.0', $this->plan(['1.0.0'])['out']['version']);
        $this->write(['src/Year.php' => "<?php\n"]);
        $this->commit("fix: a year\n\nBREAKING CHANGE: the year replaces the day");
        $this->assertSame('2.0.0', $this->plan(['1.0.0'])['out']['version'], 'a BREAKING CHANGE footer');

        $this->release('2.0.0');
        $this->write(['composer.json' => $this->composer(['require' => ['php' => '>=8.3', 'school-os/module-api' => '^2.3']])]);
        $this->commit('chore: the module API 2.3');
        $plan = $this->plan(['1.0.0', '2.0.0']);
        $this->assertSame('2.1.0', $plan['out']['version'], 'a changed requirement adds');
        $this->assertStringContainsString('- It requires `php >=8.3`, `school-os/module-api ^2.3`.', $plan['notes']);

        $this->write(['database/migrations/202702010900_drop_notes.sql' => "-- destructive: the notes' old column is dropped\nALTER TABLE trips DROP note;\n"]);
        $this->commit('fix: an old column');
        $plan = $this->plan(['1.0.0', '2.0.0']);
        $this->assertSame('3.0.0', $plan['out']['version'], 'a destructive migration breaks, whatever the commit says');
        $this->assertStringContainsString("`202702010900_drop_notes.sql` (destructive: the notes' old column is dropped)", $plan['notes']);
    }

    public function testAChangeOfHowThePackageIsBuiltIsReleased(): void
    {
        $this->write(['bin/release.php' => "<?php\n// the build\n", '.gitattributes' => "/bin export-ignore\n/.github export-ignore\n/tests export-ignore\n/composer.lock export-ignore\n/README.md export-ignore\n/CHANGELOG.md export-ignore\n"]);
        $this->commit('feat: the build');
        $this->release('0.1.0');
        $this->write(['bin/release.php' => "<?php\n// the build, its composer.json written otherwise\n"]);
        $this->commit('fix: the package\'s composer.json is written otherwise');
        $plan = $this->plan();
        $this->assertSame(['action' => 'release', 'version' => '0.1.1'], $this->only($plan, 'action', 'version'), 'the build changed');
        $this->assertStringContainsString('- fix: the package\'s composer.json is written otherwise (', $plan['notes']);

        $this->release('0.1.1');
        $this->write(['.gitattributes' => (string) file_get_contents("$this->repo/.gitattributes")."/src/Trips.php export-subst\n"]);
        $this->commit('fix: the trips file carries its commit');
        $this->assertSame(['action' => 'release', 'version' => '0.1.2'], $this->only($this->plan(), 'action', 'version'),
            'what git archive does with a file changed');
    }

    public function testAMergeCountsByItsOwnSubjectOrItsPullRequestsTitle(): void
    {
        $this->release('7.0.0');
        foreach ([
            ['feat!: the trips are renamed', '8.0.0'],
            ["Merge pull request #12 from acme/rename\n\nfeat!: the trips are renamed", '8.0.0'],
            ["Merge pull request #12 from acme/rename\n\nfeat: a day view", '7.1.0'],
            ["Merge branch 'rename'", '7.0.1'],
            ["Merge pull request #13 from acme/fix\n\nfix: the trips list", '7.0.1'],
        ] as $i => [$message, $version]) {
            $this->git('checkout', '-q', '-b', "change-$i", '7.0.0');
            $this->write(['src/Trips.php' => "<?php\n// fixed $i\n"]);
            $this->commit('fix: the trips list');
            $this->git('checkout', '-q', 'main');
            $this->git('reset', '-q', '--hard', '7.0.0');
            $this->write(['README.md' => "# trips $i\n"]);
            $this->commit('docs: the readme');   // main moved on: a real merge
            $this->git('merge', '-q', '--no-ff', '-m', $message, "change-$i");
            $plan = $this->plan(['7.0.0']);
            $this->assertSame($version, $plan['out']['version'], $message);
            $this->assertStringNotContainsString('no Conventional Commits subject', $plan['err'], 'a merge without a type is its commits');
            $this->assertSame(1, substr_count($plan['notes'], '- fix: the trips list ('),
                "$message: a pull request's title that is its commit's subject is one line");
        }
    }

    public function testATagIsNeverMadeAgainAndAReleasedCommitIsNotReleasedAgain(): void
    {
        $this->release('0.1.0');
        $first = $this->head();
        $this->write(['src/Trips.php' => "<?php\n// 2\n"]);
        $this->commit('fix: two');
        $second = $this->head();
        $this->git('tag', '0.1.1', $first);   // a tag without a release, on another commit
        $plan = $this->plan(['0.1.0']);
        $this->assertSame('0.1.2', $plan['out']['version']);
        $this->assertStringContainsString('0.1.1 is skipped', $plan['err']);

        $this->git('tag', '0.1.2', $second);   // a stopped run's tag on this commit: used as it is
        $this->assertSame('0.1.2', $this->plan(['0.1.0'])['out']['version']);

        $this->write(['src/Trips.php' => "<?php\n// 3\n"]);
        $this->commit('fix: three');
        $this->release('0.1.3');
        $third = $this->head();
        $this->assertSame(['action' => 'none', 'verify' => '0.1.3', 'verify_sha' => $third], $this->only($this->plan(['0.1.0', '0.1.3'], ['--sha', $second]), 'action', 'verify', 'verify_sha'),
            'a commit that is in a later release already (a late or repeated run): the last release is verified on its commit');
        $this->assertSame(['action' => 'none', 'verify' => '0.1.3', 'verify_sha' => $third], $this->only($this->plan(['0.1.0', '0.1.3'], ['--sha', $first]), 'action', 'verify', 'verify_sha'));
    }

    public function testTheReleasesTaggedWithAVBeforeCountTheSameAndTheNextOneHasNoV(): void
    {
        $this->release('0.1.8', 'v');
        $released = $this->head();
        $this->assertSame(['action' => 'none', 'base' => 'v0.1.8', 'verify' => 'v0.1.8', 'verify_sha' => $released],
            $this->only($this->plan(), 'action', 'base', 'verify', 'verify_sha'), 'the last release is its v-tag, verified as it is');

        $this->write(['src/Trips.php' => "<?php\n// fixed\n"]);
        $this->commit('fix: the trips list');
        $plan = $this->plan(['v0.1.7', 'v0.1.8']);
        $this->assertSame(['action' => 'release', 'version' => '0.1.9', 'tag' => '0.1.9', 'level' => 'fix', 'base' => 'v0.1.8', 'verify' => '0.1.9'],
            $this->only($plan, 'action', 'version', 'tag', 'level', 'base', 'verify'), 'the last v-tag is the baseline, the new tag has no v');
        $this->assertStringNotContainsString('The first release', $plan['notes']);
        $this->assertStringContainsString('- fix: the trips list (', $plan['notes']);
        $this->assertStringContainsString('release 0.1.9 (fix after v0.1.8;', $plan['err']);

        $this->git('tag', 'v0.1.9', $released);   // a v-tag of the next version on another commit, without a release
        $plan = $this->plan(['v0.1.8']);
        $this->assertSame(['version' => '0.1.10', 'tag' => '0.1.10'], $this->only($plan, 'version', 'tag'), 'a version is never made again in either form');
        $this->assertStringContainsString('the tag v0.1.9 is on '.$released, $plan['err']);

        $this->release('0.1.10');
        $this->assertSame(['action' => 'none', 'base' => '0.1.10', 'verify' => '0.1.10'], $this->only($this->plan(['v0.1.8', '0.1.10']), 'action', 'base', 'verify'),
            'the highest version of either form is the last release');
        $this->write(['src/Day.php' => "<?php\n"]);
        $this->commit('feat!: a day view');
        $this->assertSame(['version' => '0.2.0', 'base' => '0.1.10'], $this->only($this->plan(['v0.1.8', '0.1.10']), 'version', 'base'));
        $this->assertSame(['version' => '0.2.0', 'base' => 'v0.1.8'], $this->only($this->plan(['v0.1.8', 'release-2', 'version9.9.9']), 'version', 'base'),
            'a release whose tag is no version (X.Y.Z or vX.Y.Z) is no baseline');
    }

    public function testRaiseLeavesZeroOnlyWhenAsked(): void
    {
        $this->release('0.3.4');
        $this->assertSame('none', $this->plan(['0.3.4'])['out']['action']);
        $plan = $this->plan(['0.3.4'], ['--raise', 'minor']);
        $this->assertSame('0.4.0', $plan['out']['version']);
        $this->assertStringContainsString('released as asked (minor)', $plan['notes']);
        $this->assertSame('1.0.0', $this->plan(['0.3.4'], ['--raise', 'major'])['out']['version']);
    }

    public function testItRefusesAVersionInComposerJsonAndReleasesNothingOfAnUninitializedCopyOfTheTemplate(): void
    {
        $this->write(['composer.json' => $this->composer(['version' => '0.1.0'])]);
        $this->commit('fix: a version by hand');
        $plan = $this->plan([]);
        $this->assertSame(1, $plan['exit']);
        $this->assertStringContainsString('the release tag is the version', $plan['err']);

        $this->write(['composer.json' => $this->composer(['name' => 'digiszter/module-template'])]);
        $this->commit('fix: the template');
        $plan = $this->plan([], ['--repository', 'acme/trips']);
        $this->assertSame(['exit' => 0, 'action' => 'none', 'reason' => 'uninitialized', 'verify' => ''],
            ['exit' => $plan['exit']] + $this->only($plan, 'action', 'reason', 'verify'), 'a repository made from the template, not initialized: a green run');
        $this->assertStringContainsString("::notice::the package still has the template's name: run bin/init.php", $plan['err']);
        $this->assertSame('', $plan['notes']);
        $this->assertSame('0.1.0', $this->plan([], ['--repository', 'digiszter/module-template'])['out']['version'], 'the template itself');
    }

    /** @param array<string, mixed> $override */
    private function composer(array $override = []): string
    {
        $composer = $override + [
            'name' => 'acme/trips',
            'type' => 'school-os-module',
            'require' => ['php' => '>=8.3', 'school-os/module-api' => '^2.2'],
            'require-dev' => ['phpunit/phpunit' => '^11.0'],
            'extra' => ['school-os-module' => ['name' => 'trips', 'module' => 'Acme\\Trips\\TripsModule']],
        ];

        return json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
    }

    /** @param array<string, string> $files */
    private function write(array $files): void
    {
        foreach ($files as $path => $content) {
            is_dir(dirname("$this->repo/$path")) || mkdir(dirname("$this->repo/$path"), 0777, true);
            file_put_contents("$this->repo/$path", $content);
        }
    }

    private function commit(string $message): void
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', $message);
    }

    /** a published release of HEAD: its tag (an earlier release's: vX.Y.Z) */
    private function release(string $version, string $prefix = ''): void
    {
        $this->git('tag', $prefix.$version);
    }

    private function head(): string
    {
        return trim($this->exec(['git', 'rev-parse', 'HEAD'])['out']);
    }

    private function git(string ...$args): void
    {
        $result = $this->exec(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.org', '-c', 'commit.gpgsign=false',
            '-c', 'tag.gpgsign=false', ...array_values($args)]);
        $this->assertSame(0, $result['exit'], 'git '.implode(' ', $args).': '.$result['err']);
    }

    /**
     * The plan of HEAD with these published releases (default: every X.Y.Z and vX.Y.Z tag).
     *
     * @param list<string>|null $released
     * @param list<string> $more
     *
     * @return array{exit: int, out: array<string, string>, err: string, notes: string}
     */
    private function plan(?array $released = null, array $more = []): array
    {
        if ($released === null) {
            $released = array_values(array_filter(explode("\n", $this->exec(['git', 'tag', '--list'])['out']),
                static fn (string $tag): bool => preg_match('/^v?\d+\.\d+\.\d+$/', $tag) === 1));
        }
        $releases = "$this->repo/.git/releases.json";
        file_put_contents($releases, json_encode(array_map(
            static fn (string $tag): array => ['tagName' => $tag, 'isDraft' => false, 'isPrerelease' => false], $released)));
        $notes = "$this->repo/.git/notes.md";
        @unlink($notes);
        $result = $this->exec(['php', dirname(__DIR__).'/bin/release.php', 'plan', '--releases', $releases, '--notes', $notes, ...$more]);
        $out = [];
        foreach (array_filter(explode("\n", $result['out'])) as $line) {
            [$key, $value] = explode('=', $line, 2) + [1 => ''];
            $out[$key] = $value;
        }

        return ['exit' => $result['exit'], 'out' => $out, 'err' => $result['err'], 'notes' => is_file($notes) ? (string) file_get_contents($notes) : ''];
    }

    /**
     * @param array{out: array<string, string>} $plan
     *
     * @return array<string, string>
     */
    private function only(array $plan, string ...$keys): array
    {
        $only = [];
        foreach ($keys as $key) {
            $only[$key] = $plan['out'][$key] ?? '(none)';
        }

        return $only;
    }

    /** @return array<string, string> the files built (in .git/dist), name => content */
    private function build(string $version): array
    {
        array_map('unlink', glob("$this->repo/.git/dist/*") ?: []);
        $result = $this->exec(['php', dirname(__DIR__).'/bin/release.php', 'build', '--version', $version, '--out', "$this->repo/.git/dist"]);
        $this->assertSame(0, $result['exit'], $result['err']);
        $files = [];
        foreach (glob("$this->repo/.git/dist/*") ?: [] as $file) {
            $files[basename($file)] = (string) file_get_contents($file);
        }

        return $files;
    }

    /**
     * @param list<string> $command
     *
     * @return array{exit: int, out: string, err: string}
     */
    private function exec(array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo);
        $this->assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'out' => $out, 'err' => $err];
    }
}
