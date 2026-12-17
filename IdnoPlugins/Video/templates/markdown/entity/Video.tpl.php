<?php

/*
 * A video post for the Markdown form: the title, a link to the video, then the description.
 */

$object = $vars['object'];
/* @var \IdnoPlugins\Video\Video $object */
$lang = \Idno\Core\Idno::site()->language();
$address = $object->getVideoAddress();

if ($address !== '') {
    ?>
    <p><?php echo htmlspecialchars($lang->_('Video')) ?>: <a href="<?php echo htmlspecialchars($address) ?>"><?php echo htmlspecialchars($address) ?></a></p>
    <?php
}

if ($object->getDescription() !== '') {
    echo $this->__(['value' => $object->getDescription(), 'object' => $object])->draw('forms/output/richtext');
}
