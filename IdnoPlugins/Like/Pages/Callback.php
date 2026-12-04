<?php

namespace IdnoPlugins\Like\Pages {

    use Idno\Common\Page;
    use IdnoPlugins\Like\Like;

    class Callback extends Page
    {

        /**
         * A value from a request or from another site, for a log line: control characters replaced and at most 200 bytes.
         */
        private static function forLog($value): string
        {
            return substr((string) preg_replace('/[\x00-\x1F\x7F]/', '?', (string) $value), 0, 200);
        }

        function getContent()
        {

            $this->gatekeeper();
            if ($url = $this->getInput('url')) {

                \Idno\Core\Idno::site()->logging()->debug('Attempting to pull title from ' . self::forLog($url));

                $like = new Like();
                $title = $like->getTitleFromURL($url);

                \Idno\Core\Idno::site()->logging()->debug('Title has been pulled: ' . self::forLog($title));

                if (strlen($title) > 128) {
                    $title = '';    // Don't return overlong titles
                }

                $t = \Idno\Core\Idno::site()->template();
                $t->setTemplateType('json');
                $t->__([
                    'title' => \Idno\Core\Idno::site()->language()->_('URL to page title callback'),
                    'body' => '',
                    'value' => trim($title)
                ])->drawPage();

            }

        }

    }

}

