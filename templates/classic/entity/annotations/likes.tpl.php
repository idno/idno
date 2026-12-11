<?php

if (!empty($vars['annotations']) && is_array($vars['annotations'])) {
    uasort(
        $vars['annotations'], function ($a, $b) {
            return ($a['time'] < $b['time']) ? -1 : 1;
        }
    );
    foreach($vars['annotations'] as $locallink => $annotation) {

        // The addresses come from whoever sent the annotation: only http and https ones are printed
        $permalink = \Idno\Core\UrlValidator::httpUrl($annotation['permalink'] ? $annotation['permalink'] : $locallink);
        $owner_url = \Idno\Core\UrlValidator::httpUrl($annotation['owner_url']);

        str_replace('~', '.', $permalink);    // This is temporarily here to clean up some issues with a previous PR
                                            // TODO: remove this

        ?>
            <div class="idno-annotation row">
                <div class="idno-annotation-image col-md-1 hidden-sm">
                    <p>
                        <?php echo $this->__(['annotation' => $annotation])->draw('entity/annotations/image'); ?>
                    </p>
                </div>
                <div class="idno-annotation-content col-md-6">
                    <p>
                        <?php echo \Idno\Core\Idno::site()->language()->_('%s liked this post', [($owner_url !== '' ? '<a href="' . htmlspecialchars($owner_url) . '" rel="nofollow">' : '') . htmlentities($annotation['owner_name'], ENT_QUOTES, 'UTF-8') . ($owner_url !== '' ? '</a>' : '')]); ?>
                    </p>
                    <p><small><?php
                        // translators: %1$s is a link showing a date, %2$s a link showing the name of the website the post is on: "Jan 5, 2026 on example.org"
                        echo \Idno\Core\Idno::site()->language()->_('%1$s on %2$s', [
                            '<a href="' . htmlspecialchars($permalink) . '" rel="nofollow">' . htmlspecialchars(\Idno\Core\Idno::site()->language()->localDate($annotation['time'], 'M d Y')) . '</a>',
                            '<a href="' . htmlspecialchars($permalink) . '" rel="nofollow">' . htmlspecialchars((string) parse_url($permalink, PHP_URL_HOST)) . '</a>',
                        ]);
                    ?></small></p>
                </div>
            <?php
            $this->annotation_permalink = $locallink;

            if ($vars['object']->canEditAnnotation($locallink)) {
                echo $this->draw('content/annotation/edit');
            }
            ?>
            </div>
        <?php

    }
}
