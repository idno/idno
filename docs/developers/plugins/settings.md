# Settings and admin pages

This page shows you where a plugin keeps its settings, and walks you through an administration page for a site-wide setting and an account settings page for one member's. The Atmosphere plugin has both, with a menu entry for each, and is the one to read. The Webhooks plugin is the one to read for a page that saves a list, and Moderation for a page that saves several values.

## Two kinds of setting

**A site-wide setting** belongs to the whole site and is changed by an administrator. Read and save it through `Idno\Config\SiteSettings`, which a service or a controller takes in its constructor:

* `get($name, $default)` reads it.
* `set($name, $value)` changes it in memory, and `save()` stores it in the database.
* `isOverridden($name)` is true when the site's `config.ini`, `config.json` or environment sets the setting. The stored value is then ignored, and `set()` throws a `LogicException`. A settings page checks `isOverridden()` first and shows the setting as fixed. For a setting named `recipe_public_sharing`, the `config.ini` line is `recipe_public_sharing = 1` and the environment variable is `IDNO_RECIPE_PUBLIC_SHARING`. To turn it off from the environment write `0`: the word `false` stays text there, and text is not empty.

Start your setting's name with your plugin's name, so it cannot clash with the site's own.

**A member's setting** is a property of that member's `User`. Set it and save the member:

    $member->recipe_default_servings = 4;
    $member->save();

Name it after your plugin as well. A page that changes it must change the signed-in member's own record and nobody else's: `User::save()` does not check who is asking.

A Twig template's `setting()` reads only the settings on the site's allow-list, and not yours, so pass the values a template shows as variables (or make a setting readable with `allowSettings()`: see [Templates](../templating/index.md)). A secret, such as a token for another site, is never an ordinary variable of a page, because the page's JSON view prints every variable. Draw a template that holds one with `$renderer->templateOnACopy()`.

## An administration page

The page lets an administrator turn one thing on or off. The steps are in the order you do them.

1. **Give the setting a service.** One small class names the key and says how it is read and saved, so no controller repeats it. It is the Atmosphere plugin's `SyncSettings`:

        <?php

        declare(strict_types=1);

        namespace IdnoPlugins\Recipe\Service;

        use Idno\Config\SiteSettings;

        final class RecipeSettings
        {
            public const KEY = 'recipe_public_sharing';

            public function __construct(private readonly SiteSettings $settings)
            {
            }

            public function enabled(): bool
            {
                return !empty($this->settings->get(self::KEY));
            }

            public function isFixed(): bool
            {
                return $this->settings->isOverridden(self::KEY);
            }

            public function save(bool $enabled): void
            {
                $this->settings->set(self::KEY, $enabled);
                $this->settings->save();
            }
        }

2. **Write the controller** in `Http/`. It answers GET with the form and POST with the save, and four things keep it safe. `#[IsGranted('ROLE_ADMIN')]` keeps out everyone but an administrator (a signed API request is never one). `#[SitePage]` makes Idno check the form token of the POST before the action runs, and a route under `/admin/` must say `settingsPage: true` or the page is left out. `isFixed()` is asked before saving, so a setting that `config.ini` fixes is never written over. A message is HTML, so its text goes through `htmlspecialchars()`.

        #[AsController]
        #[IsGranted('ROLE_ADMIN')]
        final class AdminController
        {
            public function __construct(
                private readonly PageRenderer $renderer,
                private readonly RecipeSettings $settings,
                private readonly TemplateTranslation $translation,
                private readonly SessionMessages $messages,
                private readonly SiteAddresses $addresses,
            )
            {
            }

            #[Route('/{lead}admin/recipe{slash}', name: 'admin', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
            #[SitePage(name: 'IdnoPlugins\Recipe\Pages\Admin', settingsPage: true, methods: ['GET', 'POST'])]
            public function __invoke(PageContext $page): Response
            {
                if ($page->request()->isMethod('POST')) {
                    if ($this->settings->isFixed()) {
                        $this->messages->addError(htmlspecialchars($this->translation->translate("This setting is fixed by the site's configuration."), ENT_QUOTES));
                    } else {
                        $this->settings->save(!in_array($page->text('public_sharing'), ['', '0'], true));
                        $this->messages->add(htmlspecialchars($this->translation->translate('Your settings were saved.'), ENT_QUOTES));
                    }

                    return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'admin/recipe/');
                }

                return $this->renderer->page($page, [
                    'title' => $this->translation->translate('Recipes'),
                    'body' => $this->renderer->template('recipe/admin/settings', [
                        'public_sharing' => $this->settings->enabled(),
                        'fixed' => $this->settings->isFixed(),
                    ]),
                ]);
            }
        }

3. **Write the template**, `IdnoPlugins/Recipe/templates/default/recipe/admin/settings.html.twig`. Print the token with `form_token()`, naming the form's address, and disable the control when the setting is fixed:

        <h1 class="idno-admin-page-title">{{ t('Recipes') }}</h1>

        <div class="idno-admin-card">
            <h2 class="idno-admin-card-title">{{ t('Site-wide setting') }}</h2>
            {% if fixed %}
            <p>{{ t("This setting is fixed by the site's configuration.") }}</p>
            {% endif %}

            <form action="{{ site_url() }}admin/recipe/" method="post">
                {{ form_token('/admin/recipe/') }}
                <div class="idno-checkbox-group">
                    <input type="checkbox" name="public_sharing" id="public_sharing" value="1" {% if public_sharing %}checked{% endif %}{% if fixed %} disabled{% endif %}>
                    <label for="public_sharing">{{ t('Let members share recipes by mail') }}</label>
                </div>
                <div class="idno-form-actions">
                    <button type="submit" class="idno-btn idno-btn-primary">{{ t('Save') }}</button>
                </div>
            </form>
        </div>

4. **Add the menu entry.** In your plugin's `Main`, extend `admin/menu/items` with a template that holds the link. [Extending templates](../templating/extending.md#menus-and-other-places-to-add-to) lists the other names you can extend:

        function registerPages()
        {
            \Idno\Core\Idno::site()->template()->extendTemplate('admin/menu/items', 'recipe/admin/menu');
        }

    The link is `recipe/admin/menu.html.twig`, the Webhooks plugin's with its name changed. `path_matches()` marks the entry as the current one, and the icon is one of the fixed set Idno draws (see [Your first plugin](first-plugin.md)):

        <a href="{{ site_url() }}admin/recipe/"
           class="idno-admin-nav-item{% if path_matches('/admin/recipe/') %} active{% endif %}">
            {{ idno_include('shell/icon', {icon: 'bookmark'}) }}
            <span>{{ t('Recipes') }}</span>
        </a>

5. **Check it.** Sign in as an administrator and as a member. The administrator can save the setting. The member gets the site's 403 page at `/admin/recipe/`. Then set `recipe_public_sharing` in `config.ini` and look at the page again: the control is disabled and says why.

A setting that holds a list, such as Webhooks' list of addresses, works the same way. Only the form differs: Webhooks reads `$page->input('webhooks')`, checks every address, keeps the good ones and tells the administrator about the rest.

## A member's account settings page

An account page lives under `/account/` and changes only the signed-in member's own record. This is Atmosphere's `AccountController`, cut down to one setting. It uses a small `Members` service that finds the signed-in member, which [Services](services.md#the-signed-in-member) shows.

1. **Write the controller.** It differs from the administration page in three ways. `#[IsGranted('ROLE_USER')]` asks for a member, and because the route is under `/account/`, `#[SitePage]` says `accountPage: true`; a signed API request never reaches an account page, because account pages hold credentials. The record it changes is the one `members->current()` returns, never one the request names. And the value from the form is kept within bounds before it is stored.

        #[AsController]
        #[IsGranted('ROLE_USER')]
        final class AccountController
        {
            public function __construct(
                private readonly PageRenderer $renderer,
                private readonly Members $members,
                private readonly TemplateTranslation $translation,
                private readonly SessionMessages $messages,
                private readonly SiteAddresses $addresses,
            )
            {
            }

            #[Route('/{lead}account/settings/recipe{slash}', name: 'account', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS', 'POST'])]
            #[SitePage(name: 'IdnoPlugins\Recipe\Pages\UserSettings', accountPage: true, methods: ['GET', 'POST'])]
            public function __invoke(PageContext $page): Response
            {
                $member = $this->members->current();
                if ($member === null) {
                    return $this->renderer->denied($page);
                }

                if ($page->request()->isMethod('POST')) {
                    $member->recipe_default_servings = max(1, min(99, (int) $page->text('servings')));
                    if (!$member->save()) {
                        $this->messages->addError(htmlspecialchars($this->translation->translate('Your settings could not be saved.'), ENT_QUOTES));
                    } else {
                        $this->messages->add(htmlspecialchars($this->translation->translate('Your settings were saved.'), ENT_QUOTES));
                    }

                    return $this->renderer->redirect($page, $this->addresses->displayUrl() . 'account/settings/recipe/');
                }

                return $this->renderer->page($page, [
                    'title' => $this->translation->translate('Recipes'),
                    'body' => $this->renderer->templateOnACopy('recipe/account/settings', [
                        'servings' => (int) ($member->recipe_default_servings ?: 4),
                    ]),
                ]);
            }
        }

2. **Write the template**, `recipe/account/settings.html.twig`:

        <h1 class="idno-admin-page-title">{{ t('Recipes') }}</h1>

        <div class="idno-admin-card">
            <form action="{{ site_url() }}account/settings/recipe/" method="post">
                {{ form_token('/account/settings/recipe/') }}
                <div class="idno-form-group">
                    <label class="idno-label" for="servings">{{ t('Default number of servings') }}</label>
                    <input type="number" id="servings" name="servings" min="1" max="99" value="{{ servings }}" class="idno-input idno-input-narrow">
                </div>
                <button type="submit" class="idno-btn idno-btn-primary">{{ t('Save') }}</button>
            </form>
        </div>

3. **Add the menu entry.** The member's menu is `account/menu/items`. The link uses the class `idno-account-nav-item`:

        \Idno\Core\Idno::site()->template()->extendTemplate('account/menu/items', 'recipe/account/menu');

    The link, in `recipe/account/menu.html.twig`:

        <a href="{{ site_url() }}account/settings/recipe/"
           class="idno-account-nav-item{% if path_matches('/account/settings/recipe/') %} active{% endif %}">
            {{ idno_include('shell/icon', {icon: 'bookmark'}) }}
            <span>{{ t('Recipes') }}</span>
        </a>

## Where next

* [Pages](pages.md): routes, `#[SitePage]`, permissions and the form token.
* [Forms](forms.md): how a page takes input.
* [The plugin class](class.md#registerpages): `registerPages()` and template extensions.
* [Storing and finding data](data.md#settings): settings and entities.
* [Plugin settings](../../admin/plugin-settings.md): the same pages from an administrator's side.
