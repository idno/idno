<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * Decides the locale a request or a console run asks for. The value comes from a request header or the
 * environment, and is later used to build a file path, so it is accepted only in the form of a locale
 * identifier (`fr`, `fr_FR`, `zh_Hant_TW`) and is otherwise the default. Pure: nothing is read from a
 * superglobal here.
 */
final class LocaleNegotiator
{
    /** What a usable locale looks like. */
    public const PATTERN = '/^[a-z]{2,3}(_[A-Za-z0-9]{2,8})*\\z/';

    /** No real locale is longer; a value over it is not one. */
    private const MAX_LENGTH = 35;

    /** How many entries of an Accept-Language header are read. */
    private const MAX_ENTRIES = 20;

    /**
     * The locale a browser prefers, from an Accept-Language header: the entries are taken in the order of their weight (`q`, 1 when none is given; entries of
     * the same weight in the order written), an entry the browser refuses (`q=0`), the wildcard `*` and a value that is no locale are skipped, and the first
     * that is a locale wins (`fr-FR,fr;q=0.9,en;q=0.8` is `fr_FR`, `*,pt-BR;q=0.5` is `pt_BR`, `fr;q=0,de` is `de`). A header of over 1000 bytes, or with no
     * usable entry, is the default.
     */
    public static function fromAcceptLanguage(?string $header, string $default = 'en_US'): string
    {
        return self::acceptedLocales($header)[0] ?? $default;
    }

    /**
     * Every locale a browser asks for, in the order it prefers them (by weight, entries of the same weight in the order written), under the rules of
     * `fromAcceptLanguage()`. Empty for a header that is over 1000 bytes or has no usable entry.
     *
     * @param string|null $header The value of the `Accept-Language` header; null when the request sent none
     * @return list<string> The locales in the form a catalogue directory has, the most preferred first
     */
    public static function acceptedLocales(?string $header): array
    {
        if ($header === null || strlen($header) > 1000) {
            return [];
        }
        $candidates = [];
        foreach (explode(',', $header, self::MAX_ENTRIES + 1) as $position => $entry) {
            if ($position >= self::MAX_ENTRIES) {
                break;
            }
            $parts = explode(';', $entry);
            $quality = 1.0;
            foreach (array_slice($parts, 1) as $parameter) {
                if (preg_match('/^\s*q\s*=\s*([0-9]+(?:\.[0-9]*)?|\.[0-9]+)\s*\z/i', $parameter, $found) === 1) {
                    $quality = min(1.0, (float) $found[1]);
                }
            }
            $name = trim($parts[0], " \t");
            if ($quality <= 0.0 || $name === '*') {
                continue;
            }
            $locale = self::normalise($name, '');
            if ($locale !== '') {
                $candidates[] = [$quality, $position, $locale];
            }
        }
        usort($candidates, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);

        return array_map(static fn (array $candidate): string => $candidate[2], $candidates);
    }

    /**
     * The locale of a console run: LANGUAGE (its first entry), then LANG, without an encoding or a modifier
     * (`fr_FR.UTF-8` is `fr_FR`). `C` and `POSIX` are no locale.
     *
     * @param array<string, mixed> $env     The process environment, from which `LANGUAGE` and `LANG` are read
     * @param string               $default The locale to answer when neither names one
     */
    public static function fromEnvironment(array $env, string $default): string
    {
        foreach (['LANGUAGE', 'LANG'] as $name) {
            $value = $env[$name] ?? null;
            if (!is_string($value) || $value === '') {
                continue;
            }
            $first = explode(':', $value, 2)[0];
            $first = preg_replace('/[.@].*$/s', '', $first) ?? '';
            $locale = self::normalise($first, '');
            if ($locale !== '') {
                return $locale;
            }
        }

        return $default;
    }

    /**
     * One locale value in the form a catalogue directory has: an encoding (`.UTF-8`) or modifier (`@latin`)
     * and any `;q=` removed, `-` as `_`, the language lower-cased, a two-letter region upper-cased
     * (`fr-fr` is `fr_FR`) and a four-letter script title-cased (`zh-hant` is `zh_Hant`), any other subtag as
     * given; $default when it is not a locale.
     */
    public static function normalise(string $value, string $default): string
    {
        $value = trim(explode(';', $value, 2)[0], " \t");
        $value = preg_replace('/[.@].*$/s', '', $value) ?? '';
        if ($value === '' || strlen($value) > self::MAX_LENGTH) {
            return $default;
        }
        $parts = explode('_', str_replace('-', '_', $value));
        foreach ($parts as $i => $part) {
            if ($i === 0) {
                $parts[$i] = strtolower($part);
            } elseif (preg_match('/^[A-Za-z]{2}\z/', $part) === 1) {
                $parts[$i] = strtoupper($part);
            } elseif (preg_match('/^[A-Za-z]{4}\z/', $part) === 1) {
                $parts[$i] = ucfirst(strtolower($part));
            }
        }
        $value = implode('_', $parts);

        return preg_match(self::PATTERN, $value) === 1 ? $value : $default;
    }

    /**
     * Whether a locale asks for Traditional Chinese, which the Simplified catalogue must not stand in for. The script decides first
     * (`Hant` is Traditional, `Hans` is not, whatever the region: `zh_Hans_HK` is Simplified); with no script, the regions `TW`, `HK`
     * and `MO` are Traditional and any other (`CN`, `SG`, `MY`) or none is not.
     */
    public static function isTraditionalChinese(string $locale): bool
    {
        $parts = explode('_', str_replace('-', '_', $locale));
        if (strtolower($parts[0]) !== 'zh') {
            return false;
        }
        foreach (array_slice($parts, 1) as $part) {
            if (preg_match('/^[A-Za-z]{4}\z/', $part) === 1) {
                return strtolower($part) === 'hant';
            }
        }
        foreach (array_slice($parts, 1) as $part) {
            if (in_array(strtoupper($part), ['TW', 'HK', 'MO'], true)) {
                return true;
            }
        }

        return false;
    }
}
