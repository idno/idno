<?php

declare(strict_types=1);

namespace Tests\Support;

use Tests\Characterisation\SiteClient;
use Tests\Characterisation\SiteResponse;
use Tests\Templating\PageNormaliser;

/**
 * The engine of a generated matrix of answers: what a set of addresses answers to each kind of caller in each form of request, one line a cell in a
 * text fixture (`<key>: status= type= location= shell= title= main= [keys=] [token=] cache-control= pragma= expires= vary= x-robots-tag=
 * x-content-type-options= referrer-policy= access-control-allow-origin= other=`), recorded from the pages as they are and compared on every run.
 *
 * The using class (which also uses `RecordedAnswers`, for the capture mode) gives the cells (`matrixCells()`: each an array with its `key`, and whatever
 * the class needs to ask it), asks one (`matrixAnswer()`, which builds its line with `matrixDescribe()`), names its fixture, its heading, the secrets
 * a written fixture must not hold, the markers of the seeded secrets it masks, the addresses a body may hold and its scratch directory, and declares
 * three constants, each by glob of a cell's key (`*` within one segment, `**` anything, `?` one character but a `/`, `{a,b}` either text):
 *  - `CHANGED`: a cell that answers differently ON PURPOSE => [reason, [field => value now]]: only those fields are replaced, every other field is
 *    still compared with the recording (`(none)` for a field the answer no longer has);
 *  - `ENVIRONMENT`: a cell whose `main` shows the server in a way no fragment can name => what varies (its `main` is `env`);
 *  - `MASKS`: => list of [pattern, replacement, what varies], applied to the normalised `<main>` or body before the hash.
 * An entry (and every `{a,b}` alternative of it) that matches no cell, a mask that changes no cell and an answer holding a seeded secret fail the test.
 *
 * `IDNO_TEST_CAPTURE_GOLDENS=verify` asks every cell twice and writes the fixture only when both passes agree (a cell that is not the same twice is a
 * defect of the seeding); a capture always fails, naming the fixture, and empties and fills the scratch directory with each cell's normalised content,
 * `secrets.txt` and `defects.txt` (a status above 501, a PHP message, a stack trace, a path, a password hash, a 64-digit hex run, an unexpected address).
 */
trait AnswerMatrix
{
    /** @var array<string, true> the mask patterns that changed some cell's content in this run */
    private array $matrixMaskUsed = [];

    /** @var array<string, string> the seeded secrets found in a response, by cell and what */
    private array $matrixLeaks = [];

    /**
     * The cells, each with its `key` (`<form> <path> as <caller>...`).
     *
     * @return list<array<string, string>>
     */
    abstract protected function matrixCells(): array;

    /**
     * Asks one cell.
     *
     * @param array<string, string> $cell
     *
     * @return array{line: string, content: string, secret: bool, defect: string}
     */
    abstract protected function matrixAnswer(array $cell): array;

    abstract protected static function matrixFixture(): string;

    /** The first line of the fixture, a comment that names the test. */
    abstract protected static function matrixHeading(): string;

    /** The prefix of the scratch directory's name in the temporary directory. */
    abstract protected static function matrixScratchPrefix(): string;

    /** @return list<string> the values a written fixture must not hold (seeded keys, the password, session ids) */
    abstract protected function matrixSecrets(): array;

    /** @return array<string, string> marker => seeded secret, each replaced by its marker before a body is hashed */
    abstract protected function matrixSecretMasks(): array;

    /** @return list<string> the addresses a body may hold without its being a finding of the defect scan */
    abstract protected function matrixKnownAddresses(): array;

    /** @return list<string> entries of the using class's own lists that no cell uses (the default: none) */
    protected function matrixUnusedOwnEntries(): array
    {
        return [];
    }

    /** Runs the matrix: captures it (with `IDNO_TEST_CAPTURE_GOLDENS`) or compares every cell with the fixture. */
    protected function runAnswerMatrix(): void
    {
        $mode = static::captureMode();
        if ($mode !== 'compare' && static::ciRefusesCapture()) {
            $this->fail('IDNO_TEST_CAPTURE_GOLDENS is refused when CI is set: a recording is captured by a person, on purpose.');
        }
        if ($mode !== 'compare' && is_dir(self::matrixScratchDirectory())) {
            array_map('unlink', glob(self::matrixScratchDirectory() . '/*') ?: []);
        }
        $cells = $this->matrixCells();
        $this->assertSame([], $this->matrixUnusedEntries($cells), 'every entry of CHANGED, ENVIRONMENT, MASKS and the class\'s own lists must be used by a cell');
        $passes = $mode === 'verify' ? 2 : 1;
        $runs = [];
        $kept = [];
        $contents = [];
        for ($pass = 0; $pass < $passes; $pass++) {
            $runs[$pass] = [];
            foreach ($cells as $cell) {
                $key = $cell['key'];
                $answer = $this->matrixAnswer($cell);
                $runs[$pass][$key] = $answer['line'];
                $kept[$key] = $answer;
                $contents[$pass][$key] = $answer['content'];
            }
        }
        $this->assertSame([], array_keys($this->matrixLeaks), 'an answer holds a seeded secret');
        $masks = static::MASKS;
        $unusedMasks = $masks === [] ? [] : array_diff(array_unique(array_map(static fn (array $mask): string => $mask[0], array_merge(...array_values($masks)))), array_keys($this->matrixMaskUsed));
        $this->assertSame([], array_values($unusedMasks), 'a mask matched nothing in any cell: the page changed, or the pattern is wrong');
        $fields = $runs[0];
        $differences = [];
        if ($passes === 2) {
            foreach ($runs[0] as $key => $line) {
                if ($runs[1][$key] !== $line) {
                    $differences[] = $key . ":\n  " . $line . "\n  " . $runs[1][$key];
                    $this->matrixWriteScratchFile($key . '.pass-1', $contents[0][$key]);
                    $this->matrixWriteScratchFile($key . '.pass-2', $contents[1][$key]);
                }
            }
        }
        if ($mode !== 'compare') {
            if ($differences !== []) {
                $this->fail('IDNO_TEST_CAPTURE_GOLDENS=' . $mode . ': nothing was written; these cells are not the same twice (a defect of the seeding, never listed in ENVIRONMENT):' . "\n" . implode("\n", $differences));
            }
            $text = static::matrixHeading() . "\n" . implode("\n", array_map(static fn (string $key, string $line): string => $key . ': ' . $line, array_keys($fields), $fields)) . "\n";
            $this->matrixRefuseSecrets($text);
            file_put_contents(static::matrixFixture(), $text);
            $this->matrixWriteScratch($kept);
            $this->fail('IDNO_TEST_CAPTURE_GOLDENS=' . $mode . ': ' . count($fields) . ' cells were WRITTEN to ' . static::matrixFixture() . ', not compared, so this run proves nothing. Review git diff, then run again without it.');
        }
        $this->assertSame([], $this->matrixDifferencesFromTheRecording($fields));
    }

    /**
     * The entries of CHANGED, ENVIRONMENT, MASKS and the class's own lists that no cell uses.
     *
     * @param list<array<string, string>> $cells
     *
     * @return list<string>
     */
    private function matrixUnusedEntries(array $cells): array
    {
        $keys = array_map(static fn (array $cell): string => $cell['key'], $cells);
        $unused = [];
        foreach ([['CHANGED', static::CHANGED], ['ENVIRONMENT', static::ENVIRONMENT], ['MASKS', static::MASKS]] as [$name, $entries]) {
            foreach (array_keys($entries) as $glob) {
                // every alternative of a `{a,b}` must match a cell: a misspelt one would be dead while its siblings matched
                foreach (self::matrixExpandBraces($glob) as $alternative) {
                    if (array_filter($keys, static fn (string $key): bool => self::matrixGlobMatchesOne($alternative, $key)) === []) {
                        $unused[] = $name . ': ' . $glob . ($alternative === $glob ? '' : ' (' . $alternative . ')');
                    }
                }
            }
        }

        return [...$unused, ...$this->matrixUnusedOwnEntries()];
    }

    /**
     * What the recording says and the answers differ in: the cells that changed, the cells that are new and the recorded cells no address makes any more.
     *
     * @param array<string, string> $answers
     *
     * @return list<string>
     */
    private function matrixDifferencesFromTheRecording(array $answers): array
    {
        $this->assertFileExists(static::matrixFixture(), 'there is no recording: capture it with IDNO_TEST_CAPTURE_GOLDENS=verify on the code that answers today');
        $recorded = [];
        foreach (file(static::matrixFixture(), FILE_IGNORE_NEW_LINES) ?: [] as $row) {
            if ($row === '' || $row[0] === '#') {
                continue;
            }
            [$key, $line] = explode(': ', $row, 2);
            $recorded[$key] = $line;
        }
        $differences = [];
        foreach ($answers as $key => $line) {
            $changed = $this->matrixChangedFor($key);
            if (!isset($recorded[$key])) {
                $differences[] = $key . ': has no recording; answered ' . $line;
            } elseif ($changed !== null) {
                $now = self::matrixParse($line);
                $was = self::matrixParse($recorded[$key]);
                foreach (array_keys($changed[1]) as $field) {
                    if (!array_key_exists($field, $now) && !array_key_exists($field, $was)) {
                        $differences[] = $key . ': is listed in CHANGED with ' . $field . ', which neither the recording nor the answer has';
                    }
                }
                foreach (array_unique([...array_keys($now), ...array_keys($was)]) as $field) {
                    if (array_key_exists($field, $changed[1])) {
                        if (($now[$field] ?? '(none)') !== $changed[1][$field]) {
                            $differences[] = $key . ': is listed in CHANGED (' . $changed[0] . ') and must have ' . $field . '=' . $changed[1][$field] . ', has ' . ($now[$field] ?? '(none)');
                        }
                    } elseif (($now[$field] ?? null) !== ($was[$field] ?? null)) {
                        $differences[] = $key . ': is listed in CHANGED, which does not list ' . $field . ', recorded ' . $field . '=' . ($was[$field] ?? '(none)') . ', answered ' . ($now[$field] ?? '(none)');
                    }
                }
            } elseif ($recorded[$key] !== $line) {
                $differences[] = $key . ":\n  recorded " . $recorded[$key] . "\n  answered " . $line;
            }
        }
        foreach (array_diff_key($recorded, $answers) as $key => $line) {
            $differences[] = $key . ': is recorded and no address makes the cell any more (delete the line with the address)';
        }

        return $differences;
    }

    /** @return array{0: string, 1: array<string, string>}|null */
    private function matrixChangedFor(string $key): ?array
    {
        foreach (static::CHANGED as $glob => $change) {
            if (self::matrixGlobMatches($glob, $key)) {
                return $change;
            }
        }

        return null;
    }

    /** Whether a glob matches a key: `*` within a segment, `**` anything, `?` one character but a `/`, `{a,b}` either text. */
    protected static function matrixGlobMatches(string $glob, string $key): bool
    {
        foreach (self::matrixExpandBraces($glob) as $alternative) {
            if (self::matrixGlobMatchesOne($alternative, $key)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> the glob with each `{a,b}` replaced by each of its texts in turn */
    private static function matrixExpandBraces(string $glob): array
    {
        if (preg_match('/\{([^{}]*)\}/', $glob, $found, PREG_OFFSET_CAPTURE) !== 1) {
            return [$glob];
        }
        $expanded = [];
        foreach (explode(',', $found[1][0]) as $text) {
            $expanded = [...$expanded, ...self::matrixExpandBraces(substr($glob, 0, $found[0][1]) . $text . substr($glob, $found[0][1] + strlen($found[0][0])))];
        }

        return $expanded;
    }

    private static function matrixGlobMatchesOne(string $glob, string $key): bool
    {
        $pattern = preg_replace_callback('/\*\*|\*|\?|[^*?]+/', static fn (array $m): string => match ($m[0]) {
            '**' => '.*',
            '*' => '[^/]*',
            '?' => '[^/]',
            default => preg_quote($m[0], '~'),
        }, $glob);

        return preg_match('~^' . $pattern . '$~s', $key) === 1;
    }

    private static function matrixEnvironmentFor(string $key): bool
    {
        foreach (array_keys(static::ENVIRONMENT) as $glob) {
            if (self::matrixGlobMatches($glob, $key)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, string> */
    private static function matrixParse(string $line): array
    {
        $names = ['status', 'type', 'location', 'shell', 'title', 'main', 'keys', 'token', 'cache-control', 'pragma', 'expires', 'vary', 'x-robots-tag', 'x-content-type-options', 'referrer-policy', 'access-control-allow-origin', 'other'];
        $fields = [];
        foreach (preg_split('/ (?=(?:' . implode('|', array_map('preg_quote', $names)) . ')=)/', $line) ?: [] as $part) {
            [$name, $value] = explode('=', $part, 2) + [1 => ''];
            $fields[$name] = $value;
        }

        return $fields;
    }

    /**
     * The messages waiting in a session, read (and so used up) by a request for the home page as JSON, which prints them.
     *
     * @return list<string>
     */
    protected function matrixMessagesAfter(string $cookie, SiteClient $client): array
    {
        $page = $client->request('GET', '/?_t=json', ['Cookie' => $cookie]);
        $messages = [];
        foreach ((json_decode($page->body, true)['messages'] ?? []) as $message) {
            $messages[] = is_array($message) ? (string) ($message['message'] ?? '') : (string) $message;
        }

        return $messages;
    }

    /** Records the seeded secrets an answer holds (the using class finds them); the run fails when there is any. @param list<string> $found */
    protected function matrixNoteLeaks(string $key, array $found): void
    {
        foreach ($found as $what) {
            $this->matrixLeaks[$key . ': ' . $what] = $what;
        }
    }

    /**
     * The text of an answer as it is hashed: the site's address, ids and tokens normalised, the seeded secrets masked (each by its own marker), the time
     * zone select reduced to its selected zone.
     */
    private function matrixNormalised(string $text, string $base, bool $html, bool &$secret): string
    {
        $text = PageNormaliser::normalise($text, $base, $html);
        foreach ($this->matrixSecretMasks() as $mask => $value) {
            if (str_contains($text, $value)) {
                $secret = true;
                $text = str_replace($value, $mask, $text);
            }
        }

        // the ids a link's form is given by uniqid() (`f` and 13 hex digits), also where the markup is a JSON string (`data-form-id=\"f...\"`, which
        // PageNormaliser does not read): numbered by first appearance
        if (preg_match_all('/\bdata-form-id=\\\\?"(f[0-9a-f]{13})/', $text, $found) > 0) {
            $numbers = [];
            foreach ($found[1] as $id) {
                $numbers[$id] ??= '{form-' . (count($numbers) + 1) . '}';
            }
            $text = strtr($text, $numbers);
        }

        // the form token and its time, also where the markup is a JSON string (`name=\"__bTk\" value=\"...\"`)
        $text = preg_replace('/(name=\\\\?"__bTs\\\\?" value=\\\\?")\d{9,12}/', '$1{token-time}', $text) ?? $text;
        $text = preg_replace('/(name=\\\\?"__bTk\\\\?" value=\\\\?")[0-9a-f]{64}/', '$1{token}', $text) ?? $text;

        // a time zone select: its labels move with the date and its list with the PHP build, so only the zone it has selected is kept
        return preg_replace_callback('~<select\b[^>]*\bname="timezone"[^>]*>.*?</select>~is', static function (array $m): string {
            $selected = preg_match('~<option\b[^>]*\bvalue="([^"]*)"[^>]*\bselected\b~i', $m[0], $found) === 1 ? $found[1] : '';

            return '<select name="timezone">{the time zones, selected: ' . $selected . '}</select>';
        }, $text) ?? $text;
    }

    /**
     * The line of one cell.
     *
     * @param bool $golden whether the cell's `<main>` is held by a golden page (recorded as `golden`)
     *
     * @return array{line: string, content: string, secret: bool, defect: string}
     */
    protected function matrixDescribe(SiteResponse $r, string $base, string $key, ?string $token, bool $golden = false): array
    {
        $type = (string) ($r->lines('content-type')[0] ?? '');
        $html = str_contains(strtolower($type), 'text/html');
        $json = str_contains(strtolower($type), 'json') && !str_contains(strtolower($type), 'javascript');
        $secret = false;
        $body = $this->matrixNormalised($r->body, $base, $html, $secret);
        $content = $body;
        $shell = 'none';
        $title = '-';
        $keys = null;
        $hasMain = false;
        if ($html) {
            if (preg_match('/<title\b[^>]*>(.*?)<\/title>/is', $body, $found) === 1) {
                $title = trim(preg_replace('/\s+/', ' ', html_entity_decode($found[1], ENT_QUOTES)) ?? '');
            }
            if (preg_match('/<body\b[^>]*\bclass="\s*([^"\s]*)/i', $body, $found) === 1) {
                $shell = $found[1] === '' ? 'none' : $found[1];
            }
            if (preg_match('/<main\b.*?<\/main>/is', $body, $found) === 1) {
                $hasMain = true;
                $content = $found[0];
                if (preg_match('/<p class="p-summary">([^<]*)<\/p>/', $content, $found) === 1) {
                    // the page of an exception holds the server's paths and a trace, which differ with every site: only the exception's message is kept
                    $content = '[the page of an exception: ' . preg_replace('/ in \S+:\d+$/', '', html_entity_decode($found[1], ENT_QUOTES)) . ']';
                }
            }
        } elseif ($json) {
            $shell = 'json';
            $decoded = json_decode($r->body, true);
            if (is_array($decoded)) {
                $names = array_map('strval', array_keys($decoded));
                sort($names);
                $keys = $names === [] ? '-' : implode(',', $names);
            }
        } elseif (str_contains(strtolower($type), 'javascript')) {
            $shell = 'jsonp';
        }
        foreach (static::MASKS as $glob => $masks) {
            if (self::matrixGlobMatches($glob, $key)) {
                foreach ($masks as [$pattern, $replacement]) {
                    $masked = preg_replace($pattern, $replacement, $content) ?? $content;
                    if ($masked !== $content) {
                        $this->matrixMaskUsed[$pattern] = true;
                    }
                    $content = $masked;
                }
            }
        }
        if (trim($content) === '') {
            $mainField = '-';
        } elseif (self::matrixEnvironmentFor($key)) {
            $mainField = 'env';
        } elseif ($html && $golden) {
            $mainField = 'golden';
        } else {
            $mainField = ($hasMain ? '' : 'body:') . substr(hash('sha256', $content), 0, 16);
        }
        $values = [];
        foreach ($r->lines as $line) {
            [$name, $value] = explode(':', $line, 2);
            $values[strtolower(trim($name))][] = trim($value);
        }
        $date = isset($values['date'][0]) ? strtotime($values['date'][0]) : false;
        $get = static function (string $name) use ($values, $date, $base): string {
            if (!isset($values[$name])) {
                return '-';
            }
            $out = [];
            foreach ($values[$name] as $value) {
                if ($name === 'expires' && ($at = strtotime($value)) !== false) {
                    $value = $at < 946684800 ? '<past>' : '<future: ' . ($date === false ? '?' : (int) round(($at - $date) / 86400)) . ' days>';
                }
                $out[] = PageNormaliser::normalise($value, $base);
            }

            return implode(' | ', $out);
        };
        $location = '-';
        if (isset($values['location'])) {
            // the site's address is replaced, and a `fwd` address (base64, the page to go to) is decoded and so replaced; the rest of the query is kept as sent
            $location = PageNormaliser::normalise($values['location'][0], $base);
            $location = (string) preg_replace_callback('/(\bfwd=)([A-Za-z0-9_,%-]+)/', static fn (array $m): string => $m[1] . '<' . PageNormaliser::normalise(\Idno\Core\Webservice::base64UrlDecode(urldecode($m[2])), $base) . '>', $location);
        }
        $listed = ['content-type', 'location', 'cache-control', 'pragma', 'expires', 'vary', 'x-robots-tag', 'x-content-type-options', 'referrer-policy', 'access-control-allow-origin',
            'date', 'set-cookie', 'x-idno-build-fingerprint', 'connection', 'keep-alive', 'host', 'content-length', 'transfer-encoding', 'x-powered-by'];
        $other = array_values(array_diff(array_keys($values), $listed));
        sort($other);
        $line = 'status=' . $r->status . ' type=' . ($type === '' ? '-' : PageNormaliser::normalise($type, $base)) . ' location=' . $location . ' shell=' . $shell . ' title=' . $title
            . ' main=' . $mainField . ($keys === null ? '' : ' keys=' . $keys) . ($token === null ? '' : ' token=' . $token) . ' cache-control=' . $get('cache-control') . ' pragma=' . $get('pragma') . ' expires=' . $get('expires') . ' vary=' . $get('vary')
            . ' x-robots-tag=' . $get('x-robots-tag') . ' x-content-type-options=' . $get('x-content-type-options') . ' referrer-policy=' . $get('referrer-policy')
            . ' access-control-allow-origin=' . $get('access-control-allow-origin') . ' other=' . ($other === [] ? '-' : implode(',', $other));

        return ['line' => $line, 'content' => $content, 'secret' => $secret, 'defect' => $this->matrixDefectIn($r)];
    }

    /** What looks like a defect in an answer, looked for in the body as sent: reported by a capture, never asserted. */
    private function matrixDefectIn(SiteResponse $r): string
    {
        $found = [];
        if ($r->status >= 500 && $r->status !== 501) {
            $found[] = 'status ' . $r->status . ': ' . self::matrixExcerpt($r->body, '/<p class="p-summary">([^<]*)<\/p>|"message":\s*"([^"]*)"/');
        }
        $patterns = [
            'a PHP message' => '/(?:<b>)?(?:Warning|Notice|Deprecated|Fatal error|Parse error)(?:<\/b>)?:\s(?!Access credentials were sent over a non-secured connection)[^\n<]{0,120}/',
            'a stack trace' => '/Stack trace|(?:^|\n)#0 /',
            'a filesystem path' => '~(?<![A-Za-z0-9:/.])/(?:Users|home|var|tmp|private|srv|opt|etc)/[A-Za-z0-9_.-]+~',
            'a password hash' => '/\$2y\$\d\d\$[A-Za-z0-9.\/]{20,}/',
            'a 64-digit hex run' => '/(?<![0-9a-f])[0-9a-f]{64}(?![0-9a-f])/i',
        ];
        // the session's own form token is in every form, and is no finding
        $scanned = preg_replace('/(name=\\\\?"__bTk\\\\?" value=\\\\?")[0-9a-f]{64}/', '$1{token}', $r->body) ?? $r->body;
        foreach ($patterns as $what => $pattern) {
            if (preg_match($pattern, $scanned, $m) === 1) {
                $found[] = $what . ': ' . substr(trim($m[0]), 0, 100);
            }
        }
        if (preg_match_all('/[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+\.[A-Za-z0-9.-]+/', $r->body, $m) > 0) {
            $others = array_diff(array_unique($m[0]), $this->matrixKnownAddresses());
            if ($others !== []) {
                $found[] = 'an address outside the ones seeded: ' . implode(', ', array_slice($others, 0, 3));
            }
        }

        return implode('; ', $found);
    }

    private static function matrixExcerpt(string $body, string $pattern): string
    {
        if (preg_match($pattern, $body, $found) === 1) {
            return trim(html_entity_decode(implode(' ', array_slice($found, 1))));
        }

        return substr(trim(strip_tags($body)), 0, 120);
    }

    private function matrixRefuseSecrets(string $text): void
    {
        $this->assertSame(0, preg_match('/(?<![0-9a-f])[0-9a-f]{64}(?![0-9a-f])/i', $text), 'The matrix holds a 64-digit hex value: a secret. It is not written.');
        foreach ($this->matrixSecrets() as $secret) {
            $this->assertStringNotContainsString($secret, $text, 'The matrix holds a secret. It is not written.');
        }
    }

    private static function matrixScratchDirectory(): string
    {
        return sys_get_temp_dir() . '/' . static::matrixScratchPrefix() . substr(hash('sha256', (string) realpath(dirname(__DIR__, 2))), 0, 12);
    }

    private function matrixWriteScratchFile(string $name, string $content): void
    {
        $directory = self::matrixScratchDirectory();
        is_dir($directory) || mkdir($directory, 0700, true);
        file_put_contents($directory . '/' . preg_replace('/[^A-Za-z0-9._@-]+/', '_', $name) . '.txt', $content);
    }

    /**
     * Empties the scratch directory and fills it with the normalised content of each cell and the defect list.
     *
     * @param array<string, array{line: string, content: string, secret: bool, defect: string}> $kept
     */
    private function matrixWriteScratch(array $kept): void
    {
        $directory = self::matrixScratchDirectory();
        if (is_dir($directory)) {
            array_map('unlink', glob($directory . '/*') ?: []);
        } else {
            mkdir($directory, 0700, true);
        }
        $defects = [];
        $secrets = [];
        foreach ($kept as $key => $answer) {
            file_put_contents($directory . '/' . preg_replace('/[^A-Za-z0-9._@-]+/', '_', $key) . '.txt', $answer['content']);
            if ($answer['defect'] !== '') {
                $defects[] = $key . ': ' . $answer['defect'];
            }
            if ($answer['secret']) {
                $secrets[] = $key;
            }
        }
        file_put_contents($directory . '/secrets.txt', implode("\n", $secrets) . "\n");
        file_put_contents($directory . '/defects.txt', implode("\n", $defects) . "\n");
    }
}
