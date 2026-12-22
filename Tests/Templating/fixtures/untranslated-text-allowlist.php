<?php

declare(strict_types=1);

/**
 * The words of a built-in template that are shown as written and are not translated: for each file (project-relative) the run of
 * letters and the reason it needs no translation. Only the names of products, formats and standards, and abbreviations that
 * are the same in every language, belong here; a label, a sentence or a button never does (it goes through `t()`, `t_html()` or
 * `t_plural()`). Tests\Templating\UntranslatedTemplateTextTest fails for a word of a template that is neither translated nor
 * listed, and for an entry that matches none.
 *
 * @return array<string, array<string, string>> file => (word => reason)
 */
return [
    'IdnoPlugins/Event/templates/default/entity/Event.html.twig' => [
        'Google' => 'the name of a calendar service in the "Add to calendar" menu',
        'Calendar' => 'the name of a calendar service in the "Add to calendar" menu',
        'Apple' => 'the name of a calendar service in the "Add to calendar" menu',
        'Outlook' => 'the name of a calendar service in the "Add to calendar" menu',
        'com' => 'the name of a calendar service in the "Add to calendar" menu',
        'Microsoft' => 'the name of a calendar service in the "Add to calendar" menu',
        'Yahoo' => 'the name of a calendar service in the "Add to calendar" menu',
    ],
    'templates/default/admin/email.html.twig' => [
        'smtp' => 'part of the host name `smtp.example.com`, the example in the mail server field',
        'example' => 'part of the host name `smtp.example.com`, the example in the mail server field',
        'com' => 'part of the host name `smtp.example.com`, the example in the mail server field',
    ],
    'IdnoPlugins/Video/templates/default/video/admin.html.twig' => [
        'tube' => 'part of the host name `tube.example.org`, the example in the blocked hosts field',
        'example' => 'part of the host name `tube.example.org`, the example in the blocked hosts field',
        'org' => 'part of the host name `tube.example.org`, the example in the blocked hosts field',
    ],
    'IdnoPlugins/Atmosphere/templates/default/atmosphere/account/settings.html.twig' => [
        'yourname' => 'part of the handle `yourname.bsky.social`, the example in the handle field',
        'bsky' => 'part of the handle `yourname.bsky.social`, the example in the handle field',
        'social' => 'part of the handle `yourname.bsky.social`, the example in the handle field',
    ],
    'IdnoPlugins/Checkin/templates/default/entity/Checkin/edit.html.twig' => [
        'OpenStreetMap' => 'the name of the map data\'s source, in the credit its licence asks for',
    ],
    'templates/default/account/settings/tools.html.twig' => [
        'API' => 'an abbreviation that reads the same in every language, as the heading of the section that shows the API key',
    ],
    'templates/default/content/embed.html.twig' => [
        'loading' => 'the placeholder text of Instagram\'s own embed code, which the service replaces',
    ],
    'templates/default/forms/output/timezones.html.twig' => [
        'GMT' => 'the name of the time standard a zone\'s offset is given from',
    ],
    'templates/default/txt/robots.html.twig' => [
        'User' => 'part of `User-agent`, a keyword of the robots.txt protocol',
        'agent' => 'part of `User-agent`, a keyword of the robots.txt protocol',
        'Disallow' => 'a keyword of the robots.txt protocol',
    ],
];
