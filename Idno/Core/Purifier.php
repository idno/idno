<?php

namespace Idno\Core {

    /**
     * Cleans HTML that a person or another site supplied, so it can be printed in a page without
     * running scripts or breaking the layout. It wraps HTML Purifier.
     *
     * It listens for two events: `text/filter` (full cleaning, which keeps inline styles and allows
     * iframes from a short list of embed hosts: YouTube, Vimeo, SoundCloud and a few others, plus
     * any the site adds in the `allowedIframes` setting) and `text/filter/basic` (the same, with
     * inline styles removed). Call purify() directly when you have the HTML in hand.
     */
    class Purifier extends \Idno\Common\Component
    {

        protected $purifier;

        /**
         * Builds the purifier for full cleaning: iframes are allowed only from the embed hosts in the
         * built-in list and the site's `allowedIframes` setting.
         */
        function init()
        {
            $allowedIframes = [
                'www.youtube-nocookie.com/embed/',
                'www.youtube.com/embed/',
                'player.vimeo.com/video/',
                'embed.radiopublic.com/e',
                'w.soundcloud.com/player/',
                'maps.google.com/',
                'archive.org/embed',
                'cdn.knightlab.com'
            ];

            if (!empty(Idno::site()->config()->allowedIframes) && is_array(Idno::site()->config()->allowedIframes)) {
                $allowedIframes = array_merge($allowedIframes, Idno::site()->config()->allowedIframes);
            }

            $config = \HTMLPurifier_Config::createDefault();
            $this->useCacheDirectory($config);
            $config->set('HTML.SafeIframe', true);
            $config->set('URI.SafeIframeRegexp', '%^https?://('.implode('|', $allowedIframes).')%');
            $this->purifier = new \HTMLPurifier($config);
        }

        /**
         * Keeps HTMLPurifier's serialised definitions in the kernel's cache directory (never in the uploads)
         *
         * @param \HTMLPurifier_Config $config The configuration to point at the cache directory
         */
        private function useCacheDirectory(\HTMLPurifier_Config $config)
        {
            $directory = \Idno\Core\Idno::container()->get('kernel')->getCacheDir() . '/htmlpurifier';
            if (!is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }
            if (is_dir($directory) && is_writable($directory)) {
                $config->set('Cache.SerializerPath', $directory);
            } else {
                // Without a directory to write to, definitions are built again for each request
                $config->set('Cache.DefinitionImpl', null);
            }
        }

        /**
         * Hooks purify() to `text/filter` and `text/filter/basic`. Each listener replaces the event's
         * response text with the cleaned text.
         */
        function registerEventHooks()
        {
            \Idno\Core\Idno::site()->events()->addListener(
                'text/filter', function (\Idno\Core\Event $event) {
                    $text = $event->response();
                    $text = $this->purify($text);
                    $event->setResponse($text);
                }
            );
            \Idno\Core\Idno::site()->events()->addListener(
                'text/filter/basic', function (\Idno\Core\Event $event) {
                    $text = $event->response();
                    $text = $this->purify($text, true);
                    $event->setResponse($text);
                }
            );
        }

        /**
         * Cleans HTML: removes scripts, event handler attributes, unsafe addresses and anything else
         * the purifier does not allow, and closes unbalanced tags.
         *
         * @param  string $html       The HTML to clean
         * @param  bool   $basic_html True to also strip inline styles and similar attributes. Defaults to false.
         * @return string Purified HTML
         */
        function purify($html, $basic_html = false)
        {
            if ($basic_html) {
                $config = \HTMLPurifier_Config::createDefault();

                $this->useCacheDirectory($config);
                $config->set('CSS.AllowedProperties', []);
                $config->set('HTML.TidyRemove', 'br@clear');
                $purifier = new \HTMLPurifier($config);
            } else {
                $purifier = $this->purifier;
            }

            return $purifier->purify($html);
        }
    }

}

