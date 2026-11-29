<?php

    /**
     * Site administration
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    class Admin extends \Idno\Common\Component
    {

        /**
         * The jobs of the archive export and the imports, run by the queue's worker (or after the response, by
         * the page) as the administrator who asked: see Idno\Portability\PortabilityJobs.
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
         * Retrieve users by admins.
         *
         * @param  type $limit
         * @param  type $offset
         * @return type
         */
        static function getAdmins($limit = 10, $offset = 0)
        {
            return \Idno\Entities\User::get(['admin' => true], [], $limit, $offset);
        }

    }

}

