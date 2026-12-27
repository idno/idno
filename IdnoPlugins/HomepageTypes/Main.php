<?php

namespace IdnoPlugins\HomepageTypes {

    use Idno\Common\ContentType;
    use Idno\Core\Event;

    /**
     * Lets an administrator choose which content types the home page lists. The choice is the stored setting `default_feed_content`: a list of
     * category title slugs (`statusupdates`, `photos`). Core lists every content type unless a listener of `homepage/types` narrows the list.
     */
    class Main extends \Idno\Common\Plugin
    {
        /**
         * Adds the plugin to the admin menu (its admin page is its controller's route).
         */
        function registerPages()
        {
            \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'homepagetypes/admin/menu');
        }

        /**
         * Answers the `homepage/types` event with the content types the administrator chose. With no choice the event is left alone, and the home page lists every type.
         */
        function registerEventHooks()
        {
            \Idno\Core\Idno::site()->events()->addListener('homepage/types', function (Event $event) {
                $chosen = self::chosenClasses(\Idno\Core\Idno::site()->config()->default_feed_content);
                if ($chosen !== []) {
                    $event->setResponse($chosen);
                }
            });
        }

        /**
         * Loads the plugin's translations from its `languages/` folder.
         */
        function registerTranslations()
        {
            \Idno\Core\Idno::site()->language()->register(
                new \Idno\Core\GetTextTranslation(
                    'homepagetypes', dirname(__FILE__) . '/languages/'
                )
            );
        }

        /**
         * The icon next to the plugin in the admin sidebar (a Lucide icon name).
         *
         * @return string The Lucide icon name
         */
        function getAdminIcon()
        {
            return 'home';
        }

        /**
         * The content type classes a stored choice names, in the order it names them. A name that is no content type's slug, and a stored value
         * that is not a list, are left out; nothing left means no choice. A slug saved from a page in another language (before addresses were English) still names its
         * type, and is stored as the English slug the next time the form is saved.
         *
         * @param  mixed $stored the stored choice: a list of content type slugs, or anything else for no choice
         * @return array<int, string> The content type class names the stored slugs name, without repeats; empty for no choice
         */
        static function chosenClasses($stored): array
        {
            $classes = [];
            if (is_array($stored)) {
                foreach ($stored as $name) {
                    foreach (is_string($name) ? ContentType::categoryTitleToClasses($name) : [] as $class) {
                        if (!in_array($class, $classes, true)) {
                            $classes[] = $class;
                        }
                    }
                }
            }

            return $classes;
        }
    }

}
