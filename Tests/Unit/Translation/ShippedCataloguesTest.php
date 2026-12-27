<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Core\PotGenerator;
use Idno\Translation\CatalogueDomain;
use Idno\Translation\PoFile;
use Idno\Translation\ShippedCatalogues;
use PHPUnit\Framework\TestCase;

/**
 * The guard over what ships: every catalogue follows the mechanical rules and every template holds exactly the strings of the code.
 * A language that is not finished is allowed to show English for a string added since, so these run without `--complete`.
 */
final class ShippedCataloguesTest extends TestCase
{
    /** The checkout's root directory. */
    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** Catches: a catalogue that would break a page (a lost placeholder, changed markup, a wrong header) or leave a string out reaching a release. */
    public function testEveryShippedCatalogueFollowsTheRules(): void
    {
        $problems = ShippedCatalogues::problems(self::root());

        $this->assertSame([], $problems, "Run `composer console -- idno:translations:check` to see these; `build-lang all` brings the files in step with the code.\n" . implode("\n", $problems));
    }

    /** Catches: a string added to the code without `build-lang`, which translators then never see (and one removed, which they keep translating). */
    public function testEveryTemplateHasExactlyTheStringsOfTheCode(): void
    {
        $differences = [];
        foreach (ShippedCatalogues::domains(self::root()) as $domain) {
            $this->assertFileExists($domain->template, 'run build-lang all');
            $wanted = self::keys(PoFile::parse((string) file_get_contents($domain->template)));
            $found = self::extract($domain);

            foreach (array_diff($found, $wanted) as $key) {
                $differences[] = $domain->domain . ': the code has a string the template lacks: ' . self::show($key);
            }
            foreach (array_diff($wanted, $found) as $key) {
                $differences[] = $domain->domain . ': the template has a string the code no longer has: ' . self::show($key);
            }
        }

        $this->assertSame([], array_slice($differences, 0, 20), "Run `composer console -- build-lang all`.\n" . implode("\n", array_slice($differences, 0, 20)));
    }

    /**
     * The strings of a domain as `build-lang` extracts them (the core's code and templates, or the plugin's folder).
     *
     * @return list<string> The keys of the strings found, sorted, each `msgid NUL plural`.
     */
    private static function extract(CatalogueDomain $domain): array
    {
        $base = dirname($domain->directory);
        $generator = new PotGenerator();
        if ($domain->domain === 'idno') {
            foreach (['Idno', 'templates'] as $directory) {
                $generator->extractFromDirectory($base . '/' . $directory, $base);
            }
            $generator->extractFromFile($base . '/idno.php', $base);
        } else {
            $generator->extractFromDirectory($base, $base);
        }

        return self::keys(PoFile::parse($generator->generatePot($domain->domain)));
    }

    /**
     * The keys of the entries of a catalogue file, sorted.
     *
     * @return list<string> sorted, each `msgid NUL plural` (the plural is empty when there is none)
     */
    private static function keys(PoFile $file): array
    {
        $keys = array_map(static fn ($entry): string => $entry->msgid . "\0" . ($entry->msgidPlural ?? ''), $file->entries);
        sort($keys, SORT_STRING);

        return $keys;
    }

    /** A key as a quoted, shortened string for a message, with the plural form after a slash. */
    private static function show(string $key): string
    {
        return '"' . str_replace("\0", '" / "', substr($key, 0, 80)) . '"';
    }
}
