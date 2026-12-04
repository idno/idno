<?php

declare(strict_types=1);

namespace Idno\Console;

use Idno\Core\GetTextTranslation;
use Idno\Core\Language;
use Idno\Kernel;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireServiceClosure;

/**
 * Translates what a console command says (its description, its arguments, its messages) into the site's language.
 *
 * A command is built when the console lists commands, which also happens while the schema gate is closed and the legacy application, and so
 * the site's translations, are not there: it then gives the text as written, in English.
 */
final class CommandTranslator
{
    /**
     * @param \Closure(): Language $language
     */
    public function __construct(
        #[Autowire(service: 'kernel')]
        private readonly Kernel $kernel,
        #[AutowireServiceClosure(Language::class)]
        private readonly \Closure $language,
    )
    {
    }

    /**
     * @param list<string|int|float> $subs values for the `%s` placeholders of the text
     */
    public function translate(string $text, array $subs = []): string
    {
        if (!$this->kernel->legacyBooted()) {
            return $subs === [] ? $text : vsprintf($text, $subs);
        }

        return (string) ($this->language)()->_($text, $subs);
    }

    /**
     * Adds the translations of a plugin to the site's (a folder of `<locale>/LC_MESSAGES/<domain>.po` files); nothing when the site is not there.
     */
    public function register(string $domain, string $directory): void
    {
        if ($this->kernel->legacyBooted()) {
            ($this->language)()->register(new GetTextTranslation($domain, $directory));
        }
    }
}
