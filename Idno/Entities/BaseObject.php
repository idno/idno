<?php

    /**
     * The base class of the records the site stores that are not members: posts, files, queued events and the like.
     * It adds nothing to Idno\Common\Entity, but gives such classes a common parent, which is also the default entity
     * class of a content type.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Entities {

    /**
     * The common parent of the site's stored records that are not members; the default entity class of a content type.
     */
    abstract class BaseObject extends \Idno\Common\Entity
    {
    }

}

