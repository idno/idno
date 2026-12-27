<?php

    /**
     * What anything stored as a record of the site has to offer: it can be turned into JSON (jsonSerialize()), be
     * read and written like an array (`$entity['title']`), and be written as an RSS item (rssSerialise()).
     *
     * Idno\Common\Entity implements it, so extend that rather than implementing this directly.
     *
     * @package    idno
     * @subpackage core
     */

namespace Idno\Common {

    /**
     * The contract of a stored record of the site: JSON output, array-style access to its fields and an RSS item.
     */
    interface EntityInterface extends \JsonSerializable, \ArrayAccess, RSSSerialisable
    {

    }

}

