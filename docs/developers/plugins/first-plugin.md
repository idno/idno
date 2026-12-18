# Your first plugin: a recipe post

This page walks you through a complete plugin that adds a new kind of post, a recipe, to an Idno site. It is for a PHP developer who has not seen Idno's code before. When you finish you have a plugin you can switch on, a form to write a recipe, a page that shows it, and a translated interface.

The plugin has six small files. Everything here follows the bundled Text plugin (`IdnoPlugins/Text/`), so you can read that one next to this page.

    IdnoPlugins/Recipe/
        plugin.ini
        Main.php
        ContentType.php
        Recipe.php
        templates/default/entity/Recipe.html.twig
        templates/default/entity/Recipe/edit.html.twig
        templates/default/entity/Recipe/icon.html.twig

## 1. Describe the plugin

`plugin.ini` is what the administration page shows. Save it as `IdnoPlugins/Recipe/plugin.ini`:

    [Plugin description]
    name = 'Recipes'
    version = '1.0.0'
    author = 'Your name'
    author_email = 'you@example.com'
    author_url = 'https://example.com'
    description = 'Publish a recipe.'

## 2. The plugin class

`Main` is built whenever the plugin is enabled. Its `registerPages()` tells Idno which addresses belong to the plugin. Save it as `IdnoPlugins/Recipe/Main.php`:

    <?php

    namespace IdnoPlugins\Recipe {

        class Main extends \Idno\Common\Plugin
        {

            function registerPages()
            {
                $routes = \Idno\Core\Idno::site()->routes();
                $routes->addContentEditRoute('/recipe/edit/?', ContentType::class);
                $routes->addContentEditRoute('/recipe/edit/:id/?', ContentType::class);
                $routes->addContentDeleteRoute('/recipe/delete/:id/?', ContentType::class);
                $routes->addRoute('/recipe/:id/.*', '\Idno\Pages\Entity\View');
            }

            function registerTranslations()
            {
                \Idno\Core\Idno::site()->language()->register(
                    new \Idno\Core\GetTextTranslation('recipe', dirname(__FILE__) . '/languages/')
                );
            }

            function getAdminIcon()
            {
                return 'scroll-text';
            }

        }

    }

* `addContentEditRoute()` serves the form to write or edit a recipe, and takes what the form sends. `addContentDeleteRoute()` deletes one. Both take the content type class, which they use to find your entity and your form.
* `addRoute('/recipe/:id/.*', '\Idno\Pages\Entity\View')` is the address of a single recipe: `:id` is the post's id. Idno's own page class shows it, so you write no page for it.
* `getAdminIcon()` is the name of an icon for the plugin's entry in the administration page, and `getIconName()` in the content type is the same for the create menu. Idno draws a fixed set of [Lucide](https://lucide.dev) icons (for example `newspaper`, `message-square`, `image`, `calendar`, `bookmark`, `scroll-text`); a name it does not know is drawn as `file-text`.
* A plugin written in this style uses a braced `namespace` block, as the bundled plugins do. New classes you add in `Http/` or `Service/` use the plain `namespace IdnoPlugins\Recipe\Http;` form and `declare(strict_types=1);`; see [Pages](pages.md) and [Services](services.md).

[The plugin class](class.md) lists everything else `Main` can do.

## 3. The content type

A content type tells Idno what to call your posts, which entity class holds them, and how to title the form. Idno finds `ContentType.php` by name and registers it. Save it as `IdnoPlugins/Recipe/ContentType.php`:

    <?php

    namespace IdnoPlugins\Recipe {

        class ContentType extends \Idno\Common\ContentType
        {

            public $title = 'Recipe';
            public $category_title = 'Recipes';
            public $entity_class = 'IdnoPlugins\\Recipe\\Recipe';
            public $indieWebContentType = array('recipe');

            function formTitle(\Idno\Common\Entity $entity)
            {
                if (empty($entity->_id)) {
                    return \Idno\Core\Idno::site()->language()->_('Write a recipe');
                }

                return \Idno\Core\Idno::site()->language()->_('Edit recipe');
            }

            function getDescription()
            {
                return \Idno\Core\Idno::site()->language()->_('A recipe with ingredients and steps');
            }

            function getIconName()
            {
                return 'scroll-text';
            }

        }

    }

| Property | What it does |
|---|---|
| `$title` | The name of one post, in the "create" menu. |
| `$category_title` | The name of the list of all posts of the type (the filter on the home page). |
| `$entity_class` | The class of the posts. |
| `$indieWebContentType` | The IndieWeb post types this type stands for (`note`, `article`, `reply`, ...). The share page and Micropub use it to find a type for what they are given. A type of your own can name one of its own. |

## 4. The entity

Every recipe is an object of your entity class. It is a PHP object whose properties are stored as it is saved: you set `$this->ingredients = ...` and read it back later, with no schema to write. Save it as `IdnoPlugins/Recipe/Recipe.php`:

    <?php

    namespace IdnoPlugins\Recipe {

        #[\Idno\Storage\Attribute\AsEntity('recipe')]
        class Recipe extends \Idno\Common\Entity
        {

            function getTitle()
            {
                return empty($this->title) ? '' : $this->title;
            }

            function getDescription()
            {
                return empty($this->body) ? '' : $this->body;
            }

            function getURL()
            {
                if (!empty($this->url)) {
                    return $this->url;
                }
                if (!$this->getSlug() && $this->getID()) {
                    return \Idno\Core\Idno::site()->config()->url . 'recipe/' . $this->getID() . '/' . $this->getPrettyURLTitle();
                }

                return parent::getURL();
            }

            function getActivityStreamsObjectType()
            {
                return 'article';
            }

            function saveDataFromInput()
            {
                $page = \Idno\Core\Idno::site()->currentPage();

                // Keep what was typed, so the form drawn again after a refusal shows it
                $this->title       = $page->getTextInput('title');
                $this->ingredients = $page->getTextInput('ingredients');
                $this->body        = $page->getTextInput('body');
                $this->tags        = \Idno\Core\Tags::clean($page->getInput('tags'));
                $this->setAccessFromRequest($page->getInput('access'));

                if (empty($this->title) || empty($this->body)) {
                    \Idno\Core\Idno::site()->session()->addErrorMessage(
                        \Idno\Core\Idno::site()->language()->_('A recipe needs a title and steps.')
                    );

                    return false;
                }

                if ($page->getTextInput('publish_status', 'published') === 'draft') {
                    return $this->saveAsDraft();
                }

                $this->setPublishStatus('published');

                return $this->publish();
            }

        }

    }

What each part is for:

* `#[AsEntity('recipe')]` gives the class a short, permanent name that is stored with each post. Without it the class's full PHP name is stored, and moving the class later would orphan the posts. Choose the alias once and keep it. See [Indexed fields](indexed-fields.md) for storing and finding by an attribute.
* `getTitle()` and `getDescription()` are what feeds, previews and search show.
* `getURL()` returns the address of the post. When the entity has a slug, the parent class makes the usual permalink.
* `getActivityStreamsObjectType()` is `article` for a titled post, so the fediverse shows it as an Article rather than a Note. See [How your content type appears on the fediverse](index.md#how-your-content-type-appears-on-the-fediverse) and [How your content type is written to AT Protocol](index.md#how-your-content-type-is-written-to-at-protocol) to send more.
* `saveDataFromInput()` is called with the form's input when someone submits. Read request values through `currentPage()` (`getTextInput()` for text, `getInput()` for anything else). Return `true` when the post was saved and `false` to draw the form again; `addErrorMessage()` is what the person sees.
* `publish()` saves, queues syndication and fires the `published` event. `saveAsDraft()` saves without any of that. The post's owner is set to the signed-in member when it is first saved.

Idno has already checked that the visitor may write before it calls `saveDataFromInput()`, and `save()` itself refuses a member who may not edit the entity (`canEdit()`). You do not write that check for a form; see [Permissions and escaping](security.md).

## 5. The form

The form is a template. Idno looks for `entity/Recipe/edit` for a `Recipe` entity, so save this as `IdnoPlugins/Recipe/templates/default/entity/Recipe/edit.html.twig`:

    {{ idno_include('entity/edit/header') -}}
    <form action="{{ object.getURL() }}" method="post">
        <div class="idno-editor">

            <h4 class="idno-editor-heading">
                {% if not entity_value(object, '_id') %}{{ t('New recipe') }}{% else %}{{ t('Edit recipe') }}{% endif %}
            </h4>

            <div class="idno-form-field">
                <label class="idno-label" for="title">{{ t('Title') }}</label>
                {{ idno_include('forms/input/input', {name: 'title', id: 'title', value: entity_value(object, 'title') ?: '', required: true}) }}
            </div>

            <div class="idno-form-field">
                <label class="idno-label" for="ingredients">{{ t('Ingredients') }}</label>
                {{ idno_include('forms/input/longtext', {name: 'ingredients', unique_id: 'ingredients', height: 150, value: entity_value(object, 'ingredients') ?: ''}) }}
            </div>

            <div class="idno-form-field">
                <label class="idno-label" for="body">{{ t('Steps') }}</label>
                {{ idno_include('forms/input/longtext', {name: 'body', unique_id: 'body', value: entity_value(object, 'body') ?: '', required: true}) }}
            </div>

            {{ idno_include('entity/tags/input') }}
            {{ idno_include('content/access') }}

            {{ form_token('/recipe/edit') }}

            <div>
                <button type="submit" class="idno-btn idno-btn-primary" name="publish_status" value="published">{{ t('Publish') }}</button>
                <button type="submit" class="idno-btn idno-btn-ghost" name="publish_status" value="draft">{{ t('Save as draft') }}</button>
            </div>

        </div>
    </form>
    {{ idno_include('entity/edit/footer') }}

* `object` is the entity being edited: a new, empty one for a new recipe.
* `entity_value(object, 'title')` reads an attribute for a template and is safe when the entity has none.
* `{{ ... }}` escapes what it prints, so a title with `<` in it is shown as text. You do not escape by hand, and you do not use `|raw` for a value a person typed.
* `form_token('/recipe/edit')` is the hidden field that proves the form came from your site. Every form that changes something carries one.
* `entity/edit/header` and `entity/edit/footer` are the pieces every post form shares (the share tabs, the delete button, and the script that stops a double click sending the post twice). `forms/input/*` are the field templates; the [template reference](../templating/index.md) lists them.

## 6. How a recipe looks

`entity/Recipe.html.twig` draws one recipe on the home page and its own page. Save it as `IdnoPlugins/Recipe/templates/default/entity/Recipe.html.twig`:

    {% if not feed_view %}
    <h2 class="idno-entry-title p-name"><a href="{{ object.getDisplayURL() }}">{{ object.getTitle() }}</a></h2>
    {% endif %}
    <div class="idno-entry-body e-content entry-content">
        <h3>{{ t('Ingredients') }}</h3>
        {{ entity_value(object, 'ingredients')|nl2br }}
        <h3>{{ t('Steps') }}</h3>
        {{ entity_value(object, 'body')|nl2br }}
    </div>

The `p-name` and `e-content` classes are [Microformats2](https://microformats.org/wiki/h-entry): they let other sites read your post. Idno wraps the template in the `h-entry` markup. A new public content type includes them.

`|nl2br` turns line breaks into `<br>` and keeps the text escaped. If you let people write HTML, pass it through `|sanitize_html` before printing it (the Text plugin does this in `forms/output/richtext`).

The small icon shown in listings is `entity/Recipe/icon.html.twig`:

    <i class="fa fa-cutlery"></i>

## 7. Translations

Anything a person reads goes through `t()` in Twig and `Idno::site()->language()->_()` in PHP, as above. Add the strings to a `languages/` folder and the plugin is translated. Idno ships nine languages, and the folder holds one catalogue for each; [Translating Idno](../languages/index.md) says how to write and check them. Until a catalogue has a string, the English text is shown.

## 8. Try it

1. Sign in as an administrator and open the plugins page of the administration panel. Switch **Recipes** on. (A developer's test site can name it in `alwaysplugins[]`; see [How a plugin is laid out](index.md#enabling-a-plugin).)
2. Open `/recipe/edit/`. Write a recipe and press Publish.
3. Visit the recipe's address. The recipe is on the home page too.

## Where to go next

| You want to | Read |
|---|---|
| Add a page of your own, with a route and a template | [Pages](pages.md) |
| Add a settings page for administrators | [Pages](pages.md#a-controller) (the Webhooks settings page) and [What #[SitePage] says](pages.md#what-sitepage-says) |
| Add a command to `bin/console` | [Console commands](console.md) |
| React to something happening on the site | [Events](events.md) |
| Store data and find it again | [Storing and finding data](data.md) and [Indexed fields](indexed-fields.md) |
| Call another site | [Outbound HTTP requests](http.md) |
| Make a form safe | [Permissions and escaping](security.md) |
| Test the plugin | [Testing a plugin](../testing.md#testing-a-plugin) |
| Change how it looks | [Templating](../templating/index.md) and [Themes](../themes/index.md) |
