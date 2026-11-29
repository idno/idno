<?php

namespace Idno\Pages\Search {

    class User extends \Idno\Common\Page
    {

        /// Template types that are not a page's HTML look, so cannot draw the rows
        const NOT_A_LOOK = ['json', 'jsonp', 'jsonfeed', 'rss', 'kml', 'activitypub', 'email', 'email-text'];

        public function getContent()
        {
            // The rows are HTML for the Users page that asked for them, so they are drawn in that
            // page's look (the theme's template type), and so are the action links in them, which
            // Actions::createLink() draws with the site's template: in the default look's templates
            // those links need jQuery, which the modern look does not load. The answer is JSON.
            $look = (string) \Idno\Core\Idno::site()->template()->getTemplateType();
            if ($look === '' || in_array($look, static::NOT_A_LOOK, true)) {
                $look = 'default';
            }
            \Idno\Core\Idno::site()->template()->setTemplateType('json');

            // The rows hold each member's email address and the administrator's controls
            $this->adminGatekeeper();

            $limit = $this->getInput('limit', 100);
            $offset = $this->getInput('offset', 0);
            $query = trim($this->getTextInput('query'));
            $sort = $this->getInput('sort', 'created');
            $order = $this->getInput('order', 'desc');
            $template = $this->getInput('template', 'forms/components/usersearch/user');

            // Sanitise
            if ($sort != 'created' && $sort != 'name') {
                throw new \RuntimeException(\Idno\Core\Idno::site()->language()->_("Invalid sort type %s", [$sort]));
            }

            if ($order != 'asc' && $order != 'desc') {
                throw new \RuntimeException(\Idno\Core\Idno::site()->language()->_("Invalid sort order %s", [$order]));
            }

            $search = [];
            if (!empty($query)) {
                //                $search['$or'][] = ['handle' => $query];
                //                $search['$or'][] = ['title' => $query];
                //                $search['$or'][] = ['email' => $query];
                if (filter_var($query, FILTER_VALIDATE_EMAIL)) {
                    $search['email'] = $query;  // Fudge email search within the limits of what we can do right now
                } else {
                    $search = \Idno\Core\Idno::site()->db()->createSearchArray($query);
                }
            }

            $users = \Idno\Entities\User::getFromX(["Idno\\Entities\\User", "Idno\\Entities\\RemoteUser"], $search, [], $limit, $offset);
            $count = \Idno\Entities\User::countFromX(["Idno\\Entities\\User", "Idno\\Entities\\RemoteUser"], $search);

            $results = [
                'count' => $count,
                'rendered' => ''
            ];

            \Idno\Core\Idno::site()->template()->setTemplateType($look);
            // The rows are put into a page that is already drawn, so the hidden form of each action
            // link must come back with them (see forms/link), whether or not the script that asked
            // sent X-Requested-With: the modern look's fetch() does not.
            $this->xhr = true;
            $t = new \Idno\Core\DefaultTemplate();
            $t->setTemplateType($look);
            if (!empty($users)) {
                foreach ($users as $user) {
                    $results['rendered'] .= $t->__(['user' => $user])->draw($template);
                }
            }

            global $template_postponed_link_actions;
            if (!empty($template_postponed_link_actions)) {
                $results['rendered'] .= $template_postponed_link_actions;
            }

            echo json_encode($results); exit;
        }

    }

}
