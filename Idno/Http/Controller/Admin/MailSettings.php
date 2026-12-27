<?php

declare(strict_types=1);

namespace Idno\Http\Controller\Admin;

/**
 * What the email settings page and the test mail ask the site: the legacy application implements it (`Idno\Legacy\LegacyMailSettings`), so the pages'
 * service is built and tested without it. Facts, and the writing of the stored settings: which value is acceptable, what the page says and when the
 * stored password is kept, replaced or removed are the service's.
 *
 * Nothing here returns the stored SMTP password: whether there is one is all the page needs.
 */
interface MailSettings
{
    /**
     * The stored settings as the form shows them (never the password): `from_email`, `from_name`, `reply_to_email`, `smtp_host`, `smtp_port` (text, empty when
     * none), `smtp_secure` (`tls` before a host is set) and `smtp_username`.
     *
     * @return array<string, string> The form's values by field name; every value is text
     */
    public function storedValues(): array;

    /**
     * The names of the mail settings that the site's configuration file or the environment sets: those win over what the form stores.
     *
     * @return list<string> The names of the settings that are fixed; empty when none is
     */
    public function fixedSettings(): array;

    /**
     * Whether a password is stored.
     *
     * @return bool True when an SMTP password is stored
     */
    public function hasPassword(): bool;

    /**
     * Whether the site has a mail server and a valid From address to send through.
     *
     * @return bool True when mail can be sent
     */
    public function isConfigured(): bool;

    /**
     * Who mail is sent as, written as `Name <address>`.
     *
     * @return string The sender, as `Name <address>`
     */
    public function sender(): string;

    /**
     * The email address of the signed-in member, '' for none: where the test mail is offered to go.
     *
     * @return string The member's email address; an empty string when nobody is signed in or the member has none
     */
    public function currentMemberEmail(): string;

    /**
     * Stores the settings of the form (`MailSettingsInput::FIELDS`, the port as a number) and saves them. A `$password` that is not empty becomes the stored
     * password; `$removePassword` empties it; with neither the stored password is as it was. False when the settings could not be stored.
     *
     * @param array<string, string> $values the form's fields, by name
     * @param string $password The new SMTP password; an empty string leaves the stored one as it is
     * @param bool $removePassword True to empty the stored password
     * @return bool True when the settings were stored; false when they could not be
     */
    public function save(array $values, string $password, bool $removePassword): bool;

    /**
     * Sends the test mail to the address, with the stored settings. Never throws.
     *
     * @param string $to The email address to send the test mail to
     * @return MailTestResult Whether the mail was sent, and what to tell the person if not
     */
    public function sendTest(string $to): MailTestResult;
}
