<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

use Idno\Install\ServerChecks;
use Idno\Storage\Files\FilesCheck;
use Idno\Templating\TemplateTranslation;
use Idno\Translation\TranslatedText;

/**
 * The quick checks of the diagnostics page: which fact about the site is a problem, at what level, and what an administrator is told. The facts are the
 * interface's (`SiteAdministration`); the rules are here, so a test reaches each of them without the legacy application.
 *
 * The result is `status` (`Ok`, or `Failure` when any check is not fine) and a `report` of one entry for each check, each with its `status` (`Ok`,
 * `Warning` or `Failure`) and, when it is not fine, a `message` (HTML: the page prints it as it is). A message is a translated sentence: the sentence
 * has no markup (a catalogue is checked to have the markup of its source, which has none), and what it holds of the server is escaped here before it is
 * put in.
 */
final class DiagnosticsChecks
{
    /**
     * Takes the source of the site's facts and the translator that words the messages.
     */
    public function __construct(private readonly SiteAdministration $site, private readonly TemplateTranslation $translation)
    {
    }

    /**
     * `$inEnglish` is for the plain-text report an administrator pastes to whoever helps with the site: its messages are the English sentences, whatever the page's
     * language.
     *
     * @return array<string, mixed> The `status` of the whole and the `report`: one entry for each check that has something to say, keyed by check name
     */
    public function basics(bool $inEnglish = false): array
    {
        $basics = ['status' => 'Ok', 'report' => []];
        $requirements = $this->requirements();

        // An official package, or a git checkout
        if ($this->site->isPackaged()) {
            $basics['report']['package'] = ['status' => 'Ok'];
        } else {
            $basics['status'] = 'Failure';
            $basics['report']['package'] = [
                'status' => 'Warning',
                'message' => $this->say($inEnglish, 'You appear to be running directly from a git checkout. While this is fine, you might find a pre-packaged version of Idno more stable.'),
            ];
        }

        if (!$this->site->isSecure()) {
            $basics['status'] = 'Failure';
            $basics['report']['security'] = [
                'status' => 'Warning',
                'message' => $this->say($inEnglish, 'Your site doesn\'t seem to be loaded over HTTPS. We strongly recommend using HTTPS to make your site secure and protect your privacy.'),
            ];
        }

        if ($requirements['php']['met']) {
            $basics['report']['php-version'] = ['status' => 'Ok'];
        } else {
            $basics['status'] = 'Failure';
            $basics['report']['php-version'] = [
                'status' => 'Failure',
                'message' => $this->say($inEnglish, 'You are running PHP version %s, which cannot run Idno. You may need to ask your server administrator to upgrade PHP for you.', [$this->site->phpVersion()]),
            ];
        }

        $basics['report']['php-extensions'] = ['status' => 'Ok', 'message' => ''];
        $absent = [];
        foreach ($requirements['extensions'] as $extension) {
            if (!$extension['loaded']) {
                $absent[] = $extension['name'];
                $basics['report']['php-extensions']['status'] = 'Failure';
                $basics['status'] = 'Failure';
            }
        }
        $basics['report']['php-extensions']['message'] = $this->say($inEnglish, 'PHP Extension(s): %s missing.', [implode(', ', $absent)]);

        $configs = $this->site->configRecordCount();
        if ($configs !== 1) {
            $basics['status'] = 'Failure';
            $basics['report']['configuration'] = [
                'status' => 'Warning',
                'message' => $this->say($inEnglish, '%d Config entries found in database, there should be only one. This is almost certainly not a cause for concern.', [$configs]),
            ];
        }

        $basics['report']['upload-path'] = ['status' => 'Ok', 'message' => ''];
        $this->uploadPath($basics, $inEnglish);

        return $this->site->filterBasics($basics);
    }

    /**
     * What Idno needs of the server and whether this one has it: the PHP version and each required PHP extension. The facts are the interface's; the
     * rule (a version at or above `ServerChecks::PHP_VERSION`, every extension loaded) is here.
     *
     * @return array{php: array{required: string, installed: string, met: bool}, extensions: list<array{name: string, loaded: bool}>} The required and installed PHP
     *         version with whether it is enough, and each required extension with whether it is loaded
     */
    public function requirements(): array
    {
        $extensions = [];
        foreach (ServerChecks::EXTENSIONS as $extension) {
            $extensions[] = ['name' => $extension, 'loaded' => $this->site->isExtensionLoaded($extension)];
        }

        return [
            'php' => [
                'required' => ServerChecks::PHP_VERSION,
                'installed' => $this->site->phpVersion(),
                'met' => version_compare($this->site->phpVersion(), ServerChecks::PHP_VERSION, '>='),
            ],
            'extensions' => $extensions,
        ];
    }

    /**
     * Checks the upload path (or the object storage that replaces it) and records any failure in the `upload-path` entry of the report.
     *
     * @param array<string, mixed> $basics The report being built, passed by reference; `status` and `report.upload-path` change when a check fails
     */
    private function uploadPath(array &$basics, bool $inEnglish): void
    {
        $fail = static function (string $message) use (&$basics): void {
            $basics['status'] = 'Failure';
            $basics['report']['upload-path']['message'] .= $message;
            $basics['report']['upload-path']['status'] = 'Failure';
        };

        // Files in object storage are no folder of this server: the store is asked, and the reason it cannot be used is given as it is known
        $store = $this->site->objectStorageCheck();
        if ($store !== null) {
            if (!$store->ok()) {
                $fail($this->objectStorageProblem($store, $inEnglish));
            }

            return;
        }

        $folder = $this->site->uploadFolder();

        if (!$folder['configured']) {
            // No upload path is set: a site whose files are local needs one
            if ($this->site->filesystem() === 'local') {
                $fail($this->say($inEnglish, "Your file system is set to 'local' but you have not specified an upload path (uploadpath = ...;) in your config.ini"));
            }

            return;
        }
        $path = htmlspecialchars((string) $folder['resolved']);
        if ($folder['resolved'] === null || !$folder['directory']) {
            $fail($this->say($inEnglish, 'The upload path %s either doesn\'t exist or isn\'t a directory.', [$path]));

            return;
        }
        if (!$folder['readable']) {
            $fail($this->say($inEnglish, 'We can\'t read data from %s - please check permissions and try again.', [$path]));
        }
        if (!$folder['writable']) {
            $fail($this->say($inEnglish, 'We can\'t write data to %s - please check it is writable by your web server user.', [$path]));
        }
    }

    /**
     * What is wrong with the object storage, by reason. It holds no bucket and no credential: the maintainer knows which they are, and a report is pasted to
     * whoever helps with the site. The words of a wrong setting are the ones the settings check wrote (they name the setting and never its value).
     */
    private function objectStorageProblem(FilesCheck $check, bool $inEnglish): string
    {
        return match ($check->kind) {
            FilesCheck::SETTING => $this->say($inEnglish, 'Your files are kept in object storage, but its settings in config.ini or the environment are wrong: %s', [htmlspecialchars($check->detail)]),
            FilesCheck::UNREACHABLE => $this->say($inEnglish, 'Your files are kept in object storage, and this server could not reach the service. Check that the server may connect to it, and the address in aws_endpoint if there is one.'),
            FilesCheck::CREDENTIALS => $this->say($inEnglish, 'Your files are kept in object storage, and the service refused the access key. Check aws_key and aws_secret in config.ini or the environment.'),
            FilesCheck::PERMISSION => match ($check->step) {
                'read' => $this->say($inEnglish, 'Your files are kept in object storage, and the service does not let the access key read files. Check what the key is allowed to do with the bucket.'),
                'delete' => $this->say($inEnglish, 'Your files are kept in object storage, and the service does not let the access key delete files. Check what the key is allowed to do with the bucket.'),
                default => $this->say($inEnglish, 'Your files are kept in object storage, and the service does not let the access key write files. Check what the key is allowed to do with the bucket.'),
            },
            FilesCheck::BUCKET => $this->say($inEnglish, 'Your files are kept in object storage, and the service has no bucket with the name in uploadpath. Check the name.'),
            FilesCheck::REGION => $this->say($inEnglish, 'Your files are kept in object storage, and the bucket is in another region than the one in aws_region. Check the region.'),
            default => $this->say($inEnglish, 'Your files are kept in object storage, and it could not be used for a reason Idno does not know. The server\'s error log has what the service answered.'),
        };
    }

    /**
     * A message in the page's language, or in English with its values put in.
     *
     * @param array<int, string|int> $subs The values put into the sentence's `%s` and `%d` placeholders, in order
     */
    private function say(bool $inEnglish, #[TranslatedText] string $text, array $subs = []): string
    {
        if ($inEnglish) {
            return $subs === [] ? $text : vsprintf($text, $subs);
        }

        return $this->translation->translate($text, $subs);
    }
}
