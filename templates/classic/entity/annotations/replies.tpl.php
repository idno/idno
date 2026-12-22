<?php

if (!empty($vars['annotations']) && is_array($vars['annotations'])) {
    uasort(
        $vars['annotations'], function ($a, $b) {
            return ($a['time'] < $b['time']) ? -1 : 1;
        }
    );
    foreach ($vars['annotations'] as $locallink => $annotation) {

        // The addresses come from whoever sent the annotation: only http and https ones are printed
        $permalink = \Idno\Core\UrlValidator::httpUrl($annotation['permalink'] ? $annotation['permalink'] : $locallink);
        $owner_url = \Idno\Core\UrlValidator::httpUrl($annotation['owner_url']);
        $owner_image = \Idno\Core\UrlValidator::httpUrl($annotation['owner_image']);
        ?>
            <div class="idno-annotation row u-comment h-cite">
                <div class="idno-annotation-image col-md-1 hidden-sm">
                    <p>
                        <?php echo $this->__(['annotation' => $annotation])->draw('entity/annotations/image'); ?>
                    </p>
                </div>
                <div class="idno-annotation-content col-md-9">
                    <div class="p-summary e-content"><?php echo $this->autop($this->parseURLs(strip_tags($annotation['content']), 'rel="nofollow"')); ?></div>
                    <p>
                        <small>
                    <?php
                    // translators: %1$s is a link with the name of the person who replied, %2$s a link showing a date, %3$s a link showing the name of the website: "Ben, Jan 5, 2026 on example.org"
                    echo \Idno\Core\Idno::site()->language()->_('%1$s, %2$s on %3$s', [
                        '<span class="p-author h-card">' . ($owner_image !== '' ? '<a class="u-photo" rel="nofollow" href="' . htmlspecialchars($owner_image) . '"></a>' : '') . ($owner_url !== '' ? '<a class="p-name u-url" href="' . htmlspecialchars($owner_url) . '" alt="' . htmlspecialchars($annotation['owner_name']) . '" rel="nofollow">' . htmlentities($annotation['owner_name'], ENT_QUOTES, 'UTF-8') . '</a>' : '<span class="p-name">' . htmlentities($annotation['owner_name'], ENT_QUOTES, 'UTF-8') . '</span>') . '</span>',
                        '<a href="' . htmlspecialchars($permalink) . '" rel="nofollow">' . htmlspecialchars(\Idno\Core\Idno::site()->language()->localDate($annotation['time'], 'M d Y')) . '</a>',
                        '<a href="' . htmlspecialchars($permalink) . '" rel="nofollow" class="u-url">' . htmlspecialchars((string) parse_url($permalink, PHP_URL_HOST)) . '</a>',
                    ]);
                    ?>
                        </small>
                    </p>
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
