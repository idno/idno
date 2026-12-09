<?php

declare(strict_types=1);

namespace Idno\Exceptions;

/**
 * A configuration problem whose message is written for whoever maintains the site (it names a file or a setting): logged, and shown to a
 * visitor only in debug mode. It is a `ConfigurationException`, so the installer and the console command that catch that still catch it.
 */
class TechnicalConfigurationException extends ConfigurationException implements Technical
{
}
