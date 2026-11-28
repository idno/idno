<?php

namespace IdnoPlugins\HomepageTypes\Pages {

    use Idno\Common\ContentType;

    /**
     * The administrator's page for choosing which content types the home page lists.
     */
    class Admin extends \Idno\Common\Page
    {
        function getContent()
        {
            $this->adminGatekeeper(); // Admins only

            $types   = array_values(array_filter((array)ContentType::getRegistered(), static fn($type) => $type instanceof ContentType));
            $chosen  = \IdnoPlugins\HomepageTypes\Main::chosenClasses(\Idno\Core\Idno::site()->config()->default_feed_content);
            $listed  = $chosen !== [] ? $chosen : array_map(static fn($type) => $type->getEntityClass(), $types);
            $t       = \Idno\Core\Idno::site()->template();
            // the form's variables go to the body's own draw, on a copy of the page's template: they are no variable of the page, which a JSON request prints
            $body    = $t->withVars(array_merge($t->vars, ['content_types' => $types, 'default_content_types' => $listed]))->draw('homepagetypes/admin');
            $t->__([
                'body'  => $body,
                'title' => \Idno\Core\Idno::site()->language()->_('Homepage content'),
            ])->drawPage();
        }

        /**
         * Stores the content types that were switched on, in the order the form sent them. Only a content type the site has is kept, each once; a
         * field that is not a list, or that names none, is no choice, and the home page lists every type.
         */
        function postContent()
        {
            $this->adminGatekeeper(); // Admins only

            $posted = $this->getInput('default_feed_content');
            $kept   = [];
            if (is_array($posted)) {
                $known = ContentType::getRegisteredCategorySlugs();
                foreach ($posted as $name) {
                    if (is_string($name) && in_array($name, $known, true) && !in_array($name, $kept, true)) {
                        $kept[] = $name;
                    }
                }
            }
            \Idno\Core\Idno::site()->config()->default_feed_content = $kept === [] ? false : $kept;
            if (\Idno\Core\Idno::site()->config()->save()) {
                \Idno\Core\Idno::site()->session()->addMessage(\Idno\Core\Idno::site()->language()->_('The default homepage content types were saved.'));
            }
            $this->forward(\Idno\Core\Idno::site()->config()->getDisplayURL() . 'admin/homepage/');
        }

    }

}
