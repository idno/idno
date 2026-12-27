<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Config\SiteSettings;
use Idno\Core\UrlValidator;
use Idno\Http\Controller\Admin\DiagnosticsChecks;
use Idno\Http\Controller\Admin\ReleaseCheck;
use Idno\Http\Controller\Admin\SiteAdministration;
use Idno\Http\Controller\Admin\SiteSettingsForm;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Portability\SettingsRedactor;
use Idno\Templating\TemplateTranslation;
use Idno\Translation\LocaleNegotiator;
use Idno\Translation\LocaleTag;
use Idno\Translation\SiteLanguage;
use Idno\Translation\SiteLanguages;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administration pages under `/admin/` that tell the administrator about the site (what Idno is, what it runs on, how to begin, the statistics and
 * the diagnostics) and the one that saves its settings (the site settings, by POST). The class asks for an administrator, and a save for the form token,
 * before an action runs, so nothing here checks who is asking (a browser session: a signed API request is never one; an action that asks for more says so
 * itself). Each is a settings page, so its Markdown form is a title and one line and a JSONP request is answered as HTML. A page that reads and a page
 * that saves are two actions on one address, the one that reads declared first.
 *
 * The site language field offers what the project ships (`SiteLanguages`) and is saved only as one of those, or empty for "each visitor's own language"; a
 * language the site's configuration file or the environment sets is shown, and is not changed by the form.
 *
 * The save reads only the fields of its form, each as text, and sends the administrator back to the site's CONFIGURED address, whatever the request
 * said: the site's address, path and host are never a setting a form changes. The settings are stored by one call, which writes the whole settings
 * document as this request loaded it.
 *
 * What the pages ask the site is the interface `SiteAdministration`, so the controller is built and tested without the legacy application.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class AdminController
{
    /** The most posts a page may be set to list: a page that lists more is a denial of service on the home page. */
    public const MAX_ITEMS_PER_PAGE = 100;

    /** Takes the services the administration pages draw with and ask the site: its settings, diagnostics, release check, addresses and languages. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly SiteAdministration $site,
        private readonly DiagnosticsChecks $checks,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
        private readonly ReleaseCheck $release,
        private readonly SiteSettings $settings,
        private readonly SiteLanguages $languages,
    )
    {
    }

    /** The site settings form. */
    #[Route('/{lead}admin{slash}', name: 'idno_admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Home', settingsPage: true)]
    public function home(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Administration'),
            'body' => $this->renderer->templateOnACopy('admin/home', ['hub_refused' => $this->hubIsRefused(), 'hub_stored' => $this->site->storedHub()] + $this->languageField()),
        ]);
    }

    /**
     * What the language field of the form draws: `languages` (each offered language: `locale`, its own `name` and its BCP 47 `tag`), `language` (the one
     * chosen: the stored one, or the one the configuration sets, else empty for "each visitor's own language"), `language_fixed` (the configuration sets it),
     * `language_unreviewed` (the names of the languages whose translation nobody has checked, joined as the page's language joins a list; empty when none)
     * and `language_dates_missing` (this server cannot write dates in other languages).
     *
     * @return array<string, mixed> The variables the language field's template reads, by the names above
     */
    private function languageField(): array
    {
        $choices = [];
        $unreviewed = '';
        foreach ($this->languages->offered() as $language) {
            $choices[] = ['locale' => $language->locale, 'name' => $language->name, 'tag' => LocaleTag::bcp47($language->locale)];
            if (!$language->reviewed) {
                $unreviewed = $unreviewed === '' ? $language->name : $this->translation->translate('%1$s, %2$s', [$unreviewed, $language->name]);
            }
        }
        $value = $this->settings->get('language');
        $chosen = is_string($value) ? $value : '';
        if ($chosen !== '' && !in_array($chosen, array_column($choices, 'locale'), true)) {
            // a language the project does not ship that the site is set to (a plugin's catalogue, or a regional form such as en_GB): shown as it is
            // set, so that saving the form keeps it
            if (self::isWellFormedLocale($chosen)) {
                $choices[] = ['locale' => $chosen, 'name' => $chosen, 'tag' => LocaleTag::bcp47($chosen)];
            } else {
                $chosen = '';
            }
        }

        return [
            'languages' => $choices,
            'language' => $chosen,
            'language_fixed' => $this->settings->isOverridden('language'),
            'language_unreviewed' => $unreviewed,
            'language_dates_missing' => !$this->site->isExtensionLoaded('intl'),
        ];
    }

    /** Whether the text is a locale as it is written when it is clean (`en_GB`), so that a value with a suffix the negotiator would strip (`en_GB@x`) is not one. */
    private static function isWellFormedLocale(string $locale): bool
    {
        return $locale !== '' && LocaleNegotiator::normalise($locale, '') === $locale;
    }

    /** Whether the stored hub is one the site does not use (it is no plain web address: it was stored before the form checked it). */
    private function hubIsRefused(): bool
    {
        $stored = trim($this->site->storedHub());

        return $stored !== '' && UrlValidator::hubUrl($this->site->storedHub()) === '';
    }

    /**
     * Saves the site settings and returns to the form. Only what the form sends changes: a name or summary left empty keeps what the site has, a box that
     * is not ticked turns its setting off, a hub that is not a plain web address and a number of items outside 1 to 100 are refused with a message and the stored
     * value stays. The site is made private only where the site may be
     * (a setting that is already on can stay on or be turned off, never be turned on); a site that is private and may not be made so is not opened by a
     * save that leaves the box ticked.
     */
    #[Route('/{lead}admin{slash}', name: 'idno_admin_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Home', settingsPage: true, methods: ['POST'])]
    public function saveHome(PageContext $page): Response
    {
        $form = SiteSettingsForm::fromContext($page);
        $private = $form->walledGarden && ($this->site->canMakeSitePrivate() || $this->site->isSitePrivate());

        $settings = [];
        $refused = false;
        if ($form->title !== '') {
            $settings['title'] = $form->title;
        }
        $settings['homepagetitle'] = trim($form->homepageTitle);
        if ($form->description !== '') {
            $settings['description'] = $form->description;
        }
        $hub = trim($form->hub);
        if ($hub === '' || UrlValidator::hubUrl($hub) !== '') {
            $settings['hub'] = $hub;
        } else {
            $refused = true;
            $this->messages->addError($this->translation->translate('The WebSub hub must be a web address that starts with http:// or https://, and was not saved.'));
        }
        if ($form->itemsPerPage !== '') {
            if (preg_match('/\A[0-9]{1,3}\z/', $form->itemsPerPage) === 1 && (int) $form->itemsPerPage >= 1 && (int) $form->itemsPerPage <= self::MAX_ITEMS_PER_PAGE) {
                $settings['items_per_page'] = (int) $form->itemsPerPage;
            } else {
                $refused = true;
                $this->messages->addError($this->translation->translate('Items per page must be a number from 1 to 100, and was not saved.'));
            }
        }
        if (!$this->settings->isOverridden('language')) {
            $current = $this->settings->get('language');
            $accepted = array_map(static fn (SiteLanguage $language): string => $language->locale, $this->languages->offered());
            if (is_string($current) && self::isWellFormedLocale($current)) {
                $accepted[] = $current; // the language the site is set to now is kept, whether or not the form offers it; no other is accepted
            }
            if ($form->languageIsNotText || ($form->language !== null && $form->language !== '' && !in_array($form->language, $accepted, true))) {
                $refused = true;
                $this->messages->addError($this->translation->translate('Choose a language from the list.'));
            } elseif ($form->language !== null) {
                $settings['language'] = $form->language;
            }
        }
        $settings['open_registration'] = $form->openRegistration;
        $settings['walled_garden'] = $private;
        $settings['show_privacy'] = $form->showPrivacy;
        $settings['indieweb_citation'] = $form->indiewebCitation;
        $settings['indieweb_reference'] = $form->indiewebReference;
        $settings['user_avatar_favicons'] = $form->userAvatarFavicons;
        $settings['share_backup_url'] = $form->shareBackupUrl;
        $settings['single_user'] = $form->singleUser;

        if (!$this->site->saveSiteSettings($settings)) {
            $this->messages->addError($this->translation->translate('Your settings could not be saved.'));
        } elseif (!$refused) {
            $this->messages->add($this->translation->translate('The site settings were saved.'));
        }

        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/');
    }

    /** What Idno is, and which release this is. */
    #[Route('/{lead}admin/about{slash}', name: 'idno_admin_about', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\About', settingsPage: true)]
    public function about(PageContext $page): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('About Idno'),
            'body' => $this->renderer->template('admin/about', []),
        ]);
    }

    /**
     * Whether a newer Idno exists, as JSON for the script of the About page and the admin home, which ask after the page has drawn (the lookup, kept for
     * twelve hours, is never part of drawing a page). `latest` and `newer` are null when it could not be found out. Never cached by anything but the site's
     * own pool.
     */
    #[Route('/{lead}admin/version{slash}', name: 'idno_admin_version', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Version', settingsPage: true)]
    public function version(PageContext $page): Response
    {
        $page->setCaching(['Cache-Control' => 'private, no-store']);
        // the answer reads nothing of the session, and the lookup can take seconds: another request of the administrator must not wait for it
        $this->site->releaseSession();

        return new JsonResponse($this->release->answer($this->site->installedVersion(), $this->site->build()), 200, ['X-Content-Type-Options' => 'nosniff']);
    }

    /** The page the person who installed the site lands on: the site is ready, and what to do next. It changes nothing. */
    #[Route('/{lead}admin/welcome{slash}', name: 'idno_admin_welcome', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Welcome', settingsPage: true)]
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
     * The statistics: the page, or for a script's request (`X-Requested-With`) the JSON of the report. A report nothing answers to (a name that is no
     * report, only ever typed or linked) is the site's 404 page: it is no failure of the site, so nothing is logged or mailed.
     */
    #[Route('/{lead}admin/statistics{slash}', name: 'idno_admin_statistics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Statistics', settingsPage: true)]
    public function statistics(PageContext $page): Response
    {
        $report = $page->text('report');
        $statistics = $this->site->statistics($report);
        if ($statistics === []) {
            return $this->renderer->notFound($page);
        }
        if ($page->isXhr()) {
            return new JsonResponse($statistics, 200, ['X-Content-Type-Options' => 'nosniff']);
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
    #[Route('/{lead}admin/diagnostics{slash}', name: 'idno_admin_diagnostics', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Diagnostics', settingsPage: true)]
    public function diagnostics(PageContext $page): Response
    {
        $page->setCaching(['Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0', 'Pragma' => 'no-cache']);
        // The plain-text report (the XHR answer) is pasted to whoever helps with the site: it is in English, the page is in the site's language
        $basics = $this->checks->basics($page->isXhr());
        $requirements = $this->checks->requirements();

        if (!$page->isXhr()) {
            return $this->renderer->page($page, [
                'title' => $this->translation->translate('Diagnostics'),
                'body' => $this->renderer->template('admin/diagnostics', ['basics' => $basics, 'requirements' => $requirements]),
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

        $report .= "Requirements:\n-------------\n\n";
        $php = $requirements['php'];
        $report .= 'PHP ' . $php['required'] . ' or later : ' . ($php['met'] ? 'Ok' : 'missing') . ' (' . $php['installed'] . " installed)\n";
        foreach ($requirements['extensions'] as $extension) {
            $report .= 'PHP extension ' . $extension['name'] . ' : ' . ($extension['loaded'] ? 'Ok' : 'missing') . "\n";
        }
        $report .= "\n";

        $configuration = $this->site->configurationForDiagnosticsReport();
        $session = $this->site->sessionForDiagnosticsReport();
        $server = $page->request()->server->all();
        $shown = [
            'config' => SettingsRedactor::redact($configuration['config']),
            'ini_config' => SettingsRedactor::redact($configuration['ini_config']),
        ];
        $report .= "\nRunning config:\n---------------\n" . json_encode($shown, JSON_PRETTY_PRINT) . "\n\n";
        // Both dumps hold secrets (the database password among the server's variables, a session's own keys): the same rule marks them
        $report .= "\$_SESSION:\n----------\n" . json_encode(SettingsRedactor::redact($session), JSON_PRETTY_PRINT) . "\n\n";
        $report .= "\$_SERVER:\n---------\n" . json_encode(SettingsRedactor::redact($server), JSON_PRETTY_PRINT) . "\n\n";

        // Plugins and subsystems add their own data to the report, and what they add is no more trusted than the rest: a plugin that reads the configuration may print a secret, so every value the report knows to
        // be one is taken out of the text as it is finished
        $secrets = array_merge(SettingsRedactor::secretValues([$configuration['config'], $configuration['ini_config'], $session, $server]), [$this->site->sessionIdForDiagnosticsReport()]);

        return new Response(SettingsRedactor::withoutValues($this->site->filterDiagnosticsReport($report), $secrets), 200, ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff']);
    }
}
