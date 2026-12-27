<?php

    /**
     * WebFinger (`/.well-known/webfinger`), which other servers query to find an account on this site, for example when a Fediverse user looks up
     * `@name@example.com`. The answers come from `Idno\Http\Controller\WebfingerController`; this component has nothing of its own to set up.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Core {

    /**
     * The WebFinger component: it registers nothing, the answers come from the WebFinger controller.
     */
    class Webfinger extends \Idno\Common\Component
    {

        /**
         * Nothing to set up. WebFinger has no state of its own.
         */
        function init()
        {
        }

    }

}

