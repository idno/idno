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
     * @return array<string, string>
     */
    public function storedValues(): array;

    /**
     * The names of the mail settings that the site's configuration file or the environment sets: those win over what the form stores.
     *
     * @return list<string>
     */
    public function fixedSettings(): array;

    /** Whether a password is stored. */
    public function hasPassword(): bool;

    /** Whether the site has a mail server and a valid From address to send through. */
    public function isConfigured(): bool;

    /** Who mail is sent as, written as `Name <address>`. */
    public function sender(): string;

    /** The email address of the signed-in member, '' for none: where the test mail is offered to go. */
    public function currentMemberEmail(): string;

    /**
     * Stores the settings of the form (`MailSettingsInput::FIELDS`, the port as a number) and saves them. A `$password` that is not empty becomes the stored
     * password; `$removePassword` empties it; with neither the stored password is as it was. False when the settings could not be stored.
     *
     * @param array<string, string> $values the form's fields, by name
     */
    public function save(array $values, string $password, bool $removePassword): bool;

    /** Sends the test mail to the address, with the stored settings. Never throws. */
    public function sendTest(string $to): MailTestResult;
}
