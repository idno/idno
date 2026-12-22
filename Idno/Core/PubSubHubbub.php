<?php

/**
 * The earlier name of \Idno\Core\WebSub (the protocol was called PubSubHubbub before it was
 * standardized), kept so that code which names the class as it was called before still loads it.
 * The alias itself is declared beside the WebSub class.
 *
 * @deprecated Use \Idno\Core\WebSub.
 */

class_exists('Idno\\Core\\WebSub');
