<?php

declare(strict_types=1);

namespace IdnoPlugins\HomepageTypes\Service;

/**
 * What the administrator's form sends, as the choice that is stored.
 */
final class HomepageChoice
{
    /**
     * The content types that were switched on, in the order the form sent them. Only a content type the site has is kept, each once. A field
     * that is not a list, or that names none of the site's content types, is no choice: the result is an empty list, and the home page lists
     * every type.
     *
     * @param  mixed        $posted the field as the form sent it
     * @param  list<string> $known  the category slugs of the content types the site has
     * @return list<string> The category slugs that were chosen, each once; empty when there is no valid choice
     */
    public static function kept(mixed $posted, array $known): array
    {
        $kept = [];
        if (!is_array($posted)) {
            return $kept;
        }
        foreach ($posted as $name) {
            if (is_string($name) && in_array($name, $known, true) && !in_array($name, $kept, true)) {
                $kept[] = $name;
            }
        }

        return $kept;
    }
}
