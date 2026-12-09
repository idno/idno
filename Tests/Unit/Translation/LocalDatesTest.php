<?php

declare(strict_types=1);

namespace Tests\Unit\Translation;

use Idno\Translation\LocalDates;
use PHPUnit\Framework\TestCase;

final class LocalDatesTest extends TestCase
{
    private function date(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-17 14:30:00', new \DateTimeZone('UTC'));
    }

    private function needsIntl(): void
    {
        if (!extension_loaded('intl')) {
            $this->markTestSkipped('This test formats a date in another language, which the intl extension does; without it dates stay as PHP writes them (see testWithoutIntlEveryLocaleGetsPhpsFormat).');
        }
    }

    /** Catches: an English site's dates changing (a different separator, a different month name) when the dates became language-aware. */
    public function testAnEnglishDateIsExactlyWhatPhpWrites(): void
    {
        $dates = new LocalDates(true);
        foreach (['en', 'en_US', 'en_GB'] as $locale) {
            foreach (array_keys(LocalDates::SKELETONS) as $format) {
                $this->assertSame($this->date()->format($format), $dates->format($this->date(), $format, $locale), $format . ' in ' . $locale);
            }
        }
    }

    /** Catches: a host without the intl extension failing, or printing nothing, on a page in another language (its dates stay as PHP writes them). */
    public function testWithoutIntlEveryLocaleGetsPhpsFormat(): void
    {
        $dates = new LocalDates(false);
        foreach (['de_DE', 'sw_KE', 'zh_CN', 'qaa'] as $locale) {
            foreach (array_keys(LocalDates::SKELETONS) as $format) {
                $this->assertSame($this->date()->format($format), $dates->format($this->date(), $format, $locale), $format . ' in ' . $locale);
            }
        }
    }

    /** Catches: a German or Swahili page showing the English date, or a localised date that lost its day of the month. */
    public function testAnotherLanguagesDateDiffersFromEnglishAndKeepsTheDay(): void
    {
        $this->needsIntl();
        $dates = new LocalDates();
        foreach (array_keys(LocalDates::SKELETONS) as $format) {
            $written = $dates->format($this->date(), $format, 'de_DE');
            $this->assertNotSame($this->date()->format($format), $written, $format);
            if (str_contains(LocalDates::SKELETONS[$format], 'd')) {
                $this->assertStringContainsString('17', $written, $format);
            }
        }
    }

    /** Catches: an Arabic, Persian or Bengali page printing a date in native digits while every other number on the page is Latin. */
    public function testALanguageWithOtherDigitsStillWritesLatinDigits(): void
    {
        $this->needsIntl();
        $dates = new LocalDates();
        foreach (['ar_SA', 'fa_IR', 'bn'] as $locale) {
            foreach (array_keys(LocalDates::SKELETONS) as $format) {
                $written = $dates->format($this->date(), $format, $locale);
                $this->assertMatchesRegularExpression('/\d/', $written, $locale . ' ' . $format);
                $this->assertDoesNotMatchRegularExpression('/(?![0-9])\p{Nd}/u', $written, $locale . ' ' . $format);
            }
        }
    }

    /** Catches: a post written at 23:30 on the 1st in the author's zone being printed as the 2nd (the formatter used the server's zone, not the date's). */
    public function testADateIsWrittenInTheTimezoneItWasGiven(): void
    {
        $evening = new \DateTimeImmutable('2026-12-01 23:30:00', new \DateTimeZone('America/New_York'));
        $this->needsIntl();
        $written = (new LocalDates())->format($evening, 'M j, Y', 'de_DE');
        $this->assertMatchesRegularExpression('/\b1\b/', $written);
        $this->assertDoesNotMatchRegularExpression('/\b2\b/', $written);
    }

    /** Catches: a date format a template starts using that has no skeleton, so it is silently printed in English on every site. */
    public function testEveryFormatTheTemplatesUseHasASkeleton(): void
    {
        $root = dirname(__DIR__, 3);
        $files = array_merge(
            glob($root . '/templates/default/{,*/,*/*/,*/*/*/}*.twig', GLOB_BRACE) ?: [],
            glob($root . '/templates/email/{,*/,*/*/}*.twig', GLOB_BRACE) ?: [],
            glob($root . '/templates/email-text/{,*/,*/*/}*.twig', GLOB_BRACE) ?: [],
            glob($root . '/IdnoPlugins/*/templates/default/{,*/,*/*/,*/*/*/}*.twig', GLOB_BRACE) ?: [],
        );
        $this->assertNotEmpty($files);
        $used = 0;
        foreach ($files as $file) {
            if (str_contains($file, '/StandardSiteSync/')) {
                continue;
            }
            $source = (string) file_get_contents($file);
            $calls = preg_match_all('/\blocal_date\(/', $source);
            $literal = preg_match_all('/\blocal_date\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $source, $found);
            $this->assertSame($calls, $literal, $file . ' gives local_date() a format that is not a string written in the template');
            foreach ($found[1] as $format) {
                $this->assertArrayHasKey(stripslashes($format), LocalDates::SKELETONS, $file);
                $used++;
            }
        }
        $this->assertGreaterThan(0, $used);

        // The classic look prints its dates with `language()->localDate($when, 'format')`
        foreach (array_merge(glob($root . '/templates/classic/{,*/,*/*/,*/*/*/}*.tpl.php', GLOB_BRACE) ?: [], glob($root . '/IdnoPlugins/*/templates/classic/{,*/,*/*/,*/*/*/}*.tpl.php', GLOB_BRACE) ?: []) as $file) {
            if (str_contains($file, '/StandardSiteSync/')) {
                continue;
            }
            $source = (string) file_get_contents($file);
            // (a format held in a variable, `$timeformat`, is one of the literals the same file assigns)
            preg_match_all('/->localDate\([^;]*?,\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*\)/', $source, $classic);
            preg_match_all('/\$timeformat\s*=\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $source, $assigned);
            $classic[1] = array_merge($classic[1], $assigned[1]);
            foreach ($classic[1] as $format) {
                $this->assertArrayHasKey(stripslashes($format), LocalDates::SKELETONS, $file);
            }
        }
    }
}
