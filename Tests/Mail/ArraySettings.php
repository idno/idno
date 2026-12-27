<?php

declare(strict_types=1);

namespace Tests\Mail;

use Idno\Config\SiteSettings;

/**
 * Site settings held in an array, for a test that builds Idno\Mail\MailerFactory itself.
 */
final class ArraySettings implements SiteSettings
{
    /**
     * @param array<string, mixed> $values the settings, by name
     */
    public function __construct(private array $values)
    {
    }

    /** The value held for the key, or the default when there is none. */
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    /** Holds the value for the key. */
    public function set(string $key, mixed $value): void
    {
        $this->values[$key] = $value;
    }

    /** Says no setting is overridden by the environment. */
    public function isOverridden(string $key): bool
    {
        return false;
    }

    /** Saves nothing: the values live only in the object. */
    public function save(): void
    {
    }
}
