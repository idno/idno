# Translating Idno

Idno ships in English and nine translations: Kiswahili (`sw_KE`), Español (`es_ES`), Français (`fr_FR`), Deutsch (`de_DE`), Nederlands (`nl_NL`), 日本語 (`ja_JP`), 한국어 (`ko_KR`), Bahasa Melayu (`ms_MY`) and 简体中文 (`zh_CN`). Each is marked machine-translated until someone who speaks it as their own language has checked it (see [The review mark](#the-review-mark)). A site's administrator chooses among them in the site settings: see [Choosing your site's language](../../install/site-language.md).

This page is for people who add text to Idno or to a plugin, and for the people who look after the translations. If you speak a language well and want to correct it, you do not need any of this: [Reviewing a translation](reviewing.md) is written for you.

A few words used below:

* A **catalogue** is the file of translations of one language: `languages/fr_FR/LC_MESSAGES/idno.po` (a `.po` file, or a compiled `.mo`). A **`.pot` template** lists every English sentence a catalogue should translate.
* A **domain** is a set of catalogues. The core's is `idno`; a plugin's is its lower-case name (`status`).
* A **sheet** is a spreadsheet (`.csv`) of the sentences of one language, for translating and reviewing without editing `.po` files.
* **Bundled** plugins are the ones that come with Idno. Their catalogues for the nine languages are in the repository, and the commands below keep them up to date.

Run the commands from the Idno folder as `php bin/console <command>` (`php idno.php` is an alias); on a checkout with the test rig, `composer console -- <command>` does the same.

## Adding or changing text in Idno or a bundled plugin

Do these in order. A change that adds or edits a sentence is not finished until every language has it.

1. **Write the sentence whole.** A sentence is one string, with a placeholder for each value and, when a translator might not know what a value is, a note directly above the call ([Writing sentences translators can use](#writing-sentences-translators-can-use)). In a plugin the Twig template goes in `IdnoPlugins/<Name>/templates/default/` (Twig, `.html.twig`; see [Templating](../templating/index.md)).
2. **Extract it.** `php bin/console build-lang plugin:Status` (or `core`, or `all`) reads the code and the Twig templates, writes the `.pot` template and brings the catalogue of each of the nine languages up to date ([Keeping the catalogues up to date](#keeping-the-catalogues-up-to-date) says how).
3. **Translate it in each language.** Write each language's sheet (`php bin/console idno:translations:sheet-export fr_FR fr.csv`), fill in the rows whose current translation is empty, and read it back (`php bin/console idno:translations:sheet-import fr_FR fr.csv`). [Reviewing a translation](reviewing.md) has the details. You can also edit the `.po` files directly with Poedit or any gettext editor. A sentence left empty is shown in English until it is filled in.
4. **Check all nine.** `php bin/console idno:translations:check --complete` with no language checks every shipped language and fails for any sentence that has no translation. This is what must pass before the change ships. Without `--complete` the check passes with sentences left empty: it only finds mistakes in what is written.
5. **Commit the `.pot` template and the catalogues** with the code.

The sections that follow explain each step.

## Writing sentences translators can use

Other languages put words in other places: Japanese ends a sentence with its verb, German moves the verb to the end of a clause, and French wants a space before a colon. A translator can only do that if a sentence is **one string**. The functions that mark one are:

* In a Twig template: `t()`, `t_html()` (the string holds markup) and `t_plural()` (a count).
* In PHP and in a `.tpl.php` template: `\Idno\Core\Idno::site()->language()->_()` (`esc_()` escapes the result, `plural()` is for a count), and `translate()` and `plural()` of `TemplateTranslation` in a service that takes it.
* `Message::of()` where the reader's language is not known yet (see [A method that translates the text it is given](#a-method-that-translates-the-text-it-is-given)).

To substitute values into a string, pass them as an array: `_('Hello %s', [$name])`.

* One sentence, one string, with a placeholder for each thing that is filled in: `t('%s liked this post', [name])`, never `name` + `t('liked this post')`.
* When a sentence holds two or more values, number them (`%1$s`, `%2$s`) so a translator can swap them: `t_html('%1$s published this on %2$s', [who, when])`.
* Say what a value is in a note: `{# translators: %1$s is the member's name, %2$s the date #}` in a Twig template, `// translators: ...` in PHP. **A note covers the one call directly below it.** Put it on the line above that call, and give each call its own note: a second call on the same line, or one inside the first, gets none. A call with no note above it has none.
* A link or other markup inside a sentence is part of the sentence. In a Twig template, build the link first (`{% set who %}<a href="...">{{ name }}</a>{% endset %}`) and give it to `t_html()`, which escapes what you put in and keeps the markup you captured. In a `.tpl.php` template, escape each value yourself (`htmlspecialchars()`), put the finished markup in the placeholder and print the result of `_()`.
* A label that is followed by a colon carries its colon in the string: `t('Location:')`, not `t('Location')` followed by a `:` in the Twig template. French writes `Lieu :` and Japanese `場所：`. For "label: value" with a label you do not control, use `t('%1$s: %2$s', [label, value])`.
* Never build a list or a date by hand. Do not join items with `', '` or `' and '` (give the translator `t('%1$s and %2$s')`) and do not print a date with `date()`; use `local_date` ([Dates](#dates)).
* Plural words are counted strings, also when a count sits in a longer sentence.

### Counted strings

When a string shows a number of things, give Idno both the singular and the plural, so every language can use its own rule:

```php
\Idno\Core\Idno::site()->language()->plural('%d comment', '%d comments', $count);
```

The count is the only value filled in unless you pass your own list as a fourth argument (`plural('%2$s has %1$d star', '%2$s has %1$d stars', $count, [$count, $name])`). In a Twig template it is `{{ t_plural('%d comment', '%d comments', count) }}`, and in a service that takes `TemplateTranslation` it is `$translation->plural(...)`. The count may be negative; its size decides.

In the `.po` file the entry has one `msgstr[n]` line for each form of the language:

```
msgid "%d comment"
msgid_plural "%d comments"
msgstr[0] "%d commentaire"
msgstr[1] "%d commentaires"
```

Which form a count uses is fixed for each language: Japanese, Korean, Chinese and Malay have one form, French uses the first form for 0 and 1, and English and every other language use the first form for 1 only. An entry is used only when every form has a translation; otherwise, and when there is no entry, the English words are shown.

If a translation has more placeholders than the values you give it, Idno shows your English text and writes one warning to the log instead of failing the page.

### Dates

A page shows its dates in the language of the page when the server has PHP's `intl` extension: the month names and the order of day, month and year follow the language, and times use that language's clock. Without `intl`, and for English, dates are written as they always were. Only the dates a person reads change; the `datetime` attributes, feeds, microformat values and everything another program reads stay the same in every language. In a Twig template, print a date for reading with `local_date` (it takes the same arguments as `date`):

```
{{ entity_value(object, 'created')|local_date('M j, Y') }}
```

The format has to be one of the ones Idno knows (`Idno\Translation\LocalDates::SKELETONS`); a format that is not listed is written as PHP writes it. Numbers are not changed.

In a `.tpl.php` template, `\Idno\Core\Idno::site()->language()->localDate($timestamp, 'M j, Y')` does the same (print it through `htmlspecialchars()`).

### A method that translates the text it is given

`build-lang` reads the string literal of a `translate()`, `_()`, `esc_()` or `plural()` call. When a method of yours takes the text as an argument and translates it, mark that parameter with `#[Idno\Translation\TranslatedText]`, and `build-lang` reads the literal each call of the method in the same file gives for it:

```php
use Idno\Translation\TranslatedText;

private function say(#[TranslatedText] string $text, array $subs = []): string
{
    return htmlentities($this->translation->translate($text, $subs), ENT_QUOTES, 'UTF-8');
}

// elsewhere in the file: this string is in the catalogue
$this->messages->add($this->say('%s was removed.', [$name]));
```

Without the mark the method works, but its strings reach no catalogue and can never be translated. A call that passes a variable on is left alone; a call that gives anything but one string literal is reported by `build-lang` as one it cannot extract.

What `build-lang` reads is limited: it looks for calls only in the file that declares the marked parameter, and it matches them by the method's name (whatever object the call is on). A text that is passed in a variable, or in a call from another file or a subclass, is not extracted, so give the helper literals, and keep the helper and its calls in the same file.

A sentence that is built where the reader's language is not known (a check, a form error, an exception that a page may show) is a `Message`: `Message::of('The folder %s can be written to', $name)`. `build-lang` reads its first argument, a string literal, as it reads a `translate()` call. Whoever shows the sentence chooses the language: `$message->translated($translation)` for a page, `$message->english()` for a terminal or a log.

## Keeping the catalogues up to date

For the core and the plugins that come with Idno, `build-lang` does more than write the `.pot` template: it also updates the catalogue of every language that has one (`languages/<locale>/LC_MESSAGES/idno.po`, or the plugin's own `languages/` folder). A new string arrives empty, a string the code no longer has is removed, and everything a translator wrote stays: the translation, their comments, and the review mark described below. A `.pot` template whose strings have not changed is not rewritten, so running `build-lang all` changes only what needs changing. Put a comment starting with `translators:` above a call (`// translators: %s is a person's name` in PHP, `{# translators: ... #}` in a template) and translators see it with the string.

```bash
# Check every catalogue that ships with Idno, or one language
php bin/console idno:translations:check
php bin/console idno:translations:check fr_FR

# Also require every string to be translated and none to be marked fuzzy
php bin/console idno:translations:check fr_FR --complete
```

`check` with no language checks all nine. `--complete` is what ships a change: see the steps at the top.

The check finds the mistakes that would break a page: a placeholder (`%s`, `%d`) that is missing, added or in a different order, a percent sign that is not a placeholder (write `%%` for a literal one, and only where the English has one), changed HTML tags or attributes, the wrong number of plural forms, a different number of line breaks, a catalogue whose header names another language, and a translation that is the English text left as it was. A string can be allowed to stay the same in a language by adding it, exactly as written, on a line of its own in `languages/checks/same-as-english.txt` (for every language: names such as Webmention and ActivityPub) or `languages/checks/same-as-english.<locale>.txt` (for words one language writes as English does). Move a placeholder to another place in the sentence by numbering them: `%2$s liked %1$d posts`. Text inside an HTML attribute of a string (`title="Edit"`) cannot be translated, because the check wants the tags exactly as in the English: put such text in a string of its own.

Words that a language keeps in English are listed so the check accepts them, and the people translating can see which are meant to be kept. `languages/checks/same-as-english.txt` has the terms every language keeps (Webmention, Micropub, ActivityPub, the names of services). `languages/checks/same-as-english.<locale>.txt` has the words one language writes as English does (French `Description`, German `Plugins`). `languages/glossary.csv` is the translators' glossary: one row for each recurring term (post, member, follow, publish and so on), with a note on what it means in Idno and a column for what each language calls it, so one word stands for one thing across the site. Add a term to it when a new word starts to recur.

### The review mark

Each catalogue says in its header whether someone who reads the language has checked it: `X-Idno-Review: machine` (not yet) or `reviewed`. A new catalogue starts as `machine`. The site settings list the languages marked `machine` under the language field, as "Machine translation, not yet checked by a native speaker". When a native speaker has read a language, run `php bin/console idno:translations:mark-reviewed sw_KE` (or add `--machine` to undo it) and the mark is set in every catalogue of that language. The check requires a plugin's catalogue to carry the same mark as the core's. Do not use the `fuzzy` flag for this: Idno does not show a fuzzy translation. Importing a returned review sheet never changes the mark.

### Translating and reviewing with a sheet

A spreadsheet is the way to translate and to review a language, for people who are not developers and for those who are. `idno:translations:sheet-export <locale> <file.csv>` writes one row for each sentence of Idno and of its bundled plugins, with the English, today's translation and an empty column for corrections. `idno:translations:sheet-import <locale> <file.csv>` reads a returned sheet and writes the corrections into the `.po` files, taking only the ones that pass `idno:translations:check` and listing the rest with the reason. [Reviewing a translation](reviewing.md) has the commands, the columns and what a refusal means.

### What is not translated

* **The address of a content type.** A content type's displayed name is translated, but its address is built from the English name: `/content/photo/`, the `idno-photo` class on its entries, the WebSub topic addresses and the values of the home page settings are the same in every language. Matching an address accepts the English name first, then the name in the reader's language, then the name in any shipped language, so a link shared from a page in another language still works. Do not build an address from a translated name (`getCategoryTitle()` is for display; `getCategoryTitleSlug()` is for addresses).
* **StandardSiteSync.** This bundled plugin has no catalogue and is left out of `build-lang`'s merging and of the checks (`ShippedCatalogues::NOT_TRANSLATED`): its menu item and pages stay English, and a string it shares with core, such as `Save`, takes core's translation.
* **Console plugins and themes.** Idno writes no catalogues for them; `build-lang theme:Name` makes a `.pot` template for a theme's own strings.
* **Numbers.** They are written as PHP writes them. The nine languages all use the digits 0 to 9.

## Starting a new language

To add a language to Idno itself, on a branch until it is finished (adding the code to `SiteLanguages::LOCALES` makes the site offer the language, and serve it to browsers, while its catalogues are still empty):

1. Pick its code (`it_IT`: the language, an underscore, the region) and add it to `Idno\Translation\SiteLanguages::LOCALES` with its name in its own language (`'it_IT' => 'Italiano'`). That list is what the site settings offer, and what `build-lang` and the checks read.
2. Run `php bin/console build-lang all`. It creates an empty catalogue of the language for the core and for each bundled plugin, marked `machine`.
3. Write the sheet and have it filled in: `php bin/console idno:translations:sheet-export it_IT it_IT.csv`.
4. Read the returned sheet in: `php bin/console idno:translations:sheet-import it_IT it_IT.csv`.
5. Run `php bin/console idno:translations:check it_IT --complete` until it reports no problems, and add the words the language keeps in English to `languages/checks/same-as-english.it_IT.txt`.
6. Add a column for the language to `languages/glossary.csv`, so the next person translating a term sees what the others chose.

From then on `build-lang all` keeps the catalogues in step as strings change.

Counted strings follow a fixed table (`Idno\Translation\PluralRules`): one form for Japanese, Korean, Chinese and Malay, the first form for 0 and 1 in French, and the English rule (the first form for 1 only) for every other language. Idno does not read the `Plural-Forms` line of a catalogue, so a language whose rule differs (Brazilian Portuguese counts 0 as singular; Russian, Arabic and Polish have more forms) needs its rule added to `PluralRules` first, in Idno itself.

To change a language's code (Spanish for Mexico instead of Spain, say), rename its directories and change the `Language:` line of each file. From the Idno folder:

```bash
old=es_ES new=es_MX
for dir in languages IdnoPlugins/*/languages; do
  [ -d "$dir/$old" ] && git mv "$dir/$old" "$dir/$new"
done
[ -f languages/checks/same-as-english.$old.txt ] && git mv languages/checks/same-as-english.$old.txt languages/checks/same-as-english.$new.txt
perl -pi -e "s/^\"Language: \Q$old\E\\\\n\"/\"Language: $new\\\\n\"/" languages/$new/LC_MESSAGES/*.po IdnoPlugins/*/languages/$new/LC_MESSAGES/*.po
```

Then change the code in `SiteLanguages::LOCALES` and the glossary's column heading.

## Translations outside Idno: your own plugin, or a language pack

Everything in this part is for a plugin you distribute yourself, or for a language Idno does not ship. A plugin that comes with Idno needs none of it.

### Creating the `.pot` template

The first step, after you've used ```\Idno\Core\Idno::site()->language()->_()``` to write your strings, is to generate a `.pot` template
translation file.

From the Idno project root, run (`php idno.php` works as an alias for `php bin/console`):

```bash
# Extract strings for core Idno
php bin/console build-lang core

# Extract strings for a specific plugin
php bin/console build-lang plugin:Status

# Extract strings for a specific theme
php bin/console build-lang theme:MyTheme

# Extract strings for everything (core + all plugins + all themes)
php bin/console build-lang all
```

This will parse all PHP files in the target and extract translatable strings into the appropriate ```.pot``` file: ```languages/source/idno.pot``` for core, and ```languages/DOMAIN.pot``` inside the plugin or theme, where the domain is the lower-case plugin or theme name.

The ```build-lang``` command uses PHP's built-in tokenizer to reliably find all ```->_()``` and ```->esc_()``` method calls. It also reads `t()` and `t_html()` in Twig templates (when the first argument is a string you wrote), and, in a class that extends `ContentType`, the strings of its `public $title = '...';` and `public $category_title = '...';`, which the content type translates when it is asked for them: write them as plain string literals so that translators see them.

!!! note "Note"
    You can also run ```npm run grunt -- build-lang``` from the project root, which runs ```php idno.php build-lang all```. A plugin can include its own Gruntfile with a `build-lang` task, as `IdnoPlugins/Status/Gruntfile.js` does.

!!! note "Note"
    If you have added a new translation string to Idno's core code or Twig templates, run ```php bin/console build-lang core``` to update the ```idno.pot``` file.

### Creating your translation

Open up your .POT file with a suitable tool, e.g. [poedit](https://poedit.net/), and save your .po file (and, if you like, a compiled .mo) as 
```/path/to/your/plugin/languages/*LOCALE*/LC_MESSAGES/*DOMAIN*.po|mo```, where:

* LOCALE is the locale you're writing for, e.g. pt_BR
* DOMAIN is the domain, e.g. your plugin name 'myplugin'; for Idno's own strings it is `idno`

A `.mo` file is optional: Idno reads the `.po` file, and uses the `.mo` only where there is no `.po` for that locale. The visitor's locale is matched against your catalogue in this order: the exact
locale (`fr_CA`), the language (`fr`), then the first directory named `fr_*` in sorted order. So a visitor whose browser asks for `fr`, `fr-fr` or `fr-CA` gets your `fr_FR` catalogue when that is the only French one you ship.
The exception is Traditional Chinese (`zh_TW`, `zh_HK`, `zh_MO`, `zh_Hant`, `zh_Hant_*`): it is matched only by its own directory, so a reader asking for it is shown English, not your Simplified `zh_CN` catalogue. `zh`, `zh_SG`, `zh_Hans` and `zh_Hans_*` do find `zh_CN`.
The region is normalised (`fr-fr` is `fr_FR`, `zh-hant` is `zh_Hant`). A string with no translation, or an empty one, is shown as it is in the source (English).
A `.po` entry with a plural (`msgid_plural`) is read with all its forms; see [Counted strings](#counted-strings) below. A translation that is empty, marked fuzzy or has a context (`msgctxt`) is not used: Idno has no lookup by context. A file that cannot be read is ignored, with one warning in the log.

The language of a page is chosen in this order: the signed-in member's own `language` attribute (nothing in Idno sets one yet), then the site's `language` setting (an administrator's choice in the site settings, or `language` in `config.ini`, or `IDNO_LANGUAGE`), then the first language in the browser's `Accept-Language` header that a core catalogue serves (an `en` listed before it means English; when the list holds no language Idno ships and no English, the first language in it, which a plugin's catalogue may serve), then English. On the command line it is `LANGUAGE`, then `LANG`. The language is used as a directory name, so only a locale identifier is accepted (`fr`, `fr_FR`, `zh_Hant_TW`); anything else is ignored. An `Accept-Language` header over 1000 bytes is ignored, and a locale you pass to `new Language()` yourself loses its encoding (`en_US.UTF-8` is `en_US`). A catalogue is read the first time one of its strings is needed, and only for that locale. The mail a site sends, and the work the queue worker does, are always in the site's language, never the language of whoever caused them (`Language::inLocale()`).

### Registering your translation

In your plugin, register your language by registering a new `GetTextTranslation` object, passing the domain you used and the path of your languages directory. It is registered only if there is a catalogue for the current locale.

```php
function registerTranslations()
{
    \Idno\Core\Idno::site()->language()->register(
        new \Idno\Core\GetTextTranslation(
            'myplugin',
            dirname(__FILE__) . '/languages/'
        )
    );
}
```

### A language pack: a language Idno does not ship

A folder you drop into Idno's own `languages/` is not part of the release, is lost when Idno is replaced on upgrade, and is merged and checked by the commands above as if it were. Ship a language that is not one of the nine as a plugin instead. The plugin holds the core strings in a catalogue of the `idno` domain:

```
MyLanguagePack/
  Main.php
  plugin.ini
  languages/
    it_IT/LC_MESSAGES/idno.po
```

Start the file from `languages/source/idno.pot` (Poedit, or any gettext tool), keeping the `Language:` header as the code of the directory, and register it:

```php
function registerTranslations()
{
    \Idno\Core\Idno::site()->language()->register(
        new \Idno\Core\GetTextTranslation('idno', dirname(__FILE__) . '/languages/')
    );
}
```

An administrator enables the plugin and sets `language = 'it_IT'` in `configuration/config.ini` (the site settings offer only the languages Idno ships, and show a language that is already set as an extra choice); every visitor then gets it. Without that setting, a browser's list decides: the first entry that is English or a language Idno ships wins, so `it-IT, fr;q=0.8` gets French and `it-IT, en;q=0.5` gets English; a list that holds neither gets its first language, so `it-IT` alone or `it-IT, ar` gets Italian, and `ar, it-IT` gets Arabic, which nothing translates, so English. A page in it carries `lang="it-IT"`, and its dates are in Italian when the server has `intl`. Counted strings use the rule Idno has for the language (see "Starting a new language"): Italian's is the English one.

## Using a translation

Once a string has been registered, it is possible to echo the string, and have it translated:

E.g.

```
echo \Idno\Core\Idno::site()->language()->_('This is the string to translate');
```

To substitute values into the string, pass them as an array; they are applied with `vsprintf`, e.g. `_('Hello %s', [$name])`. Use `esc_()` instead of `_()` to get the result HTML-escaped.

## Adding a translation for a language (alternative)

If you don't want to go the gettext-file route for whatever reason, you can quickly add a translation for a language in code.

In order to add a translation, you need to register a ```Translation``` object for a given language short code. To do this you need to extend ```Idno/Core/ArrayKeyTranslation``` for each language you want to translate, and then implement its ```getStrings()``` method.

It is then possible to add them all at once for each language (this way, Idno will automatically select the appropriate translation for the loaded language).

E.g.

```
\Idno\Core\Idno::site()->language()->register(new \IdnoPlugins\Example\Languages\English('en_GB'));
\Idno\Core\Idno::site()->language()->register(new \IdnoPlugins\Example\Languages\French('fr_FR'));
```
