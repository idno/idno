<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

use Idno\Install\ServerChecks;
use Idno\Templating\TemplateTranslation;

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
    public function __construct(private readonly SiteAdministration $site, private readonly TemplateTranslation $translation)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function basics(): array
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
                'message' => $this->translation->translate('You appear to be running directly from a git checkout. While this is fine, you might find a pre-packaged version of Idno more stable.'),
            ];
        }

        if (!$this->site->isSecure()) {
            $basics['status'] = 'Failure';
            $basics['report']['security'] = [
                'status' => 'Warning',
                'message' => $this->translation->translate('Your site doesn\'t seem to be loaded over HTTPS. We strongly recommend using HTTPS to make your site secure and protect your privacy.'),
            ];
        }

        if ($requirements['php']['met']) {
            $basics['report']['php-version'] = ['status' => 'Ok'];
        } else {
            $basics['status'] = 'Failure';
            $basics['report']['php-version'] = [
                'status' => 'Failure',
                'message' => $this->translation->translate('You are running PHP version %s, which cannot run Idno. You may need to ask your server administrator to upgrade PHP for you.', [$this->site->phpVersion()]),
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
        $basics['report']['php-extensions']['message'] = $this->translation->translate('PHP Extension(s): %s missing.', [implode(', ', $absent)]);

        $configs = $this->site->configRecordCount();
        if ($configs !== 1) {
            $basics['status'] = 'Failure';
            $basics['report']['configuration'] = [
                'status' => 'Warning',
                'message' => $this->translation->translate('%d Config entries found in database, there should be only one. This is almost certainly not a cause for concern.', [$configs]),
            ];
        }

        $basics['report']['upload-path'] = ['status' => 'Ok', 'message' => ''];
        $this->uploadPath($basics);

        return $this->site->filterBasics($basics);
    }

    /**
     * What Idno needs of the server and whether this one has it: the PHP version and each required PHP extension. The facts are the interface's; the
     * rule (a version at or above `ServerChecks::PHP_VERSION`, every extension loaded) is here.
     *
     * @return array{php: array{required: string, installed: string, met: bool}, extensions: list<array{name: string, loaded: bool}>}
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
     * @param array<string, mixed> $basics
     */
    private function uploadPath(array &$basics): void
    {
        $folder = $this->site->uploadFolder();
        $fail = static function (string $message) use (&$basics): void {
            $basics['status'] = 'Failure';
            $basics['report']['upload-path']['message'] .= $message;
            $basics['report']['upload-path']['status'] = 'Failure';
        };

        if (!$folder['configured']) {
            // No upload path is set: a site whose files are local needs one
            if ($this->site->filesystem() === 'local') {
                $fail($this->translation->translate("Your file system is set to 'local' but you have not specified an upload path (uploadpath = ...;) in your config.ini"));
            }

            return;
        }
        $path = htmlspecialchars((string) $folder['resolved']);
        if ($folder['resolved'] === null || !$folder['directory']) {
            $fail($this->translation->translate('The upload path %s either doesn\'t exist or isn\'t a directory.', [$path]));

            return;
        }
        if (!$folder['readable']) {
            $fail($this->translation->translate('We can\'t read data from %s - please check permissions and try again.', [$path]));
        }
        if (!$folder['writable']) {
            $fail($this->translation->translate('We can\'t write data to %s - please check it is writable by your web server user.', [$path]));
        }
    }
}
