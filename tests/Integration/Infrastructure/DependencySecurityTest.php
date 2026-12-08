<?php

declare(strict_types=1);

/**
 * Cronmanager – Integration Tests: Dependency security baseline
 *
 * Guards against regressions to third-party library versions that are known
 * to be affected by published security advisories.  The tests read
 * composer.json and composer.lock directly, so they run without a database
 * and without network access.
 *
 * PHPMailer: all versions below 7.4.0 are affected by eight advisories
 * published on 2026-12-04 (STARTTLS buffer injection, header injection via
 * Priority / MIME type / DKIM properties, SMTPUTF8 address injection,
 * attachment filename escaping, punycode/CharSet mismatch, html2text ReDoS).
 * No fixed 6.x release exists.
 *
 * @author  Christian Schulz <technik@meinetechnikwelt.rocks>
 * @license GNU General Public License version 3 or later
 */

namespace Tests\Integration\Infrastructure;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class DependencySecurityTest extends TestCase
{
    /** Minimum PHPMailer version that contains all security fixes. */
    private const string PHPMAILER_MIN_SECURE = '7.4.0';

    private const string PHPMAILER_PACKAGE = 'phpmailer/phpmailer';

    private string $root;

    protected function setUp(): void
    {
        // Walk up from tests/Integration/Infrastructure to the project root
        $this->root = dirname(__DIR__, 3);
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Decode a JSON file from the project root.
     *
     * @return array<string, mixed>
     */
    private function readJson(string $file): array
    {
        $path = $this->root . '/' . $file;
        $this->assertFileExists($path, "$file must exist");

        $data = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($data, "$file must contain valid JSON");

        return $data;
    }

    /**
     * Return the version of a package as recorded in composer.lock
     * (without the leading "v").
     */
    private function lockedVersion(string $package): string
    {
        $lock = $this->readJson('composer.lock');

        foreach (['packages', 'packages-dev'] as $section) {
            foreach ($lock[$section] ?? [] as $entry) {
                if (($entry['name'] ?? '') === $package) {
                    return ltrim((string) $entry['version'], 'v');
                }
            }
        }

        $this->fail("$package must be present in composer.lock");
    }

    // -------------------------------------------------------------------------
    // 1. composer.json constraint excludes vulnerable versions
    // -------------------------------------------------------------------------

    #[Test]
    public function phpmailerConstraintRequiresSecureMinimum(): void
    {
        $composer   = $this->readJson('composer.json');
        $constraint = (string) ($composer['require'][self::PHPMAILER_PACKAGE] ?? '');

        $this->assertMatchesRegularExpression(
            '/^\^(\d+)\.(\d+)(?:\.(\d+))?$/',
            $constraint,
            'PHPMailer constraint must be a caret constraint (e.g. ^7.4)'
        );

        // Lower bound of a caret constraint is the version itself
        $lowerBound = ltrim($constraint, '^');
        if (substr_count($lowerBound, '.') === 1) {
            $lowerBound .= '.0';
        }

        $this->assertTrue(
            version_compare($lowerBound, self::PHPMAILER_MIN_SECURE, '>='),
            "PHPMailer constraint $constraint allows versions below "
                . self::PHPMAILER_MIN_SECURE . ' that are affected by security advisories'
        );
    }

    // -------------------------------------------------------------------------
    // 2. composer.lock pins a secure version
    // -------------------------------------------------------------------------

    #[Test]
    public function phpmailerLockedVersionIsSecure(): void
    {
        $version = $this->lockedVersion(self::PHPMAILER_PACKAGE);

        $this->assertTrue(
            version_compare($version, self::PHPMAILER_MIN_SECURE, '>='),
            "composer.lock pins PHPMailer $version, which is below "
                . self::PHPMAILER_MIN_SECURE . ' and affected by security advisories'
        );
    }

    // -------------------------------------------------------------------------
    // 3. Lock file and constraint agree on the major version
    // -------------------------------------------------------------------------

    #[Test]
    public function phpmailerLockedVersionMatchesConstraintMajor(): void
    {
        $composer   = $this->readJson('composer.json');
        $constraint = ltrim((string) ($composer['require'][self::PHPMAILER_PACKAGE] ?? ''), '^');
        $version    = $this->lockedVersion(self::PHPMAILER_PACKAGE);

        $this->assertSame(
            explode('.', $constraint)[0],
            explode('.', $version)[0],
            'composer.lock is out of sync with composer.json – run '
                . '`composer update ' . self::PHPMAILER_PACKAGE . '`'
        );
    }

    // -------------------------------------------------------------------------
    // 4. Code is compatible with the PHPMailer 7.x BC break
    // -------------------------------------------------------------------------

    /**
     * PHPMailer 7.0 made lang(), setLanguage() and $language static.  This
     * only breaks subclasses and instance calls, so the project must use
     * neither.
     */
    #[Test]
    public function codeDoesNotUseApiAffectedByPhpmailer7BcBreak(): void
    {
        $offenders = [];

        foreach (['agent', 'web'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root . '/' . $dir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                /** @var \SplFileInfo $file */
                if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/vendor/')) {
                    continue;
                }

                $code = (string) file_get_contents($file->getPathname());

                if (preg_match('/extends\s+\\\\?(?:PHPMailer\\\\PHPMailer\\\\)?PHPMailer\b/', $code)
                    || preg_match('/->\s*(?:setLanguage|lang)\s*\(/', $code)
                ) {
                    $offenders[] = substr($file->getPathname(), strlen($this->root) + 1);
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'These files subclass PHPMailer or call setLanguage()/lang() on an instance, '
                . 'which is incompatible with PHPMailer 7.x: ' . implode(', ', $offenders)
        );
    }
}
