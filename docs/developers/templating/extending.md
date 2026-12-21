# Extending templates

You may wish to extend templates for a variety of reasons. For example, a plugin may wish to display extra information
after the page footer, or add a new feature to user profiles.

## Plugins

[Plugins](../plugins/index.md) extend templates as part of their [main plugin class](../plugins/class.md),
usually in the `registerPages()` method.

This is how the `Styles` plugin adds a link to its custom style sheet to the HTML page header:

    \Idno\Core\Idno::site()->template()->extendTemplate('shell/head/final', 'styles/shell/head');

`extendTemplate($templateName, $extensionTemplateName, $to_front = false, $templateType = '*')` draws the extension template just before the template it extends, with the same variables (the next section gives the full order). Pass `true` as the third argument to put it ahead of other extensions. To add output after a template, use `extendTemplateWithContent($templateName, $content)`, or extend a name that the template draws at its end (see "Menus and other places to add to"). The template object has two related methods: `prependTemplate($templateName, $prependTemplateName)` draws the other template before the original, and `replaceTemplate($templateName, $replacementTemplateName)` draws the replacement instead of the original.

### In a Twig template

The registrations you make with `extendTemplate()`, `prependTemplate()`, `replaceTemplate()` and `extendTemplateWithContent()` work the same on a Twig template as on a PHP one: when a template is drawn by name (by `$t->draw()`, or `{{ idno_include('name') }}` in Twig), the prepends come first, then the replacement and the extensions, then the template unless it was replaced, then the added content. Whether the template that is drawn is a `.tpl.php` file or a Twig file, and whether the extension is one or the other, makes no difference.

Inside a Twig template, `{{ slot('name') }}` draws the registrations for `name` only (the prepends, the extensions and the added content): use it to mark where the extensions of a block go, where a PHP template would call `$t->draw('name')` on an otherwise empty template.

| PHP template | Twig template |
|---|---|
| `<?= $t->draw('shell/footer') ?>` | `{{ idno_include('shell/footer') }}` |
| `<?= $t->__(['a' => 1])->draw('x') ?>` | `{{ idno_include('x', {a: 1}) }}` |
| (a name registered for, drawn on its own) | `{{ slot('shell/footer') }}` |
| `<?= $t->_('Text') ?>` | `{{ t('Text') }}` |
| `<?= $object->publicId() ?>` | `{{ public_id(object) }}` |

### Menus and other places to add to

These names are drawn by the built-in look and are meant for you to extend; each draws only what plugins register, with the variables shown. Register with `extendTemplate()` in your plugin's `registerPages()`; your template can be Twig or PHP.

| Name | Where | Variables |
|---|---|---|
| `content/menu/items` | the "More" menu of every post | `object` (the post) |
| `entity/annotations/menu/items` | the "More" menu of every comment | `object` (the post), `annotation`, `annotation_permalink` |
| `entity/User/menu/items` | the "More" menu of a profile | `user` |
| `entity/User/profile/actions` | buttons in a profile's header | `user` |
| `admin/menu/items` | the administrator's menu | |
| `shell/nav/items` | the side navigation, after Profile | `nav_current` |
| `shell/toolbar/personal/items` | the signed-in member's own items in the side navigation | `nav_current` |
| `forms/components/usersearch/user/actions` | a row of the member search (another member's) | `user` |

An item of a "More" menu is a link with the classes `idno-more-item` and `role="menuitem"`:

```twig
<a class="idno-more-item" role="menuitem" href="{{ (object.getDisplayURL() ~ '/report')|http_url }}">{{ t('Report') }}</a>
```

A comment's anchor on its post's page is `annotation-<key>`; `annotation_anchor(annotation_permalink)` in Twig and `\Idno\Common\Entity::annotationAnchor($annotation_permalink)` in PHP give it.

The kinds of post a profile links to (All, Status updates, Photos, ...) come from the registered content types: a content type that is registered has its link, with the icon its `getIconName()` names, when the member has a post of it that the viewer may read.

## Themes

[Themes](../themes/index.md) have a special way of extending templates as part of their theme.ini file.