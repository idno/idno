<?php

    $access = 'PUBLIC';
if (!empty($vars['object'])) {
    if (!empty($vars['object']->access)) {
        $access = $vars['object']->access;
    }
}
if (!empty($vars['default-access'])) {
    $access = $vars['default-access'];
}

    $id_code = 'acl-' . md5(mt_rand());

if (!empty(\Idno\Core\Idno::site()->config()->show_privacy) || $access != 'PUBLIC') {

    ?>
        <div class="access-control-block">
            <input type="hidden" name="access" id="access-control-id-<?php echo $id_code; ?>" value="<?php echo htmlspecialchars($access); ?>"/>

        <?php

            //if (!empty(\Idno\Core\Idno::site()->config()->experimental)) {

        ?>

            <div id="access-control-<?php echo $id_code; ?>" class="acl">
                <div class="btn-group">
                    <a class="btn btn-info access dropdown-toggle" data-toggle="dropdown" href="#" id="access-button-<?php echo $id_code; ?>">
                        <?php
                            // What the post has now, as the control says it: someone else's post (an administrator's edit) holds an access that is not among the editor's options.
                            $label = \Idno\Core\Idno::site()->language()->_('Public');
                            $icon  = 'fa fa-globe';
                        if ($access === 'SITE') {
                            $label = \Idno\Core\Idno::site()->language()->_('Members only');
                            $icon  = 'fa fa-group';
                        } elseif ($access !== 'PUBLIC') {
                            $owner = !empty($vars['object']) && method_exists($vars['object'], 'getOwner') ? $vars['object']->getOwner() : null;
                            $me    = \Idno\Core\Idno::site()->session()->currentUser();
                            if (($owner instanceof \Idno\Entities\User && $owner->refersTo($access)) || ($me instanceof \Idno\Entities\User && $me->refersTo($access))) {
                                $label = \Idno\Core\Idno::site()->language()->_('Private');
                                $icon  = 'fa fa-lock';
                            } else {
                                $group = \Idno\Entities\AccessGroup::getByID($access) ?: \Idno\Entities\AccessGroup::getByUUID($access);
                                if ($group instanceof \Idno\Entities\AccessGroup) {
                                    $label = (string) $group->title;
                                    $icon  = $group->access_group_type == 'FOLLOWING' ? 'fa fa-users' : 'fa fa-cog';
                                }
                            }
                        }
                        ?>
                        <span id="acl-text"><i class="<?php echo $icon; ?>"> </i> <?php echo htmlspecialchars((string) $label); ?></span>
                        <span class="caret"></span>
                    </a>
                    <ul class="dropdown-menu">
                        <li><a href="#" data-acl="PUBLIC" class="acl-ctrl-option"><i class="fa fa-globe"> </i> <?php echo \Idno\Core\Idno::site()->language()->_('Public')?></a>
                        </li>
                        <li><a href="#" data-acl="SITE" class="acl-ctrl-option"><i class="fa fa-group"> </i> <?php echo \Idno\Core\Idno::site()->language()->_('Members only')?></a></li>
                        <li><a href="#" data-acl="<?php $me = \Idno\Core\Idno::site()->session()->currentUser(); echo $me ? $me->getID() : '' ?>"
                               class="acl-ctrl-option"><i class="fa fa-lock"></i> <?php echo \Idno\Core\Idno::site()->language()->_('Private')?></a></li>
                    <?php
                        // Accepts the record's public id until stored references are ids.
                        $acls = \Idno\Entities\AccessGroup::get(array('owner' => $me ? ['$in' => $me->referenceValues()] : false));
                    if (!empty($acls)) {
                        foreach ($acls as $acl) {

                            $icon = 'fa fa-cog';
                            if ($acl->access_group_type == 'FOLLOWING') {
                                $icon = 'fa fa-users';
                            }
                            ?>
                                    <li><a href="#" data-acl="<?php echo $acl->getID(); ?>" class="acl-ctrl-option"><i
                                                class="<?php echo $icon; ?>"> </i> <?php echo $acl->access_group_type == 'FOLLOWING' && $acl->title == 'People I follow...' ? \Idno\Core\Idno::site()->language()->esc_('People I follow...') : htmlspecialchars((string) $acl->title); ?></a></li>
                                <?php
                        }
                    }
                    ?>
                    </ul>
                </div>
            </div>

            <?php

            //}

            ?>

        </div>

    <?php

} else {

    ?>
        <input type="hidden" name="access" id="access-control-id-<?php echo $id_code; ?>" value="<?php echo htmlspecialchars($access); ?>"/>
        <?php

}

    /**
 * Document the control for the api
*/
    $this->documentFormControl(
        'access', [
        'id' => 'access-control-id-' .$id_code,
        'description' => 'Access control',
        ]
    );
