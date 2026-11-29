<?php

    /*
     * Links from a member's profile to their posts of one kind (videos, photos...).
     * See templates/default/entity/User/profile/types.tpl.php.
     *
     * Every link is drawn the same way, an icon and a label; "All" has no content type
     * to take an icon from, so it gets one here.
     */

    $links = \Idno\Pages\User\View::contentTypeLinks($vars['user'] ?? null, $vars['content'] ?? []);

if (!empty($links)) {
    ?>
    <nav class="idno-content-type-bar" aria-label="<?= htmlspecialchars(\Idno\Core\Idno::site()->language()->_('Kinds of post')) ?>">
        <?php foreach ($links as $link) { ?>
            <a href="<?= htmlspecialchars($link['url']) ?>" class="idno-content-type-tab<?= $link['active'] ? ' active' : '' ?>"<?= $link['active'] ? ' aria-current="page"' : '' ?>>
                <?= $this->__(['icon' => !empty($link['icon']) ? $link['icon'] : 'layers', 'class' => 'idno-content-type-icon'])->draw('shell/icon') ?>
                <span><?= htmlspecialchars($link['label']) ?></span>
            </a>
        <?php } ?>
    </nav>
    <?php
}

    unset($this->vars['content'], $this->vars['icon'], $this->vars['class']);
