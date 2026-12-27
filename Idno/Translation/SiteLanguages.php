<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * The languages Idno ships and offers a site: English, and each of `LOCALES` whose core catalogue is in the project.
 */
final class SiteLanguages
{
    /** @var array<string, string> locale => the language's name in that language */
    public const LOCALES = [
        'sw_KE' => 'Kiswahili',
        'es_ES' => 'Español',
        'fr_FR' => 'Français',
        'de_DE' => 'Deutsch',
        'nl_NL' => 'Nederlands',
        'ja_JP' => '日本語',
        'ko_KR' => '한국어',
        'ms_MY' => 'Bahasa Melayu',
        'zh_CN' => '简体中文',
    ];

    /**
     * @param string $projectDir the project's root, whose `languages/` folder holds the catalogues
     */
    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * English first, then the shipped languages whose core catalogue exists; a language is reviewed when its catalogue's header says so.
     *
     * @return list<SiteLanguage> English, then each language with a core catalogue, each marked reviewed or not
     */
    public function offered(): array
    {
        $languages = [new SiteLanguage('en_US', 'English', true)];
        $loader = new CatalogueLoader();
        $directory = rtrim($this->projectDir, '/') . '/languages';
        foreach (self::LOCALES as $locale => $name) {
            if (is_file($directory . '/' . $locale . '/LC_MESSAGES/idno.po')) {
                $languages[] = new SiteLanguage($locale, $name, $loader->reviewState($directory, 'idno', $locale) === CatalogueMerge::REVIEW_REVIEWED);
            }
        }

        return $languages;
    }
}
