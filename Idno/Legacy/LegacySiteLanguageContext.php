<?php

declare(strict_types=1);

namespace Idno\Legacy;

use Idno\Config\SiteSettings;
use Idno\Core\Idno;
use Idno\Queue\SiteLanguageContext;

/**
 * Runs a queued event in the site's language, over the legacy language service: the work runs in the site's language (`Language::inLocale()`, which puts the
 * language of the process back in a `finally`). A worker lives long, and the settings it read when it started are not what an administrator has
 * saved since, so the language is read again from the stored settings for each event (a language that the configuration file or the environment
 * sets is the one in memory: it wins over what is stored, as it does for pages). The setting in memory is brought up to date too, so that the mail
 * the event sends is in the language the event is.
 */
final class LegacySiteLanguageContext implements SiteLanguageContext
{
    /**
     * Builds the context over the site's settings.
     *
     * @param SiteSettings $settings the site's settings, where the `language` is read and brought up to date
     */
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /**
     * Runs the work in the site's language, after reading the language from the stored settings again, and returns what the work returns.
     */
    public function run(\Closure $work): mixed
    {
        $language = $this->settings->get('language');
        if (!$this->settings->isOverridden('language')) {
            $stored = Idno::site()->db()->getAnyRecord('config');
            $language = is_array($stored) ? ($stored['language'] ?? null) : null;
            if ($language !== $this->settings->get('language')) {
                $this->settings->set('language', $language);
            }
        }

        return Idno::site()->language()->inLocale(is_string($language) ? $language : '', $work);
    }
}
