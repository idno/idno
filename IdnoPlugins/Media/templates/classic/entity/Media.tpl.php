<?php

    $player_id = rand(0, 9999);

$currentPage = \Idno\Core\Idno::site()->currentPage();
if (!empty($currentPage) && \Idno\Core\Idno::site()->currentPage()->isPermalinkFor($vars['object'])) {
    $rel = 'rel="in-reply-to"';
} else {
    $rel = '';
}
    $tags = "";
if (!empty($vars['object']->tags)) {
    $tags = $this->__(['tags' => $vars['object']->tags])->draw('forms/output/tags');
}
if (empty($vars['feed_view'])) {
    ?>
        <div class="audio-play-wrapper"><a href="#" id="player<?php echo $player_id?>" class="audio-play-button"><i class="fa fa-play"></i></a></div>
        <h2 class="p-name">
             <a href="<?php echo $vars['object']->getDisplayURL(); ?>"><?php echo htmlentities(strip_tags($vars['object']->getTitle()), ENT_QUOTES, 'UTF-8'); ?></a>
        </h2>
    <?php
}
if (empty($vars['feed_view'])) {

    if ($attachments = $vars['object']->getAttachments()) {

        if (substr($vars['object']->media_type, 0, 5) == 'video') {
            // Video
            ?>
                <p style="text-align: center">
                    <video class="u-video known-media-element" controls preload="none" style="width: 100%">
                    <?php
                    foreach ($attachments as $attachment) {
                        $mainsrc = $attachment['url'];

                        ?>
                            <source src="<?php echo $mainsrc ?>" type="<?php echo $attachment['mime-type']; ?>">
                            <?php
                    }
                    ?>
                            
                        <?php echo \Idno\Core\Idno::site()->language()->_('Sorry, your browser does not support the video tag.'); ?>
                    </video>
                </p>
                <?php
        } else {
            // Audio
            foreach ($attachments as $attachment) {
                $mainsrc = $attachment['url'];

                ?>
                    <div id="waveform<?php echo $player_id?>" class="waveform-player"></div>
                    <?php
            }
        }
    }
}
?>
<div class="e-content">
<?php echo $this->autop($this->parseHashtags($this->parseURLs($vars['object']->body, $rel))) . $tags; ?>
</div>

