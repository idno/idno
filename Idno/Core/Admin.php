<?php

    /**
     * Site administration
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * The site administration component: registers the `/admin/` routes and the queue listeners that run the
     * archive export and the imports in the background.
     *
     * Administration pages give an administrator the site's settings, plugins, themes, email, users, export
     * and import, and diagnostics. The pages check for an administrator themselves.
     */
    class Admin extends \Idno\Common\Component
    {

        /**
         * Listens for the archive export and import events and runs each job as the administrator who asked.
         *
         * The queue's worker (or the page, after it has sent its response) triggers these events. The event's
         * data names the user (`user`) and, for an import, the uploaded `file` and its `type`. The listener
         * sets the job's result as the event's response. See Idno\Portability\PortabilityJobs.
         */
        function registerEventHooks()
        {
            \Idno\Core\Idno::site()->events()->addListener(
                \Idno\Portability\PortabilityJobs::EXPORT_EVENT, function (\Idno\Core\Event $event) {
                    $data = $event->data();
                    $event->setResponse(Idno::container()->get(\Idno\Portability\PortabilityJobs::class)->runExport((string)($data['user'] ?? '')));
                }
            );
            \Idno\Core\Idno::site()->events()->addListener(
                \Idno\Portability\PortabilityJobs::IMPORT_EVENT, function (\Idno\Core\Event $event) {
                    $data = $event->data();
                    $event->setResponse(Idno::container()->get(\Idno\Portability\PortabilityJobs::class)->runImport((string)($data['user'] ?? ''), (string)($data['file'] ?? ''), (string)($data['type'] ?? '')));
                }
            );
        }

        /**
         * Adds the `/admin/` routes (settings, plugins, themes, email, users, export, import, diagnostics,
         * statistics, legacy tables, welcome and version) and gives them the settings page shell.
         */
        function registerPages()
        {
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/plugins/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/themes/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/email/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/emailtest/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/about/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/users/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/export/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/export/generate/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/export/rss/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/export/wxr/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/import/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/diagnostics/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/statistics/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/legacytables/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/welcome/?', \Idno\Legacy\ControllerRoute::class);
            \Idno\Core\Idno::site()->routes()->addRoute('/admin/version/?', \Idno\Legacy\ControllerRoute::class);

            // Override the page shell
            \Idno\Core\Idno::site()->template()->addUrlShellOverride('admin', 'settings-shell');
        }

        /**
         * Retrieves the site's administrators.
         *
         * @param  int $limit  How many users to return at most.
         * @param  int $offset How many to skip, for paging.
         * @return \Idno\Entities\User[] The users whose `admin` flag is set, or an empty array when there are none.
         */
        static function getAdmins($limit = 10, $offset = 0)
        {
            return \Idno\Entities\User::get(['admin' => true], [], $limit, $offset);
        }

    }

}

