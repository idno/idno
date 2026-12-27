<?php

declare(strict_types=1);

namespace Idno\Install;

use Idno\Templating\TemplateTranslation;
use Idno\Translation\LocaleTag;
use Idno\Translation\Message;

/**
 * The pages of the installation: each is one self-contained document (inline style and script
 * carrying the response's nonce, no image, no font and no request to anywhere else), readable at
 * 320 pixels, in light and dark, with a label for every field and its error beside it. Every value
 * that comes from a request, the server or a file is escaped here, and so is every sentence of the
 * page itself: a translation is text from a file, never markup. A password is never printed.
 *
 * Each page is drawn in the language of the translation it is given (the installer's is chosen from the
 * request: `Idno\Translation\StandaloneTranslator`), and its `<html lang>` says which.
 */
final class InstallPage
{
    public const STEPS = 4;

    /**
     * @param TemplateTranslation $t        The translation the page is drawn in
     * @param list<CheckResult>   $checks   The results of the server checks
     * @param string              $token    The installer's form token, checked when the form is posted back
     * @param string              $nonce    The nonce of the response's Content-Security-Policy, put on the page's style and script
     * @param string              $rewrite  What the browser found when it asked for a page address: 'ok', 'fail' or '' (not checked)
     * @param Message|null        $notice   A message shown at the top of the page (why the person is back at this step), or null for none
     * @param string              $uploads  What the browser found when it asked for a file in the upload folder: 'refused', 'served' or '' (not checked)
     *
     * @return string The page as one complete HTML document
     */
    public static function checks(TemplateTranslation $t, array $checks, string $token, string $nonce, string $rewrite = '', ?Message $notice = null, string $uploads = ''): string
    {
        $failed = ServerChecks::blocking($checks) || $rewrite === 'fail' || $uploads === 'served';
        $problems = count(array_filter($checks, static fn (CheckResult $c): bool => $c->state === CheckResult::FAIL)) + ($rewrite === 'fail' ? 1 : 0) + ($uploads === 'served' ? 1 : 0);
        $needsFixing = self::text($t->translate('Needs fixing'));
        $body = self::steps($t, 1) . '<h1>' . self::text($t->translate('Checking your server')) . '</h1>';
        if ($notice !== null) {
            $body .= '<p class="notice" role="alert">' . self::e($notice->translated($t)) . '</p>';
        }
        $body .= $failed
            ? '<p>' . self::text($t->plural('Idno needs a few things from this server before it can be set up. One needs fixing.', 'Idno needs a few things from this server before it can be set up. %d need fixing.', $problems)) . '</p>'
            : '<p>' . self::text($t->translate('This server can run Idno.')) . '</p>';
        $body .= '<ul class="checks">';
        foreach ($checks as $check) {
            $body .= self::check($t, $check);
        }
        $body .= '<li id="check-rewrite"' . ($rewrite === 'fail' ? '' : ' hidden') . '><span class="name">' . self::text($t->translate('Page addresses')) . '</span> <span class="state fail">' . $needsFixing . '</span>'
            . '<div class="fix"><p>' . self::text($t->translate('The web server is not passing page addresses to Idno, so only this page would work.')) . '</p>'
            . '<p>' . self::text($t->translate('On Apache this usually means .htaccess files are switched off: ask your host to allow them (the setting is called AllowOverride All), and check that the file .htaccess was uploaded with the rest of Idno (it is hidden in some file managers). On nginx or Caddy, use the sample configuration in the folder warmup/webserver-configs.')) . '</p></div></li>';
        $body .= '<li id="check-uploads"' . ($uploads === 'served' ? '' : ' hidden') . '><span class="name">' . self::text($t->translate('Uploaded files kept private')) . '</span> <span class="state fail">' . $needsFixing . '</span>'
            . '<div class="fix"><p>' . self::text($t->translate('The web server hands out the files in the folder Uploads to anyone who asks for them by their address, so a picture attached to a private post, or a site archive, could be read without signing in.')) . '</p>'
            . '<p>' . self::text($t->translate('On Apache, check that the files .htaccess and Uploads/.htaccess were uploaded with the rest of Idno and that .htaccess files are allowed (AllowOverride All). On nginx, add this inside the server block, before the other locations:')) . '</p>'
            . '<pre>' . self::e('location ^~ /Uploads/ { deny all; }') . '</pre>'
            . '<p>' . self::text($t->translate('On Caddy, use the sample configuration in docker/caddy/Caddyfile. Then check again.')) . '</p></div></li>';
        $body .= '</ul>';
        $body .= '<form method="post" action="./" id="check-form">' . self::hidden(['step' => 'check', 'token' => $token, 'rewrite' => $rewrite, 'uploads' => $uploads])
            . '<div class="actions">'
            . ($failed
                ? '<a class="button" href="./">' . self::text($t->translate('Check again')) . '</a>'
                : '<button type="submit">' . self::text($t->translate('Continue')) . '</button> <a href="./">' . self::text($t->translate('Check again')) . '</a>')
            . '</div></form>';
        $script = <<<'JS'
(function () {
  'use strict';
  var field = document.querySelector('input[name="rewrite"]');
  var item = document.getElementById('check-rewrite');
  var uploadsField = document.querySelector('input[name="uploads"]');
  var uploadsItem = document.getElementById('check-uploads');
  if (!field || !window.fetch) { return; }
  function stop(shown) {
    if (shown.hidden) {
      shown.hidden = false;
      var button = document.querySelector('#check-form button');
      if (button) { button.disabled = true; }
    }
  }
  fetch('./js/canary.js', {cache: 'no-store', credentials: 'omit'}).then(function (answer) {
    return answer.ok;
  }, function () {
    return false;
  }).then(function (ok) {
    field.value = ok ? 'ok' : 'fail';
    if (!ok) { stop(item); }
  });
  // A file of the upload folder must never be handed out: only an answer that holds the file's own marker counts as
  // served (a missing file is answered by Idno's own page).
  fetch('./%PROBE%', {cache: 'no-store', credentials: 'omit'}).then(function (answer) {
    return answer.ok ? answer.text() : '';
  }, function () {
    return '';
  }).then(function (text) {
    var served = text.indexOf('%MARKER%') !== -1;
    uploadsField.value = served ? 'served' : 'refused';
    if (served) { stop(uploadsItem); }
  });
})();
JS;
        $script = strtr($script, ['%PROBE%' => UploadFolder::PROBE, '%MARKER%' => UploadFolder::PROBE_MARKER]);

        return self::document($t, $t->translate('Checking your server'), $body, $nonce, $script);
    }

    /**
     * @param TemplateTranslation                  $t      The translation the page is drawn in
     * @param array{title: string, domain: string} $values The title and domain the form shows
     * @param array<string, Message>               $errors field => message
     * @param string                               $token  The installer's form token, checked when the form is posted back
     * @param string                               $nonce  The nonce of the response's Content-Security-Policy, put on the page's style and script
     *
     * @return string The page as one complete HTML document
     */
    public static function site(TemplateTranslation $t, array $values, array $errors, string $token, string $nonce): string
    {
        $body = self::steps($t, 2) . '<h1>' . self::text($t->translate('Your site')) . '</h1>' . self::summary($t, $errors)
            . '<form method="post" action="./">' . self::hidden(['step' => 'site', 'token' => $token])
            . self::field($t, 'title', $t->translate('Site name'), $t->translate('Shown at the top of every page. You can change it later.'), $values['title'], $errors, ['maxlength' => '100', 'autocomplete' => 'off', 'required' => ''])
            . self::field($t, 'domain', $t->translate('Domain'), $t->translate('The domain people will use to reach this site, without https:// in front. Idno read it from this page\'s address: check that it is right.'), $values['domain'], $errors, ['autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'required' => ''])
            . '<div class="actions"><button type="submit">' . self::text($t->translate('Continue')) . '</button> <a href="./">' . self::text($t->translate('Back')) . '</a></div></form>';

        return self::document($t, $t->translate('Your site'), $body, $nonce);
    }

    /**
     * @param TemplateTranslation $t The translation the page is drawn in
     * @param array{title: string, domain: string, database: string, mysql_name: string, mysql_user: string, mysql_host: string} $values
     *        What the form shows: the site's title and domain, the database choice, and the MySQL database name, user and server
     * @param array<string, Message>           $errors    field => message
     * @param array{sqlite: bool, mysql: bool} $available Which choices this server can offer
     * @param bool                             $existing  Whether the chosen database already holds an Idno site (asks for the confirmation)
     * @param string                           $token     The installer's form token, checked when the form is posted back
     * @param string                           $nonce     The nonce of the response's Content-Security-Policy, put on the page's style and script
     * @param bool                             $codeAsked Whether the code from the server is asked for (an earlier site's signs, or adopting one)
     *
     * @return string The page as one complete HTML document
     */
    public static function database(TemplateTranslation $t, array $values, array $errors, array $available, bool $existing, string $token, string $nonce, bool $codeAsked = false): string
    {
        $sqlite = $values['database'] === 'sqlite';
        $body = self::steps($t, 3) . '<h1>' . self::text($t->translate('Where should Idno keep your site?')) . '</h1>' . self::summary($t, $errors)
            . '<form method="post" action="./">' . self::hidden(['step' => 'database', 'token' => $token, 'title' => $values['title']] + ($codeAsked ? [] : ['domain' => $values['domain']]))
            . '<fieldset><legend>' . self::text($t->translate('Everything you post is kept in a database. Uploaded pictures and files are kept in the folder Uploads.')) . '</legend>';
        $body .= '<label class="choice"><input type="radio" name="database" value="sqlite"' . ($sqlite ? ' checked' : '') . ($available['sqlite'] ? '' : ' disabled') . '>'
            . '<span><strong>' . self::text($t->translate('A file on this server (SQLite)')) . '</strong><span>' . self::text($t->translate('The simple choice: nothing else to set up. Right for a personal site or a small group.'))
            . ($available['sqlite'] ? '' : ' ' . self::text($t->translate('Not available here: the folder data cannot be written to, or PHP\'s SQLite extension is missing.'))) . '</span></span></label>';
        $body .= '<label class="choice"><input type="radio" name="database" value="mysql"' . ($sqlite ? '' : ' checked') . ($available['mysql'] ? '' : ' disabled') . '>'
            . '<span><strong>' . self::text($t->translate('A MySQL or MariaDB database')) . '</strong><span>' . self::text($t->translate('For a busy site, or if your host has already given you a database. You will need its name, user and password.'))
            . ($available['mysql'] ? '' : ' ' . self::text($t->translate('Not available here: PHP\'s MySQL extension (pdo_mysql) is missing.'))) . '</span></span></label></fieldset>';
        $body .= '<div id="mysql-fields" class="needs-mysql' . ($sqlite ? ' off' : '') . '">'
            . '<p>' . self::text($t->translate('Create the database first, in your hosting control panel (often called "MySQL databases"), with a user that has all privileges on it.')) . '</p>'
            . self::field($t, 'mysql_name', $t->translate('Database name'), '', $values['mysql_name'], $errors, ['autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false'])
            . self::field($t, 'mysql_user', $t->translate('Database user'), '', $values['mysql_user'], $errors, ['autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false'])
            . self::field($t, 'mysql_pass', $t->translate('Database password'), '', '', $errors, ['type' => 'password', 'autocomplete' => 'off'])
            . self::field($t, 'mysql_host', $t->translate('Database server'), $t->translate('Almost always localhost. Your hosting control panel says if it is something else.'), $values['mysql_host'] === '' ? 'localhost' : $values['mysql_host'], $errors, ['autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false'])
            . '</div>';
        if ($codeAsked) {
            // Setting up a site where an earlier one was writes its address: it is shown here, beside the code from the server, for the person to confirm.
            $body .= self::field($t, 'install_code', $t->translate('Code from the server'), $t->translate('The code in the file %s in Idno\'s folder. It is not shown anywhere else.', [InstallCode::relativePath()]), '', $errors, ['autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'required' => ''])
                . self::field($t, 'domain', $t->translate('The site\'s address'), $t->translate('The domain people use to reach the site, without https:// in front. It is written to the configuration: check that it is right.'), $values['domain'], $errors, ['autocomplete' => 'off', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'required' => ''])
                . ($existing ? '<label class="check"><input type="checkbox" name="use_existing" value="1"> ' . self::text($t->translate('Use the Idno site that is already in this database. Nothing in it is replaced; if it is from an older version of Idno it is upgraded, and its own accounts sign in as before.')) . '</label>' : '');
        }
        $body .= '<div class="actions"><button type="submit">' . self::text($t->translate('Save and set up the site')) . '</button> <button type="submit" name="back" value="1" class="link" formnovalidate>' . self::text($t->translate('Back')) . '</button></div></form>';
        $script = <<<'JS'
(function () {
  'use strict';
  var fields = document.getElementById('mysql-fields');
  var radios = document.querySelectorAll('input[name="database"]');
  function show() {
    var mysql = document.querySelector('input[name="database"][value="mysql"]').checked;
    fields.classList.toggle('off', !mysql);
  }
  for (var i = 0; i < radios.length; i++) { radios[i].addEventListener('change', show); }
  show();
})();
JS;

        return self::document($t, $t->translate('Where should Idno keep your site?'), $body, $nonce, $script);
    }

    /**
     * @param TemplateTranslation                                $t       The translation the page is drawn in
     * @param array{name: string, handle: string, email: string} $values  The name, username and email address the form shows
     * @param array<string, Message>                             $errors  field => message
     * @param string                                             $field   The installer's form token, carried in the form's hidden `token` field
     * @param string                                             $action  The address the form is posted to
     * @param string                                             $siteUrl The site's address, for the hint of the username
     * @param string                                             $nonce   The nonce of the response's Content-Security-Policy, put on the page's style and script
     *
     * @return string The page as one complete HTML document
     */
    public static function account(TemplateTranslation $t, array $values, array $errors, string $field, string $action, string $siteUrl, string $nonce): string
    {
        $body = self::steps($t, 4) . '<h1>' . self::text($t->translate('Create your account')) . '</h1><p>' . self::text($t->translate('This is the administrator account: the one that runs the site.')) . '</p>' . self::summary($t, $errors)
            . '<form method="post" action="' . self::e($action) . '">' . self::hidden(['token' => $field])
            . self::field($t, 'name', $t->translate('Your name'), '', $values['name'], $errors, ['autocomplete' => 'name', 'maxlength' => '100'])
            . self::field($t, 'handle', $t->translate('Username'), $t->translate('Letters, numbers and underscores. It becomes your profile address: %s', [$siteUrl . 'profile/' . ($values['handle'] === '' ? 'username' : strtolower($values['handle']))]), $values['handle'], $errors, ['autocomplete' => 'username', 'autocapitalize' => 'none', 'spellcheck' => 'false', 'maxlength' => '32', 'required' => ''])
            . self::field($t, 'email', $t->translate('Email address'), $t->translate('Used to reset your password and as the sender of the site\'s mail. Not shown publicly.'), $values['email'], $errors, ['type' => 'email', 'autocomplete' => 'email', 'required' => ''])
            . self::field($t, 'password', $t->translate('Password'), $t->translate('At least %d characters. A few unrelated words work well.', [AdministratorDetails::PASSWORD_LENGTH]), '', $errors, ['type' => 'password', 'autocomplete' => 'new-password', 'required' => '', 'minlength' => (string) AdministratorDetails::PASSWORD_LENGTH])
            . self::field($t, 'password2', $t->translate('Password again'), '', '', $errors, ['type' => 'password', 'autocomplete' => 'new-password', 'required' => ''])
            . '<p id="show-passwords" hidden><label class="check"><input type="checkbox" id="show-passwords-box"> ' . self::text($t->translate('Show passwords')) . '</label></p>'
            . '<div class="actions"><button type="submit">' . self::text($t->translate('Create account')) . '</button></div></form>';
        $script = <<<'JS'
(function () {
  'use strict';
  var row = document.getElementById('show-passwords');
  var box = document.getElementById('show-passwords-box');
  row.hidden = false;
  box.addEventListener('change', function () {
    var fields = [document.getElementById('field-password'), document.getElementById('field-password2')];
    for (var i = 0; i < fields.length; i++) { fields[i].type = box.checked ? 'text' : 'password'; }
  });
})();
JS;

        return self::document($t, $t->translate('Create your account'), $body, $nonce, $script);
    }

    /**
     * What everyone but the person installing sees between the settings being saved and the
     * administrator existing.
     *
     * @param TemplateTranslation $t     The translation the page is drawn in
     * @param string              $nonce The nonce of the response's Content-Security-Policy, put on the page's style
     *
     * @return string The page as one complete HTML document
     */
    public static function pending(TemplateTranslation $t, string $nonce): string
    {
        return self::document(
            $t,
            $t->translate('This site is being set up'),
            '<h1>' . self::text($t->translate('This site is being set up')) . '</h1><p>' . self::text($t->translate('It is not ready yet. Please come back later.')) . '</p>'
            . '<p>' . self::text($t->translate('If you are the person setting it up: go back to the browser you started in and open this address again. If that is not possible, run this on the server, in the folder Idno is in, and open the link it prints:')) . '</p>'
            . '<pre>php bin/console idno:setup:link</pre>',
            $nonce
        );
    }

    /**
     * For a site whose configuration file exists and cannot be read: it is installed, and never
     * offered the installer.
     *
     * @param TemplateTranslation $t     The translation the page is drawn in
     * @param string              $nonce The nonce of the response's Content-Security-Policy, put on the page's style
     *
     * @return string The page as one complete HTML document
     */
    public static function unreadableConfiguration(TemplateTranslation $t, string $nonce): string
    {
        return self::document(
            $t,
            $t->translate('Idno cannot read its settings'),
            '<h1>' . self::text($t->translate('Idno cannot read its settings')) . '</h1><p>' . self::text($t->translate('This site has a configuration file, but the web server is not allowed to read it, or it is empty.')) . '</p>'
            . '<p>' . self::text($t->translate('In your hosting file manager, open the permissions of the file config.ini in the folder configuration and allow the owner and the group to read it (often shown as 640 or 644). Or, from a terminal in the folder Idno is in, run this command, replacing www-data with the user your web server runs as:')) . '</p>'
            . '<pre>chown www-data configuration/config.ini</pre>',
            $nonce
        );
    }

    /**
     * The `Content-Security-Policy` header the installer's pages are sent with: nothing loads from anywhere except the
     * page's own styles and script (named by the nonce), requests to the site itself and forms that post back to it.
     *
     * @param string $nonce The nonce the page's style and script carry
     *
     * @return string The header's value
     */
    public static function contentSecurityPolicy(string $nonce): string
    {
        return "default-src 'none'; style-src 'nonce-" . $nonce . "'; script-src 'nonce-" . $nonce . "'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'";
    }

    /**
     * Escapes text for use inside HTML, in an element or in a quoted attribute.
     *
     * @param string $text The text to escape
     *
     * @return string The text with `&`, `<`, `>` and both quotes made safe
     */
    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * A sentence of the page as the content of an element: `<`, `>` and `&` are escaped, a quote is not (it means nothing there, and the
     * English page's bytes stay as they were). Never for a value in an attribute: that is e().
     *
     * @param string $text The sentence to escape
     *
     * @return string The sentence with `&`, `<` and `>` escaped
     */
    private static function text(string $text): string
    {
        return htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** The "Set up Idno, Step n of N" line that heads a step's page. */
    private static function steps(TemplateTranslation $t, int $step): string
    {
        return '<p class="steps">' . self::text($t->translate('Set up Idno')) . ' &middot; ' . self::text($t->translate('Step %d of %d', [$step, self::STEPS])) . '</p>';
    }

    /** One item of the checks list: the check's title and state, and for a check that is not OK what it means, how to fix it and the command to run. */
    private static function check(TemplateTranslation $t, CheckResult $check): string
    {
        $label = match ($check->state) {
            CheckResult::OK => $t->translate('OK'),
            CheckResult::FAIL => $t->translate('Needs fixing'),
            default => $t->translate('Worth knowing'),
        };
        $html = '<li><span class="name">' . self::e($check->title->translated($t)) . '</span> <span class="state ' . self::e($check->state) . '">' . self::text($label) . '</span>';
        if ($check->state !== CheckResult::OK && $check->meaning !== null) {
            $html .= '<div class="' . ($check->state === CheckResult::FAIL ? 'fix' : 'warning') . '"><p>' . self::e($check->meaning->translated($t)) . '</p>'
                . ($check->fix === null ? '' : '<p>' . self::e($check->fix->translated($t)) . '</p>')
                . ($check->command === '' ? '' : '<pre>' . self::e($check->command) . '</pre>')
                . '</div>';
        }

        return $html . '</li>';
    }

    /**
     * @param TemplateTranslation    $t      The translation the page is drawn in
     * @param array<string, Message> $errors field => message
     *
     * @return string The box listing what needs another look, or the empty string when there are no errors
     */
    private static function summary(TemplateTranslation $t, array $errors): string
    {
        if ($errors === []) {
            return '';
        }
        $html = '<div class="errors" role="alert"><p>' . self::text($t->plural('One thing needs another look:', 'A few things need another look:', count($errors))) . '</p><ul>';
        foreach ($errors as $message) {
            $html .= '<li>' . self::e($message->translated($t)) . '</li>';
        }

        return $html . '</ul></div>';
    }

    /**
     * @param array<string, string> $values The fields to carry forward, by name
     *
     * @return string One hidden input for each field
     */
    private static function hidden(array $values): string
    {
        $html = '';
        foreach ($values as $name => $value) {
            $html .= '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
        }

        return $html;
    }

    /**
     * @param TemplateTranslation    $t          The translation the error message is drawn in
     * @param string                 $name       The field's name, also the key of its error and the base of its id (`field-<name>`)
     * @param string                 $label      The text of the field's label
     * @param string                 $hint       Help shown under the label; empty for none
     * @param string                 $value      The value the input starts with (never printed for a password input)
     * @param array<string, Message> $errors     field => message
     * @param array<string, string>  $attributes The HTML attributes of the input, by name
     *
     * @return string The field: its label, hint, error and input
     */
    private static function field(TemplateTranslation $t, string $name, string $label, string $hint, string $value, array $errors, array $attributes = []): string
    {
        $id = 'field-' . $name;
        $described = [];
        $html = '<div class="field"><label for="' . $id . '">' . self::e($label) . '</label>';
        if ($hint !== '') {
            $html .= '<p class="hint" id="' . $id . '-hint">' . self::e($hint) . '</p>';
            $described[] = $id . '-hint';
        }
        if (isset($errors[$name])) {
            $html .= '<p class="error" id="' . $id . '-error">' . self::e($errors[$name]->translated($t)) . '</p>';
            $described[] = $id . '-error';
        }
        $attributes += ['type' => 'text'];
        $html .= '<input id="' . $id . '" name="' . self::e($name) . '"';
        if ($attributes['type'] !== 'password') {
            $html .= ' value="' . self::e($value) . '"';
        }
        foreach ($attributes as $attribute => $content) {
            $html .= ' ' . self::e($attribute) . ($content === '' ? '' : '="' . self::e($content) . '"');
        }
        if ($described !== []) {
            $html .= ' aria-describedby="' . implode(' ', $described) . '"';
        }
        if (isset($errors[$name])) {
            $html .= ' aria-invalid="true"';
        }

        return $html . '></div>';
    }

    /**
     * The `lang` of a page: the locale of the translation (`en` for any English one), as a language tag. That is the locale the request asked
     * for once it is known to be a locale and a catalogue of its language, with something in it, is there; English when none is.
     *
     * @param TemplateTranslation $t The translation the page is drawn in
     *
     * @return string The language tag for the page's `lang` attribute
     */
    private static function language(TemplateTranslation $t): string
    {
        $locale = $t->locale();

        return explode('_', $locale, 2)[0] === 'en' ? 'en' : LocaleTag::bcp47($locale);
    }

    /**
     * The whole page: the head (character set, no-index, the style and the script, which carry the nonce), the body, then the script that
     * makes a form send once, followed by `$script`.
     */
    private static function document(TemplateTranslation $t, string $title, string $body, string $nonce, string $script = ''): string
    {
        return '<!doctype html><html lang="' . self::e(self::language($t)) . '"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>' . self::e($title) . ' &middot; Idno</title>'
            . '<style nonce="' . self::e($nonce) . '">' . self::STYLE . '</style>'
            . '<script nonce="' . self::e($nonce) . '">document.documentElement.className="js";</script>'
            . '</head><body><main>' . $body . '</main>'
            . '<script nonce="' . self::e($nonce) . '">' . self::ONCE . $script . '</script>'
            . '</body></html>' . "\n";
    }

    /** A form is sent once: a second click while the first submission is on its way does nothing. */
    private const ONCE = <<<'JS'
(function () {
  'use strict';
  var forms = document.querySelectorAll('form');
  for (var i = 0; i < forms.length; i++) {
    forms[i].addEventListener('submit', function (event) {
      if (this.getAttribute('data-sent')) { event.preventDefault(); return; }
      this.setAttribute('data-sent', '1');
    });
  }
  window.addEventListener('pageshow', function () {
    for (var j = 0; j < forms.length; j++) { forms[j].removeAttribute('data-sent'); }
  });
})();
JS;

    private const STYLE = <<<'CSS'
:root{color-scheme:light dark;--bg:#ffffff;--fg:#1b1b1b;--muted:#4a4a4a;--line:#c8c8c8;--field:#ffffff;--warn-bg:#fff4d6;--warn-fg:#3d2c00;--err-bg:#fde8e8;--err-fg:#6b0f0f;--ok:#17633a;--button:#1f4fa3;--button-fg:#ffffff}
@media (prefers-color-scheme: dark){:root{--bg:#141414;--fg:#ececec;--muted:#c4c4c4;--line:#5a5a5a;--field:#1d1d1d;--warn-bg:#3a2e0c;--warn-fg:#ffe7a6;--err-bg:#3d1414;--err-fg:#ffd2d2;--ok:#8fd9ad;--button:#8fb4ff;--button-fg:#0d1a33}}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--fg);font:1rem/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
main{max-width:40rem;margin:0 auto;padding:2rem 1rem 4rem}
h1{font-size:1.5rem;line-height:1.25;margin:0 0 1rem}
p{margin:0 0 1rem}
.steps{font-size:.875rem;color:var(--muted);margin:0 0 .25rem}
.checks{list-style:none;margin:0 0 1.5rem;padding:0;border-top:1px solid var(--line)}
.checks li{padding:.7rem 0;border-bottom:1px solid var(--line)}
.checks li[hidden]{display:none}
.name{font-weight:600}
.state{font-weight:600;white-space:nowrap}
.state.ok{color:var(--ok)}
.state.fail{color:var(--err-fg)}
.state.warn{color:var(--warn-fg)}
.fix,.errors{background:var(--err-bg);color:var(--err-fg);padding:.75rem 1rem;border-radius:.25rem;margin:.5rem 0 0;overflow-wrap:anywhere}
.warning,.notice{background:var(--warn-bg);color:var(--warn-fg);padding:.75rem 1rem;border-radius:.25rem;margin:.5rem 0 0;overflow-wrap:anywhere}
.errors,.notice{margin:0 0 1rem}
.fix p:last-child,.warning p:last-child,.errors ul{margin-bottom:0}
.errors ul{padding-left:1.25rem}
code,pre{font:.9rem ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
pre{margin:.5rem 0 1rem;white-space:pre-wrap;overflow-wrap:anywhere;background:rgba(127,127,127,.18);padding:.5rem .6rem;border-radius:.25rem}
.fix pre,.warning pre{margin-bottom:0}
.field{margin:0 0 1rem}
label{display:block;font-weight:600;margin:0 0 .25rem}
.hint{color:var(--muted);font-size:.9rem;margin:0 0 .25rem;overflow-wrap:anywhere}
.error{color:var(--err-fg);font-weight:600;font-size:.9rem;margin:0 0 .25rem}
input[type=text],input[type=email],input[type=password]{font:inherit;width:100%;padding:.55rem .65rem;border:1px solid var(--line);border-radius:.25rem;background:var(--field);color:var(--fg)}
input[aria-invalid=true]{border-color:var(--err-fg);border-width:2px}
fieldset{border:0;padding:0;margin:0 0 1rem;min-width:0}
legend{padding:0;margin:0 0 .75rem}
.choice{display:flex;gap:.75rem;align-items:flex-start;border:1px solid var(--line);border-radius:.4rem;padding:.8rem 1rem;margin:0 0 .6rem;font-weight:400}
.choice input{margin-top:.35rem}
.choice strong{display:block}
.choice span span{color:var(--muted);font-size:.92rem}
.choice:has(input:checked){border-color:var(--button);box-shadow:0 0 0 1px var(--button)}
.check{font-weight:400;display:flex;gap:.6rem;align-items:flex-start;margin:0 0 1rem}
.check input{margin-top:.35rem}
.js .needs-mysql.off{display:none}
.actions{margin-top:1.5rem;display:flex;gap:1rem;flex-wrap:wrap;align-items:center}
button,.button{font:inherit;padding:.6rem 1.1rem;border:0;border-radius:.25rem;background:var(--button);color:var(--button-fg);cursor:pointer;text-decoration:none;display:inline-block}
button[disabled]{opacity:.5;cursor:not-allowed}
button.link{background:none;color:var(--button);padding:0;text-decoration:underline}
a{color:var(--button)}
a:focus-visible,button:focus-visible,input:focus-visible{outline:3px solid var(--fg);outline-offset:2px}
CSS;
}
