<?php

declare(strict_types=1);

namespace IdnoPlugins\Moderation\Service;

use Idno\Config\SiteSettings;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

/**
 * The plugin's two stored settings: the address a member can write to about a decision (`moderation_contact_email`) and whether administrators are
 * emailed about each new report (`moderation_notify_admins`).
 */
#[Autoconfigure(public: true)]
final class Settings
{
    public const CONTACT = 'moderation_contact_email';

    public const NOTIFY = 'moderation_notify_admins';

    /** Takes the site settings the two values are stored in. */
    public function __construct(private readonly SiteSettings $settings)
    {
    }

    /** What an administrator typed, as it is stored */
    public function storedContact(): string
    {
        return trim((string) $this->settings->get(self::CONTACT, ''));
    }

    /** The address a member can write to about a decision: the one set, else the site's sending address, else none */
    public function contactEmail(): string
    {
        $address = $this->storedContact();
        if ($address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            $address = trim((string) $this->settings->get('from_email', ''));
        }

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : '';
    }

    /**
     * Whether administrators are emailed about each new report. The answer is yes unless it was turned off.
     */
    public function notifiesAdmins(): bool
    {
        $setting = $this->settings->get(self::NOTIFY);

        return $setting === null || $setting === '' || (!empty($setting) && $setting !== 'false');
    }

    /** Are the settings fixed by the site's configuration (so a page cannot change them)? */
    public function isFixed(): bool
    {
        return $this->settings->isOverridden(self::CONTACT) || $this->settings->isOverridden(self::NOTIFY);
    }

    /**
     * Stores the contact address and whether administrators are emailed about new reports.
     */
    public function save(string $contact, bool $notify): void
    {
        $this->settings->set(self::CONTACT, $contact);
        $this->settings->set(self::NOTIFY, $notify ? 'true' : 'false');
        $this->settings->save();
    }
}
