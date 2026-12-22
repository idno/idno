<?php

namespace Idno\Exceptions {

    /**
     * Thrown when the site's configuration is wrong or missing something it needs (for example a plugin without a
     * version). Its message is taken to be fit for any visitor to read. Use TechnicalConfigurationException when the
     * message names a file or a setting.
     */
    class ConfigurationException extends \RuntimeException
    {
    }
}
