<?php

declare(strict_types=1);

namespace SchoolOsAdapter\GoogleWorkspace\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The repository is public and generic: it names no institution, host, person or private address, and none of the
 * host's planning ids. Addresses are the vendor's, a standard's, GitHub's API, the package's own organisation's
 * repositories or the reserved examples only. Examples use the reserved names (example.org, example.test) and documentation addresses.
 */
final class RepositoryContentTest extends TestCase
{
    private const FORBIDDEN = [
        'an address other than the vendor\'s, a standard\'s, GitHub\'s API, the package\'s own organisation or a reserved example' =>
            '~https?://(?!(?:www|oauth2|admin)\.googleapis\.com\b|api\.github\.com\b|github\.com/digiszter/|www\.apache\.org\b|www\.w3\.org\b|docs\.renovatebot\.com\b|[a-z0-9.-]*\bexample\.(?:org|test)\b|\$|<)[a-z0-9.-]+~i',
        'a planning id' => '/\b(?:D|T)-\d{2,3}\b|\b[A-Z]{3}-\d{4}\b|#\d{3,}/',
        'a real domain other than the vendor\'s' => '/@(?![a-z0-9.-]*\bexample\.(?:org|test)\b)[a-z0-9.-]+\.[a-z]{2,}/i',
        'a private address other than the trial\'s' => '/\b(?:192\.168|172\.(?:1[6-9]|2\d|3[01]))\.\d+\.\d+|\b10\.(?!200\.0\.1\b)\d+\.\d+\.\d+/',
    ];

    public function testItNamesNoInstitutionHostOrPlanningId(): void
    {
        $root = dirname(__DIR__);
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn (\SplFileInfo $file): bool => !in_array($file->getFilename(), ['vendor', '.git', '.dev', '.phpunit.cache', 'composer.lock'], true),
        ));
        foreach ($files as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || $file->getPathname() === __FILE__) {
                continue;
            }
            $text = (string) file_get_contents($file->getPathname());
            foreach (self::FORBIDDEN as $what => $pattern) {
                if (preg_match($pattern, $text, $match) === 1) {
                    $found[] = substr($file->getPathname(), strlen($root) + 1).': '.$what.' ('.$match[0].')';
                }
            }
        }
        $this->assertSame([], $found);
    }
}
