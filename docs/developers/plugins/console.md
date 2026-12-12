# Console commands

A plugin can add commands to `bin/console`, the command line Idno ships with. A command is a Symfony console command with the `#[AsCommand]` attribute, in your plugin's `Console/` folder.

## A command

The bundled Example plugin shows the shape of a command. `ConsolePlugins/Example/Console/ExampleCommand.php` says back the text it is given:

    namespace ConsolePlugins\Example\Console;

    use Idno\Console\CommandTranslator;
    use Symfony\Component\Console\Attribute\AsCommand;
    use Symfony\Component\Console\Command\Command;
    use Symfony\Component\Console\Input\InputArgument;
    use Symfony\Component\Console\Input\InputInterface;
    use Symfony\Component\Console\Output\OutputInterface;

    #[AsCommand(name: 'example')]
    final class ExampleCommand extends Command
    {
        public function __construct(private readonly CommandTranslator $translator)
        {
            parent::__construct();
        }

        protected function configure(): void
        {
            $this->translator->register('example', dirname(__DIR__) . '/languages/');
            $this
                ->setDescription($this->translator->translate('Example plugin to show how to use the console plugin interface'))
                ->addArgument('echo', InputArgument::REQUIRED, $this->translator->translate('Text to echo'));
        }

        protected function execute(InputInterface $input, OutputInterface $output): int
        {
            $output->writeln($this->translator->translate('You said... %s', [(string) $input->getArgument('echo')]));

            return Command::SUCCESS;
        }
    }

A command of your plugin has the same shape, in `IdnoPlugins/<YourPlugin>/Console/` and the namespace `IdnoPlugins\<YourPlugin>\Console`. It extends `Command`, or it has an `__invoke()` method. It takes what it needs in its constructor, like any [service](services.md), and returns an exit code, `Command::SUCCESS` when it worked.

`php bin/console list` offers a command of your plugin, and `php bin/console <name>` runs it. Run them from the folder Idno is installed in.

## Which commands are offered

Idno offers a plugin's command only while the plugin is enabled. If the plugin is disabled, or has been left out because its code does not load, the command answers as one that does not exist. The same happens while the site's database is being created or upgraded.

A command cannot take the name of a command Idno already has. If two plugins offer one name, the plugin that is enabled has it (the first by name, if both are), and neither is left out for it.

A class with `#[AsCommand]` that is not a command, or whose name is not valid (a command name is words separated by single colons), leaves your plugin out, with the reason on the plugins page. The site keeps working.

## Text, translations and the site

A command can be built when the console only lists the commands, and at that time the site is not running: Idno has not loaded its settings or its translations, and the database may need upgrading. Two things follow.

* Do not ask for Idno's older services in a command's constructor. Ask for a closure and call it when the command runs; see [Services](services.md#needing-idnos-older-application-later).
* Translate with `Idno\Console\CommandTranslator`, as the example does. `register($domain, $directory)` adds your plugin's translations, and `translate($text, $substitutions)` returns the text in the site's language, or as written when the site is not running.

The `export`, `ghost-export`, `build-lang` and `idno:identifiers:convert-field` commands need the site's database, and refuse to run while it needs creating or upgrading. A plugin's commands need no such check: they are not offered at all while the database needs creating or upgrading, as the plugin is not running then.

## Commands for plugin authors

`idno:identifiers:convert-field <class> <field>` converts the references your plugin stored in one field of its own records (public ids and addresses of members or posts) to record ids, in batches, safely to run again, with `--dry-run` to see first. It needs the site's database, so it refuses to run while the database needs creating or upgrading. [Upgrading](upgrading.md#converting-the-references-your-plugin-stored) says how to use it.

## Commands that ship with Idno

Four commands are ordinary always-on commands, each in `ConsolePlugins/<Name>/Console/`: `build-lang`, `example`, `export` and `ghost-export`. Idno scans only these four folders in `ConsolePlugins/`. A command of your own that is not part of a plugin is not found there: put it in a plugin, in that plugin's `Console/` folder.

## Old-style console plugins

A class that extends `\Idno\Common\ConsolePlugin` still works, and is deprecated. Idno finds one in `ConsolePlugins/<Name>/Main.php`, in `ConsolePlugins/<Name>.php`, or in an enabled plugin as `ConsoleMain.php` or a file in its `Console/` folder. Idno checks that a class is a `ConsolePlugin` before it builds it, and does not treat a class that has `#[AsCommand]`, or extends `Command`, as an old-style plugin.

To move one over, make the class a command as above: `getCommand()` is the name, `getDescription()` the description, `getParameters()` the arguments (add them in `configure()`), and `execute()` the body, which must return an exit code (`Command::SUCCESS`).
