<?php

declare(strict_types=1);

namespace Idno\Http\Controller;

use Idno\Http\Controller\Admin\MailSettings;
use Idno\Http\Page\PageContext;
use Idno\Http\Page\PageRenderer;
use Idno\Http\Page\SessionMessages;
use Idno\Http\Page\SiteAddresses;
use Idno\Http\Page\SitePage;
use Idno\Mail\MailSettingsInput;
use Idno\Templating\TemplateTranslation;
use Idno\Translation\TranslatedText;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The administration pages for the site's mail: the email settings form and the test mail. The class asks for an administrator, and a save for the form
 * token, before an action runs, so nothing here checks who is asking (a browser session: a signed API request is never one). Each is a settings page, so its
 * Markdown form is a title and one line and a JSONP request is answered as HTML. The form that reads and the form that saves are two actions on one
 * address, the one that reads declared first; the test mail is a POST only.
 *
 * The stored SMTP password is never printed and is no variable of any page: the form has only whether there is one, an empty password field means "keep the
 * one you have", a typed one replaces it and a request to remove it (or a form with no user name, which has nothing to sign in as) clears it. The form
 * is drawn on a copy of the page's template (`PageRenderer::templateOnACopy()`), so neither the stored user name nor any value of the form is a variable of
 * the page, which the JSON and JSONP output of a page prints. Every field is read as text: a field sent as an array is an empty one and a message beside
 * the field, never an error page. A form with a wrong value is not saved and is drawn again at 400 with a message for each field that is wrong.
 *
 * What the pages ask the site is the interface `MailSettings`, so the controller is built and tested without the legacy application.
 */
#[AsController]
#[IsGranted('ROLE_ADMIN')]
final class MailSettingsController
{
    /** Takes the services the mail settings pages draw with and ask the site: the mail settings, messages and addresses. */
    public function __construct(
        private readonly PageRenderer $renderer,
        private readonly MailSettings $mail,
        private readonly TemplateTranslation $translation,
        private readonly SessionMessages $messages,
        private readonly SiteAddresses $addresses,
    )
    {
    }

    /**
     * The form, with what is stored.
     *
     * @param PageContext $page The request being answered
     * @return Response The form, as the site's page
     */
    #[Route('/{lead}admin/email{slash}', name: 'idno_admin_email', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['GET', 'HEAD', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Email', settingsPage: true)]
    public function form(PageContext $page): Response
    {
        return $this->draw($page, $this->mail->storedValues(), []);
    }

    /**
     * The form drawn with its values and what is wrong with each field.
     *
     * @param PageContext $page The request being answered
     * @param array<string, string> $values the form's fields, by name
     * @param array<string, string> $errors by field name
     * @param int $status The HTTP status the page is drawn with
     * @return Response The form, as the site's page
     */
    private function draw(PageContext $page, array $values, array $errors, int $status = 200): Response
    {
        return $this->renderer->page($page, [
            'title' => $this->translation->translate('Email'),
            'body' => $this->renderer->templateOnACopy('admin/email', [
                'values' => $values,
                'errors' => $errors,
                'has_password' => $this->mail->hasPassword(),
                'configured' => $this->mail->isConfigured(),
                'sender' => $this->mail->sender(),
                'test_to' => $this->mail->currentMemberEmail(),
                'fixed' => $this->mail->fixedSettings(),
            ]),
        ], $status);
    }

    /**
     * What is wrong with a field, in words.
     *
     * @param string $code What is wrong, one of the `MailSettingsInput` codes (an unknown code gets the message for a bad email address)
     * @return string The sentence for the visitor, translated
     */
    private function sentence(string $code): string
    {
        return match ($code) {
            MailSettingsInput::HOST => $this->translation->translate('Enter the name of the mail server only, such as smtp.example.com: no "https://" and no port.'),
            MailSettingsInput::PORT => $this->translation->translate('The port is a number between 1 and 65535. Mail services usually use 587 or 465.'),
            MailSettingsInput::FROM_REQUIRED => $this->translation->translate('Enter the address mail is sent from.'),
            MailSettingsInput::NAME_TOO_LONG => $this->translation->translate('Keep the name under 100 characters.'),
            default => $this->translation->translate("That doesn't look like an email address."),
        };
    }

    /**
     * Saves the form, or draws it again at 400 with a message beside each field that is wrong and nothing stored. A saved form goes back to the page, at the
     * test mail.
     *
     * @param PageContext $page The request being answered, whose fields are the submitted form
     * @return Response The form drawn again at 400 when a field is wrong, otherwise a redirect back to the page
     */
    #[Route('/{lead}admin/email{slash}', name: 'idno_admin_email_save', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\Email', settingsPage: true, methods: ['POST'])]
    public function save(PageContext $page): Response
    {
        $input = [];
        foreach (MailSettingsInput::FIELDS as $field) {
            $input[$field] = $page->text($field);
        }
        [$values, $codes] = MailSettingsInput::validate($input);

        if ($codes !== []) {
            $errors = [];
            foreach ($codes as $field => $code) {
                $errors[$field] = $this->sentence($code);
            }
            $this->messages->addError($this->translation->translate('The email settings were not saved. Check the marked fields.'));

            return $this->draw($page, $values, $errors, 400);
        }

        // The password is never shown, so an empty field means "keep the one you have"; only spaces is no password
        $password = $page->text('smtp_password');
        $remove = $page->text('smtp_password_remove');
        if (trim($password) !== '') {
            $saved = $this->mail->save($values, $password, false);
        } elseif (($remove !== '' && $remove !== '0') || $values['smtp_username'] === '') {
            $saved = $this->mail->save($values, '', true);
        } else {
            $saved = $this->mail->save($values, '', false);
        }
        if (!$saved) {
            $this->messages->addError($this->translation->translate('The email settings could not be saved.'));

            return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/email');
        }
        $this->messages->add($this->translation->translate('The email settings were saved. Send a test email to check them.'));

        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/email#test');
    }

    /**
     * Sends a test mail to the address typed with the stored settings and returns to the form, which shows how it went. A failure says why in a fixed sentence,
     * never a user name, a password or an exception's own text.
     *
     * @param PageContext $page The request being answered, whose `to_email` field is where the test mail goes
     * @return Response A redirect to the form's test section, which shows how it went
     */
    #[Route('/{lead}admin/emailtest{slash}', name: 'idno_admin_emailtest', requirements: ['lead' => '/?', 'slash' => '/?'], defaults: ['lead' => '', 'slash' => ''], methods: ['POST', 'OPTIONS'])]
    #[SitePage(name: 'Idno\Pages\Admin\EmailTest', settingsPage: true, methods: ['POST'])]
    public function sendTest(PageContext $page): Response
    {
        $to = trim($page->text('to_email'));

        if (filter_var($to, FILTER_VALIDATE_EMAIL) === false) {
            $this->messages->addError($this->translation->translate('Enter the email address to send the test to.'));
        } else {
            $result = $this->mail->sendTest($to);
            if ($result->sent) {
                $this->messages->add($this->escaped('The mail server accepted a test email for %s. Check that it arrives, and that it is not in the spam folder.', [$to]));
            } elseif ($result->threw) {
                $this->messages->addError(htmlspecialchars($result->explanation, ENT_QUOTES));
            } else {
                $this->messages->addError($this->escaped('The test email to %s was not sent. %s', [$to, $result->explanation]));
            }
        }

        return $this->renderer->redirect($page, $this->addresses->configuredUrl() . 'admin/email#test');
    }

    /**
     * A translated sentence with values in it, as markup: whatever a person or a mail server supplied is escaped.
     *
     * @param string $text The sentence to translate, with `%s` where the values go
     * @param list<string> $values what the translated sentence's placeholders are filled with, in order
     * @return string The translated sentence with the values filled in, HTML-escaped
     */
    private function escaped(#[TranslatedText] string $text, array $values): string
    {
        return htmlentities($this->translation->translate($text, $values), ENT_QUOTES, 'UTF-8');
    }
}
