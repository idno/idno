# Choosing your site's language

Idno comes in ten languages: English and nine translations. As an administrator you can show the whole site in one of them, or let each visitor's browser choose.

## Where to choose

Sign in as an administrator, open **Administration**, and on the **Site Settings** page (`/admin/` on your site) find **Site language**, just below the site name and summary. Pick a language and save the page.

| Choice | What visitors see |
|---|---|
| **Each visitor's own language** | Every visitor gets the first language in their browser's list of languages that Idno has. A visitor whose browser lists only languages Idno does not have, or lists English first, sees English. This is what a site does until you choose something else. |
| **English**, **Kiswahili**, **Español**, and so on | Everyone sees that language, whatever their browser asks for. |

To keep the whole site in English, choose **English**.

A visitor who reads Traditional Chinese is not shown Simplified Chinese: Idno does not have a Traditional translation yet, so that visitor gets the next language in their browser's list that Idno has, or English.

## The nine languages

| Name in its own language | In English |
|---|---|
| Kiswahili | Swahili (Kenya) |
| Español | Spanish |
| Français | French |
| Deutsch | German |
| Nederlands | Dutch |
| 日本語 | Japanese |
| 한국어 | Korean |
| 简体中文 | Chinese, Simplified |
| Bahasa Melayu | Malay |

The list in the settings shows each language by its own name, so that someone who reads it can find it.

## What the site language changes

* Every page, the menus, forms, buttons and messages.
* Feeds, and the language a feed reader is told the site is in.
* Email the site sends (sign-in links, password resets, invitations). A mail is always written in the site's language, not the language of the person whose action caused it.
* The words the site writes when it sends something to other sites, such as the text of a check-in or the summary of a webmention.
* Dates that a person reads: the month names and their order follow the language. Dates use PHP's `intl` extension for this; see "Dates" below.

## What it does not change

* What your members write. Posts, comments and profiles stay in the language they were written in.
* The addresses of your pages. A content type's address is the same in every language (`/content/photo/`), so links, feeds and bookmarks keep working when the language changes.
* Plugins that have no translation. A plugin shows its own words in English until its author translates them. The plugins that come with Idno are translated, except the StandardSiteSync plugin.
* A member's own choice. Members cannot choose a language for themselves yet; there is no such setting on the account pages.
* The command line. The commands you run in a terminal answer in the language of the terminal.

## Translated by machine

Under the field, Idno names the languages with this note:

> Machine translation, not yet checked by a native speaker: Kiswahili, Español, ...

It means what it says. A computer program wrote those translations and a person who speaks the language as their own has not yet read them. They are meant to be useful and can still be stiff, odd or wrong in places. A language drops off that list when a native speaker has gone through it.

If you read one of these languages, you can help, and you do not need to be a developer. Reviewers get a spreadsheet with every sentence in Idno, the English beside today's translation, and a column to write corrections in. Fill it in with any spreadsheet program and send it back to whoever shared it, or ask for one by opening an issue on [the project's GitHub page](https://github.com/idno/idno/issues). [Reviewing a translation](../developers/languages/reviewing.md) explains each step.

## Setting the language in a file

A site's language can also be set where the administrator cannot change it. In `configuration/config.ini`:

    language = 'sw_KE'

or in the environment of the web server:

    IDNO_LANGUAGE=sw_KE

The value is a language code: `sw_KE`, `es_ES`, `fr_FR`, `de_DE`, `nl_NL`, `ja_JP`, `ko_KR`, `zh_CN`, `ms_MY`, or `en_US` for English. When the file or the environment sets it, the field on the Site Settings page is greyed out and says that the configuration wins. Change the line, or remove it to give the choice back to the settings page. A code that Idno has no translation for shows English, and a value that is not a language code is ignored.

## Dates

Month names and the order of day, month and year follow the site's language when the server has PHP's `intl` extension. Without it, every date is written in English, whatever the language, and the field says so: "Dates are shown in English: this server's PHP has no intl extension." Ask your host to turn `intl` on (it is a standard PHP extension), or install it as your system's PHP package for `intl`. See [System requirements](requirements.md).

## Upgrading

A site that set `language` in `config.ini` before sees more of its pages change than it did; see [Upgrading Idno](upgrade.md#a-language-set-in-the-configuration-now-applies-to-every-page).
