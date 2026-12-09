<?php

    $path = false;
    $url = false;

if (!empty($vars['theme'])) {
    if (!empty($vars['theme']['Theme description']['path'])) {
        $path = $vars['theme']['Theme description']['path'];
    }
    if (!empty($vars['theme']['Theme description']['url'])) {
        $url = $vars['theme']['Theme description']['url'];
    }
}

?>
<div class="col-md-4 theme">

    <?php

    if (!empty($vars['theme']['shortname'])) {
        if (file_exists($path . 'preview.png')) {
            $src = $url . 'preview.png';
        }
    } else {
        $vars['theme']['shortname'] = 'default';
        $src = \Idno\Core\Idno::site()->config()->getStaticURL() . 'gfx/themes/default.png';
    }
    if (!empty($src)) {

        ?>
    <p><?php

        echo '<img src="' . htmlspecialchars(\Idno\Core\UrlValidator::httpUrl($src)) . '" style="width: 100%">';
        //echo \Idno\Core\Idno::site()->actions()->createLink(\Idno\Core\Idno::site()->config()->getDisplayURL() . 'admin/themes/', '<img src="' . $src . '" style="width: 100%">', array('theme' => $vars['theme']['shortname'], 'action' => 'install'), array('class' => ''));

    ?></p>
        <?php
    }
    ?>
    <h4><?php echo htmlspecialchars((string) $vars['theme']['Theme description']['name']) ?> <?php if (\Idno\Core\Idno::site()->themes()->get() == $vars['theme']['shortname']) {
            echo \Idno\Core\Idno::site()->language()->_('(Selected)');
} else {
            echo \Idno\Core\Idno::site()->actions()->createLink(\Idno\Core\Idno::site()->config()->getDisplayURL() . 'admin/themes/', \Idno\Core\Idno::site()->language()->_('Enable'), array('theme' => $vars['theme']['shortname'], 'action' => 'install'), array('class' => 'pull-right btn btn-primary'));
        }
        ?></h4>

    <p>
        <strong><?php echo \Idno\Core\Idno::site()->language()->_('Version %s', [htmlspecialchars((string) $vars['theme']['Theme description']['version'])]) ?></strong> <?php // translators: %s is the name of the person or group who made the theme, a link when they have a website: "by Ben"
    echo \Idno\Core\Idno::site()->language()->_('by %s', ['<a href="' . htmlspecialchars(\Idno\Core\UrlValidator::httpUrl($vars['theme']['Theme description']['author_url'] ?? '')) . '">' . htmlspecialchars((string) $vars['theme']['Theme description']['author']) . '</a>']); ?>
    </p>

    <p>
        <?php echo htmlspecialchars((string) $vars['theme']['Theme description']['description']) ?>
    </p>

</div>