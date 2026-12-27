<?php

declare(strict_types=1);

namespace Idno\Install;

use Idno\Translation\Message;

/**
 * What the person installing a site types to create its first administrator, and the rules those
 * values must meet before anything is looked up or saved.
 */
final class AdministratorDetails
{
    public const PASSWORD_LENGTH = \Idno\Security\Passwords::MIN_LENGTH;
    public const HANDLE_LENGTH = 32;

    public readonly string $name;
    public readonly string $handle;
    public readonly string $email;

    /**
     * @param string $name      the name to show; control characters become spaces
     * @param string $handle    the username, trimmed
     * @param string $email     the email address, trimmed
     * @param string $password  the password, as typed
     * @param string $password2 the password typed again
     */
    public function __construct(string $name, string $handle, string $email, #[\SensitiveParameter] public readonly string $password, #[\SensitiveParameter] public readonly string $password2)
    {
        $this->name = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name) ?? '');
        $this->handle = trim($handle);
        $this->email = trim($email);
    }

    /**
     * The name shown for the account: the name typed, or the username.
     */
    public function displayName(): string
    {
        return $this->name === '' ? strtolower($this->handle) : $this->name;
    }

    /**
     * What is wrong with these values, by field (handle, email, password, password2); empty when
     * nothing is. The password is compared as typed, less the spaces around it (as the site's own
     * password code trims it).
     *
     * @return array<string, Message> What is wrong, as a message for the visitor, keyed by the field it is about; empty when the values are fine
     */
    public function problems(): array
    {
        $problems = [];
        if ($this->handle === '') {
            $problems['handle'] = Message::of('Choose a username.');
        } elseif (strlen($this->handle) > self::HANDLE_LENGTH) {
            $problems['handle'] = Message::of('A username can be at most %d characters long.', self::HANDLE_LENGTH);
        } elseif (preg_match('/\A[a-zA-Z0-9_]+\z/', $this->handle) !== 1) {
            $problems['handle'] = Message::of('A username can only have letters, numbers and underscores.');
        }
        if ($this->email === '' || filter_var($this->email, FILTER_VALIDATE_EMAIL) === false) {
            $problems['email'] = Message::of('That does not look like an email address.');
        }
        $password = trim($this->password);
        if (strlen($password) < self::PASSWORD_LENGTH) {
            $problems['password'] = Message::of('The password must be at least %d characters long.', self::PASSWORD_LENGTH);
        } elseif (strlen($password) > 4096) {
            $problems['password'] = Message::of('That password is too long.');
        } elseif ($password !== trim($this->password2)) {
            $problems['password2'] = Message::of('The two passwords are not the same. Type the password again.');
        }

        return $problems;
    }
}
