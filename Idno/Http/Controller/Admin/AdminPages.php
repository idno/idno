<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Portability\SettingsRedactor;
use Idno\Templating\TemplateTranslation;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The administration pages that tell the administrator about the site: what Idno is, what it runs on, how to begin, the statistics and the diagnostics.
 * The one implementation `AdminController` calls; each asks for an administrator before it runs, so nothing here checks who is asking.
 *
 * What the pages ask the site is the interface `SiteAdministration`, so the service is built and tested without the legacy application.
 */
final class AdminPages
{
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly SiteAdministration $site,
        private readonly TemplateTranslation $translation,
    )
    {
    }

    /** What Idno is, and which release this is. */
    public function about(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('About Idno'),
            'body' => $this->renderer->template('admin/about', []),
        ]);
    }

    /** The PHP extensions Idno needs and whether this server has them. */
    public function dependencies(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Dependencies'),
            'body' => $this->renderer->template('admin/dependencies', []),
        ]);
    }

    /** The page the person who installed the site lands on: the site is ready, and what to do next. It changes nothing. */
    public function welcome(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Your site is ready'),
            'body' => $this->renderer->template('admin/welcome', [
                'compose_url' => $this->site->firstComposeUrl(),
                'mail_is_set_up' => $this->site->mailIsSetUp(),
                'queue_is_on' => $this->site->queueIsAsynchronous(),
            ]),
        ]);
    }

    /**
     * The statistics: the page, or for a script's request (`X-Requested-With`) the JSON of the report. A report nothing answers to is a failure
     * (`\RuntimeException`, which the page's error handling reports and draws as the site's 500 page): it is reached only by naming one that is not there.
     */
    public function statistics(PageContext $page): Response
    {
        $report = $page->text('report');
        $statistics = $this->site->statistics($report);
        if ($statistics === []) {
            throw new \RuntimeException($this->translation->translate("Something went wrong, either no statistics were returned or it wasn't in the correct format."));
        }
        if ($page->isXhr()) {
            return new JsonResponse($statistics);
        }
        $tab = $page->text('tab');

        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Statistics'),
            'body' => $this->renderer->template('admin/statistics', [
                'statistics' => $statistics,
                'tab' => $tab !== '' ? $tab : ($report !== '' ? $report : null),
            ]),
        ]);
    }

    /**
     * The diagnostics: the page with the quick checks, or for a script's request the detailed report as plain text. The report holds the settings, the
     * session and the server's variables with every secret marked (`SettingsRedactor`, the export archive's rule), and is never a variable of a page,
     * which a JSON request prints. Neither is ever cached.
     */
    public function diagnostics(PageContext $page): Response
    {
        $page->setCaching(['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache']);
        $basics = $this->site->diagnosticsBasics();

        if (!$page->isXhr()) {
            return $this->renderer->page($page, [
                'title' => $this->translation->translate('Diagnostics'),
                'body' => $this->renderer->template('admin/diagnostics', ['basics' => $basics]),
            ]);
        }

        $report = 'Idno Diagnostics: Version ' . $this->site->version() . " \nDate: " . date('r') . "\n\n";
        $report .= "*** WARNING: This report contains sensitive information. Be careful about how you transmit it, and to whom. ***\n\n";
        $report .= "Basics:\n-------\n\n";
        if (($basics['status'] ?? null) !== 'Ok') {
            foreach ((array) ($basics['report'] ?? []) as $item => $details) {
                $report .= $item . ' : ' . ($details['status'] ?? '');
                if (($details['status'] ?? null) !== 'Ok') {
                    $report .= ' - ' . ($details['message'] ?? '') . "\n";
                }
                $report .= "\n";
            }
        } else {
            $report .= "Basic checks on installation discovered no problems.\n\n";
        }

        $configuration = $this->site->runningConfiguration();
        $shown = [
            'config' => SettingsRedactor::redact($configuration['config']),
            'ini_config' => SettingsRedactor::redact($configuration['ini_config']),
        ];
        $report .= "\nRunning config:\n---------------\n" . json_encode($shown, JSON_PRETTY_PRINT) . "\n\n";
        // Both dumps hold secrets (the database password among the server's variables, a session's own keys): the same rule marks them
        $report .= "\$_SESSION:\n----------\n" . json_encode(SettingsRedactor::redact($this->site->sessionData()), JSON_PRETTY_PRINT) . "\n\n";
        $report .= "\$_SERVER:\n---------\n" . json_encode(SettingsRedactor::redact($page->request()->server->all()), JSON_PRETTY_PRINT) . "\n\n";

        // Plugins and subsystems add their own data to the report
        return new Response($this->site->filterDiagnosticsReport($report), 200, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
