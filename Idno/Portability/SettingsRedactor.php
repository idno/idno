<?php

declare(strict_types=1);

namespace Idno\Portability;

use Idno\Core\QueryRedactor;

/**
 * The one rule for which settings are secrets: the admin diagnostics page and the export archive both
 * apply it, so what one hides the other hides. It works on any tree of values (the settings, the server's
 * variables):
 *  - a key that names a password, secret, token, key, credential, signature, salt, DSN, JWT, HMAC,
 *    authorization, authentication, cookie, session or user name for a service, the database connection string
 *    and the proxy string (both can hold a password), or "private", whatever the
 *    spelling (`smtp_password`, `dbpass`, `IDNO_DBPASS`, `site_secret`, `aws_key`, `apikey`, `consumerKey`,
 *    `HTTP_COOKIE`), has its value replaced (or its key removed), at any depth;
 *  - a key that names a webhook keeps its entries, with each address reduced to its scheme and host (the path of
 *    a Slack or Discord webhook is its secret);
 *  - a value that is a payment provider's secret key (`sk_live_...`, `rk_test_...`) is removed whatever its key;
 *  - anywhere else, a string that is an address with a user name or password in it (`https://user:pass@host/`)
 *    has them taken out, and a query string (`QUERY_STRING`) or an address with a query (`REQUEST_URI`, `HTTP_REFERER`, a setting that is an address)
 *    loses the values of the parameters that carry a credential (`QueryRedactor`: `access_token`, `code`, `token`, `key`, `sig`, `signature`, `__bTk`);
 *  - a `KEY=value` string in a list is redacted by its key, and an object is reduced to its class name (its properties are not looked at).
 *
 * It is a denylist of key names: a secret kept under a name that does not look like one is not found, so
 * whoever shares an archive reviews `config.json` first.
 *
 * A static helper, not a service.
 */
final class SettingsRedactor
{
    /** What replaces the value of a secret setting. */
    public const MARKER = '** REDACTED **';

    private const SECRET = '/pass(?:word|wd|phrase)|[A-Za-z0-9]pass$|secret|token|api_?key|(?:^|[_.\-])private(?:$|[_.\-])|credential|signature|jwt|hmac|csrf|xsrf|authoriz|bearer|oauth|indieauth|cookie|salt|dsn$|^dbuser$|^dbstring$|^proxy_string$|pass(?:code|key)|(?:^|[_.\-])(?:pass|pw|pwd|key|keys|auth|sig|username)(?:$|[_.\-])|(?-i:[A-Za-z0-9](?:Key|Pass|Auth|Salt)$)/i';

    /** The shell's working-directory variables are no secret, though `PWD` ends like `MYSQL_PWD`, the MySQL client's password variable. They show nothing worth hiding, so they are shown. */
    private const WORKING_DIRECTORY = '/^(?:OLD)?PWD$/';

    private const WEBHOOK = '/webhook/i';

    /** An OAuth client's identifier (`oauth_client_id`) is public: it names the application, it does not sign in. */
    private const PUBLIC_IDENTIFIER = '/client[_\-]?id$/i';

    /** A value that is a payment provider's secret key, whatever key it is stored under (`sk_live_...`, `rk_test_...`). */
    private const SECRET_VALUE = '/^(?:sk|rk)_(?:live|test)_/';

    /** A key that names how long something lasts: with a number as its value it is no secret (`form_token_expiry`). */
    private const DURATION = '/(?:expiry|expires?|lifetime|ttl|timeout|duration)$/i';

    /**
     * Whether a setting's name says its value is a secret, whatever the spelling (`smtp_password` and `smtpPassword`
     * both are).
     *
     * @param mixed $value the key's value, when known: a number under a key that names a duration is not a secret
     */
    public static function isSecretKey(string $key, mixed $value = null): bool
    {
        if (preg_match(self::SECRET, $key) !== 1 || preg_match(self::PUBLIC_IDENTIFIER, $key) === 1 || preg_match(self::WORKING_DIRECTORY, $key) === 1) {
            return false;
        }

        return !(is_numeric($value) && preg_match(self::DURATION, $key) === 1);
    }

    /**
     * The tree with the value of every secret key replaced by $replacement, or the key removed when
     * $replacement is null. The rules are the ones in the description of the class. The tree passed in is not changed.
     *
     * @param array<array-key, mixed> $settings The settings tree, as nested arrays
     * @param string|null $replacement The text put where a secret was; null removes the key instead
     *
     * @return array<array-key, mixed> A copy of the tree with the secrets replaced or removed and addresses and objects reduced to what is safe to show
     */
    public static function redact(array $settings, ?string $replacement = self::MARKER): array
    {
        $result = [];
        foreach ($settings as $key => $value) {
            if ((is_string($key) && self::isSecretKey($key, $value)) || (is_string($value) && preg_match(self::SECRET_VALUE, $value) === 1)) {
                if ($replacement !== null) {
                    $result[$key] = $replacement;
                }

                continue;
            }
            if (is_string($key) && preg_match(self::WEBHOOK, $key) === 1) {
                $result[$key] = self::reduceAddresses($value);

                continue;
            }
            if (is_object($value)) {
                $result[$key] = '[object ' . explode("\0", $value::class)[0] . ']';

                continue;
            }
            if (is_int($key) && is_string($value) && preg_match('~^([A-Za-z0-9_.\-]+)(\s*=\s*)~', $value, $pair) === 1 && self::isSecretKey($pair[1])) {
                if ($replacement !== null) {
                    $result[$key] = $pair[1] . $pair[2] . $replacement;
                }

                continue;
            }
            $result[$key] = is_array($value) ? self::redact($value, $replacement) : (is_string($value) ? self::withoutQueryTokens(self::withoutUserInfo($value), is_string($key) ? $key : '') : $value);
        }

        return $result;
    }

    /**
     * The values of the secrets in the tree: the strings under a secret key (an array under one gives each string in it) and payment provider keys, as they
     * are, for taking out of text that was not made from the tree (what a plugin adds to a report). A value shorter than six characters is left out: it
     * cannot be told from the words around it.
     *
     * @param array<array-key, mixed> $tree The settings tree, as nested arrays
     *
     * @return list<string> The secret strings found, each once
     */
    public static function secretValues(array $tree): array
    {
        $found = [];
        $collect = static function (mixed $value) use (&$collect, &$found): void {
            if (is_array($value)) {
                foreach ($value as $inner) {
                    $collect($inner);
                }
            } elseif (is_string($value) && strlen($value) >= 6) {
                $found[$value] = true;
            }
        };
        foreach ($tree as $key => $value) {
            if ((is_string($key) && self::isSecretKey($key, $value)) || (is_string($value) && preg_match(self::SECRET_VALUE, $value) === 1)) {
                $collect($value);
            } elseif (is_array($value)) {
                foreach (self::secretValues($value) as $inner) {
                    $found[$inner] = true;
                }
            }
        }

        return array_map('strval', array_keys($found));
    }

    /**
     * The text with each of the values replaced by the marker, the longest first.
     *
     * @param list<string> $values The secret values to take out, as `secretValues()` returns them
     */
    public static function withoutValues(string $text, array $values): string
    {
        usort($values, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($values as $value) {
            if ($value !== '') {
                $text = str_replace($value, self::MARKER, $text);
            }
        }

        return $text;
    }

    /**
     * A query string, or an address that has a query, without the values of the parameters that carry a credential.
     */
    private static function withoutQueryTokens(string $value, string $key): string
    {
        if (preg_match('/query_string$/i', $key) === 1) {
            return QueryRedactor::query($value);
        }
        if (str_contains($value, '?') && preg_match('~^(?:/|[a-z][a-z0-9+.\-]*://)~i', $value) === 1) {
            return QueryRedactor::uri($value);
        }

        return $value;
    }

    /**
     * A value without the passwords it carries: a password parameter of a connection string (`password=`, `pwd=`, `passwd=`, `pass=`, any letter case, up
     * to the next `;` or the end of the line), then the user name and password of an address. Both fail closed. For an address the user information is
     * everything after `//` up to the LAST `@`, wherever the password has an `@`, `:`, `/`, `?`, `#` or white space in it. Two rules:
     *  - after `scheme://`, up to the first `/`, any `@` ends user information (so `https://host?to=a@b` loses `host?to=a@`: a value nobody
     *    needs whole in a report);
     *  - after `scheme://`, or at the start of a value with no scheme (a proxy or a DSN, `user:secret@host:3128`), text that has a colon before an
     *    `@` on the same line is `user:secret@`: it is removed through the last `@` of the line, whatever the secret holds, so `https://host/@user`
     *    (no colon before the `@`) and an e-mail address stay as they are, while `https://host:8080/@user` (a port before a later `@`),
     *    `mailto:x@y.com` and an address whose query holds an `@` are over-redacted. That is accepted: a report that hides too much is safe, one
     *    that shows part of a password is not.
     */
    public static function withoutUserInfo(string $value): string
    {
        $value = (string) preg_replace('~(?<![A-Za-z0-9_])((?:password|passwd|pwd|pass)[ \t]*=)[^;\r\n]*~i', '$1', $value);
        if (!str_contains($value, '@')) {
            return $value;
        }
        $value = (string) preg_replace('~(?<=://)[^/\s:@]*:[^\r\n]*@~', '', $value);
        $value = (string) preg_replace('~^[^/\s:@]+:(?!//)[^\r\n]*@~', '', $value);

        return str_contains($value, '://') ? (string) preg_replace('~(?<=://)[^/\r\n]*@~', '', $value) : $value;
    }

    /**
     * Every address in the value reduced to its scheme and host (the rest of the entries kept).
     */
    private static function reduceAddresses(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(static fn (mixed $entry): mixed => self::reduceAddresses($entry), $value);
        }
        if (is_string($value) && preg_match('~^[a-z][a-z0-9+.\-]*://~i', $value) === 1) {
            $parts = parse_url($value);
            if (is_array($parts) && isset($parts['scheme'], $parts['host'])) {
                return $parts['scheme'] . '://' . $parts['host'];
            }

            return '';
        }

        return $value;
    }
}
