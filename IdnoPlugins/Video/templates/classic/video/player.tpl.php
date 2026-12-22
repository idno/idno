<?php

    /*
     * The video of a post for a feed, JSON, Markdown or ActivityPub: a link to the video on its own service, and nothing else. A player is a web page's:
     * what another server or a feed reader is given is the address, printed only when it is an http or https one.
     */

    $object = $vars['object'];
    /* @var \IdnoPlugins\Video\Video $object */

    $video = $object->getVideo();
    $address = $object->getVideoAddress();
    $lang = \Idno\Core\Idno::site()->language();

if ($address !== '') {
    if ($video && $video->isOpen()) {
        $label = $lang->_('Watch on %s', [$video->getHost()]);
    } else {
        $label = $video ? $lang->_('Watch on %s', [$video->getProviderName()]) : $lang->_('Watch the video');
    }
    ?>
    <p class="idno-video-link"><a href="<?php echo htmlspecialchars($address) ?>" class="u-video" rel="noopener"><?php echo htmlspecialchars($label) ?></a></p>
    <?php
}
