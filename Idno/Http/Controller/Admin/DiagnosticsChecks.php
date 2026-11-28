<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

use Idno\Install\ServerChecks;

/**
 * The quick checks of the diagnostics page: which fact about the site is a problem, at what level, and what an administrator is told. The facts are the
 * interface's (`SiteAdministration`); the rules are here, so a test reaches each of them without the legacy application.
 *
 * The result is `status` (`Ok`, or `Failure` when any check is not fine) and a `report` of one entry for each check, each with its `status` (`Ok`,
 * `Warning` or `Failure`) and, when it is not fine, a `message` (HTML: the page prints it as it is, so what a message holds of the server is escaped here).
 */
final class DiagnosticsChecks
{
    public function __construct(private readonly SiteAdministration $site)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function basics(): array
    {
        $basics = ['status' => 'Ok', 'report' => []];

        // The release against the newest build GitHub reports (nothing is reported when it could not be asked)
        $latest = $this->site->latestBuild();
        if ($latest !== null && $latest !== '' && $latest !== '0') {
            if ($this->site->build() < $latest) {
                $basics['status'] = 'Failure';
                $basics['report']['version'] = [
                    'status' => 'Warning',
                    'message' => 'Your build of Idno is behind the latest version from Github, if you\'re having problems you might try updating to the latest version!<br /> <a href="https://github.com/idno/idno" target="_blank">Update now.</a>',
                ];
            } else {
                $basics['report']['version'] = ['status' => 'Ok'];
            }
        }

        // An official package, or a git checkout
        if ($this->site->isPackaged()) {
            $basics['report']['package'] = ['status' => 'Ok'];
        } else {
            $basics['status'] = 'Failure';
            $basics['report']['package'] = [
                'status' => 'Warning',
                'message' => 'You appear to be running directly from a git checkout. While this is fine, you might find a pre-packaged version of Idno more stable.',
            ];
        }

        if (!$this->site->isSecure()) {
            $basics['status'] = 'Failure';
            $basics['report']['security'] = [
                'status' => 'Warning',
                'message' => 'Your site doesn\'t seem to be loaded over HTTPS. We strongly recommend using HTTPS to make your site secure and protect your privacy.',
            ];
        }

        if (version_compare($this->site->phpVersion(), ServerChecks::PHP_VERSION, '>=')) {
            $basics['report']['php-version'] = ['status' => 'Ok'];
        } else {
            $basics['status'] = 'Failure';
            $basics['report']['php-version'] = [
                'status' => 'Failure',
                'message' => 'You are running PHP version ' . $this->site->phpVersion() . ', which cannot run Idno. You may need to ask your server administrator to upgrade PHP for you.',
            ];
        }

        $basics['report']['php-extensions'] = ['status' => 'Ok', 'message' => 'PHP Extension(s): '];
        foreach (ServerChecks::EXTENSIONS as $extension) {
            if (!$this->site->isExtensionLoaded($extension)) {
                $basics['report']['php-extensions']['message'] .= $extension . ', ';
                $basics['report']['php-extensions']['status'] = 'Failure';
                $basics['status'] = 'Failure';
            }
        }
        $basics['report']['php-extensions']['message'] = trim($basics['report']['php-extensions']['message'], ' ,') . ' missing.';

        $configs = $this->site->configRecordCount();
        if ($configs !== 1) {
            $basics['status'] = 'Failure';
            $basics['report']['configuration'] = [
                'status' => 'Warning',
                'message' => $configs . ' Config entries found in database, there should be only one. This is almost certainly not a cause for concern.',
            ];
        }

        $basics['report']['upload-path'] = ['status' => 'Ok', 'message' => ''];
        $this->uploadPath($basics);

        return $this->site->filterBasics($basics);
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
                $fail("Your file system is set to 'local' but you have not specified an upload path (uploadpath = ...;) in your config.ini");
            }

            return;
        }
        $path = htmlspecialchars((string) $folder['resolved']);
        if ($folder['resolved'] === null || !$folder['directory']) {
            $fail('The upload path ' . $path . ' either doesn\'t exist or isn\'t a directory.');

            return;
        }
        if (!$folder['readable']) {
            $fail('We can\'t read data from ' . $path . ' - please check permissions and try again.');
        }
        if (!$folder['writable']) {
            $fail('We can\'t write data to ' . $path . ' - please check it is writable by your web server user.');
        }
    }
}
