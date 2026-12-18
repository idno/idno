<?php

declare(strict_types=1);

namespace Idno\Translation;

/**
 * A locale as the language tag a page's `lang` attribute holds (BCP 47): `sw_KE` is `sw-KE`, `zh_CN` is `zh-CN`, `qaa` is `qaa`. A value
 * that is no locale is `en`, so that nothing a request supplied is ever printed as a language.
 */
final class LocaleTag
{
    /**
     * The language tag for a locale, for example `LocaleTag::bcp47('sw_KE')` is `sw-KE`. Anything that is not a locale gives `en`.
     */
    public static function bcp47(string $locale): string
    {
        $normal = LocaleNegotiator::normalise($locale, '');

        return $normal === '' ? 'en' : str_replace('_', '-', $normal);
    }
}
