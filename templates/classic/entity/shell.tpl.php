<?php
    $object = $vars['object'];
    /* @var \Idno\Common\Entity $object */

if ($object) {
    if ($owner = $object->getOwner()) {
        ?>
            <div class="row idno-entry idno-entry-<?php
            if (preg_match('@\\\\([\w]+)$@', get_class($object), $matches)) {
                echo strtolower($matches[1]);
            }?> <?php echo $object->getMicroformats2ObjectType() ?> idno-<?php echo $object->getContentTypeCategorySlug() ?> idno-object"
            <?php echo $this->getDataHTMLAttributesForObjectType($object->getActivityStreamsObjectType()); ?>>

                <div class="col-md-1 col-md-offset-1 owner p-author h-card visible-md visible-lg">
                    <p>
                        <a href="<?php echo $owner->getDisplayURL() ?>" class="u-url icon-container">
                            <img class="u-photo" src="<?php echo $owner->getIcon() ?>" alt="<?php echo htmlentities($owner->getName()); ?>"/></a><br/>
                        <a href="<?php echo $owner->getDisplayURL() ?>" class="p-name u-url fn"><?php echo htmlentities(strip_tags($owner->getTitle()), ENT_QUOTES, 'UTF-8'); ?></a>
                    </p>
                </div>

                <div class="col-md-8 idno-content">
                    <!--<div class="visible-xs">
                        <p class="p-author author h-card vcard">
                            <a href="<?php echo $owner->getDisplayURL() ?>" class="icon-container"><img
                                    class="u-logo logo u-photo photo" src="<?php echo $owner->getIcon() ?>" alt="<?php echo htmlentities($owner->getName()); ?>"/></a>
                            <a class="p-name fn u-url url" href="<?php echo $owner->getDisplayURL() ?>"><?php echo htmlentities(strip_tags($owner->getTitle()), ENT_QUOTES, 'UTF-8') ?></a>
                            <a class="u-url" href="<?php echo $owner->getDisplayURL() ?>">
                                </a>
                        </p>
                    </div>-->
                    <?php
                    if ($object->inreplyto) {
                        ?>
                            <div class="reply-text">
                            <?php

                            if (($object->replycontext)) {
                            } else {

                                if (!is_array($object->inreplyto)) {
                                    $inreplyto = array($object->inreplyto);
                                } else {
                                    $inreplyto = $object->inreplyto;
                                }

                                if (!empty($inreplyto)) {
                                    ?>

                                            <p>
                                                <i class="fa fa-reply"></i> <?php
                                        $targets = [];
                                        foreach ($inreplyto as $inreplytolink) {
                                            $targets[] = '<a href="' . htmlspecialchars(\Idno\Core\UrlValidator::httpUrl($inreplytolink), ENT_QUOTES) . '" rel="in-reply-to" class="u-in-reply-to">'
                                                . \Idno\Core\Idno::site()->language()->_('a post on %s', ['<strong>' . htmlspecialchars((string) parse_url($inreplytolink, PHP_URL_HOST)) . '</strong>']) . '</a>';
                                        }
                                        // The links are joined by the reader's language: "a, b and c"
                                        $listed = (string) array_shift($targets);
                                        foreach ($targets as $position => $target) {
                                            $listed = $position === count($targets) - 1 ? \Idno\Core\Idno::site()->language()->_('%1$s and %2$s', [$listed, $target]) : \Idno\Core\Idno::site()->language()->_('%1$s, %2$s', [$listed, $target]);
                                        }
                                        echo \Idno\Core\Idno::site()->language()->_('Replied to %s', [$listed]);

                                        ?>
                                            </p>

                                        <?php
                                }

                            }

                            ?>
                            </div>
                        <?php
                    }

                    ?>
                    <div class="idno-body">
                  <?php
                    if (!empty($vars['body'])) {
                        echo $vars['body'];
                    } else if (!empty($object)) {
                            echo $object->draw();
                    }
                    ?>
                    </div>
                    <div class="footer">
                        <?php echo $this->draw('content/end') ?>
                    </div>
                </div>

            </div>

        <?php
    }
}
