<?php

namespace Idno\Pages\Account\Export {

    use Idno\Common\Page;
    use Idno\Core\Idno;
    use Idno\Core\Migration;

    class RSS extends Page
    {

        function postContent()
        {

            $this->gatekeeper();

            set_time_limit(0);

            $hide_private = true;
            if ($private = $this->getInput('allposts')) {
                $hide_private = false;
            }

            $f = Migration::getExportRSS($hide_private, Idno::site()->session()->currentUserUUID());

            if ($f) {
                $stats = fstat($f);

                header('Content-type: text/rss');
                header('Content-disposition: attachment; filename=user_export.rss');
                header('Content-Length: ' . $stats['size']);

                while ($content = fgets($f)) {
                    echo $content;
                }

                fclose($f);
            } else {
                Idno::site()->session()->addMessage(
                    Idno::site()->language()->_('There was a problem generating your export. Please try again later.'),
                    'alert-danger'
                );
                $this->forward(Idno::site()->config()->getDisplayURL() . 'account/export/');
            }
            exit;

        }

    }

}

