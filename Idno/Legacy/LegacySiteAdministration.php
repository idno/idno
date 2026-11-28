<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Common\ContentType;
use Idno\Common\Page;
use Idno\Core\Idno;
use Idno\Core\RemoteVersion;
use Idno\Core\Statistics;
use Idno\Core\Version;
use Idno\Http\Controller\Admin\SiteAdministration;
use Idno\Install\ServerChecks;

/**
 * What the administration pages ask the site, over the legacy application: what `Idno\Pages\Admin\Welcome`, `Statistics` and `Diagnostics` asked,
 * moved here unchanged, so the same lookups are made in the same order.
 */
final class LegacySiteAdministration implements SiteAdministration
{
    public function firstComposeUrl(): string
    {
        foreach (ContentType::getRegistered() as $type) {
            if ($type instanceof ContentType && !empty($type->createable)) {
                return (string) $type->getEditURL();
            }
        }

        return '';
    }

    public function mailIsSetUp(): bool
    {
        return !empty(Idno::site()->config()->smtp_host);
    }

    public function queueIsAsynchronous(): bool
    {
        return Idno::site()->queue()->isAsynchronous();
    }

    public function statistics(string $report): array
    {
        $statistics = Statistics::gather($report === '' ? null : $report);

        return is_array($statistics) ? $statistics : [];
    }

    public function diagnosticsBasics(): array
    {
        $basics = [
            'status' => 'Ok',
            'report' => [],
        ];

        // Check Idno version: this asks GitHub for the latest build (RemoteVersion), once for the request
        if ($remoteVersion = RemoteVersion::build()) {
            if (Version::build() < $remoteVersion) {
                $basics['status'] = 'Failure';
                $basics['report']['version'] = [
                    'status' => 'Warning',
                    'message' => 'Your build of Idno is behind the latest version from Github, if you\'re having problems you might try updating to the latest version!<br /> <a href="https://github.com/idno/idno" target="_blank">Update now.</a>',
                ];
            } else {
                $basics['report']['version'] = [
                    'status' => 'Ok',
                ];
            }
        }

        // Check to see if this is an official package
        if (Version::get('revision')) {
            $basics['report']['package'] = [
                'status' => 'Ok',
            ];
        } else {
            $basics['status'] = 'Failure';
            $basics['report']['package'] = [
                'status' => 'Warning',
                'message' => 'You appear to be running directly from a git checkout. While this is fine, you might find a pre-packaged version of Idno more stable.',
            ];
        }

        // Check SSL
        if (!Page::isSSL()) {
            $basics['status'] = 'Failure';
            $basics['report']['security'] = [
                'status' => 'Warning',
                'message' => 'Your site doesn\'t seem to be loaded over HTTPS. We strongly recommend using HTTPS to make your site secure and protect your privacy.',
            ];
        }

        // Check PHP version
        if (version_compare(PHP_VERSION, ServerChecks::PHP_VERSION, '>=')) {
            $basics['report']['php-version'] = [
                'status' => 'Ok',
            ];
        } else {
            $basics['report']['php-version'] = [
                'status' => 'Failure',
                'message' => 'You are running PHP version ' . phpversion() . ', which cannot run Idno. You may need to ask your server administrator to upgrade PHP for you.',
            ];
            $basics['status'] = 'Failure';
        }

        // Check installed extensions
        $basics['report']['php-extensions'] = ['status' => 'Ok', 'message' => 'PHP Extension(s): '];
        foreach (ServerChecks::EXTENSIONS as $extension) {
            if (!extension_loaded($extension)) {
                $basics['report']['php-extensions']['message'] .= "$extension, ";
                $basics['report']['php-extensions']['status'] = 'Failure';
                $basics['status'] = 'Failure';
            }
        }
        $basics['report']['php-extensions']['message'] = trim($basics['report']['php-extensions']['message'], ' ,') . ' missing.';

        // Check for configuration bug
        $configs = Idno::site()->db()->getRecords([], [], PHP_INT_MAX, 0, 'config');
        if (count($configs) != 1) {
            $basics['report']['configuration']['message'] = count($configs) . ' Config entries found in database, there should be only one. This is almost certainly not a cause for concern.';
            $basics['report']['configuration']['status'] = 'Warning';
            $basics['status'] = 'Failure';
        }

        // Check upload directory (if set)
        $basics['report']['upload-path'] = ['status' => 'Ok', 'message' => ''];
        $upload_path = Idno::site()->config()->uploadpath;
        if (!empty($upload_path)) {
            if ($upload_path = realpath($upload_path)) {
                if (substr($upload_path, -1) != '/' && substr($upload_path, -1) != '\\') {
                    $upload_path .= '/';
                }
                if (file_exists($upload_path) && is_dir($upload_path)) {
                    if (!is_readable($upload_path)) {
                        $basics['status'] = 'Failure';
                        $basics['report']['upload-path']['message'] .= 'We can\'t read data from ' . htmlspecialchars($upload_path) . ' - please check permissions and try again.';
                        $basics['report']['upload-path']['status'] = 'Failure';
                    }
                    if (!is_writable($upload_path)) {
                        $basics['status'] = 'Failure';
                        $basics['report']['upload-path']['message'] .= 'We can\'t write data to ' . htmlspecialchars($upload_path) . ' - please check it is writable by your web server user.';
                        $basics['report']['upload-path']['status'] = 'Failure';
                    }
                } else {
                    $basics['status'] = 'Failure';
                    $basics['report']['upload-path']['message'] .= 'The upload path ' . htmlspecialchars($upload_path) . ' either doesn\'t exist or isn\'t a directory.';
                    $basics['report']['upload-path']['status'] = 'Failure';
                }
            } else {
                $basics['status'] = 'Failure';
                $basics['report']['upload-path']['message'] .= 'The upload path ' . htmlspecialchars((string) $upload_path) . ' either doesn\'t exist or isn\'t a directory.';
                $basics['report']['upload-path']['status'] = 'Failure';
            }
        } else {
            // We don't have an upload path set, do we need one?
            if (Idno::site()->config()->filesystem == 'local') {
                $basics['status'] = 'Failure';
                $basics['report']['upload-path']['message'] .= "Your file system is set to 'local' but you have not specified an upload path (uploadpath = ...;) in your config.ini";
                $basics['report']['upload-path']['status'] = 'Failure';
            }
        }

        return Idno::site()->events()->triggerEvent('diagnostics/basics', [], $basics);
    }

    public function runningConfiguration(): array
    {
        $config = Idno::site()->config();

        return ['config' => (array) $config->config, 'ini_config' => (array) $config->ini_config];
    }

    public function sessionData(): array
    {
        return (array) ($_SESSION ?? []);
    }

    public function filterDiagnosticsReport(string $report): string
    {
        return (string) Idno::site()->events()->triggerEvent('diagnostics/report', [], $report);
    }

    public function version(): string
    {
        return Version::version() . '+' . Version::build();
    }
}
