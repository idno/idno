<?php

/**
 * The base class of a legacy console plugin: a plugin that adds one command to the command line application.
 *
 * A subclass names its command (getCommand()), describes it (getDescription()), lists its arguments (getParameters())
 * and does the work in execute(). Unlike a Plugin, constructing one does not call registerPages(), so it never adds
 * routes. New commands are better written as `#[AsCommand]` classes in a plugin's `Console/` folder.
 *
 * @package    idno
 * @subpackage core
 */

namespace Idno\Common {

    /**
     * A plugin that adds one command to the command line application.
     */
    abstract class ConsolePlugin extends Plugin
    {

        /** @var object the command line application this plugin's command is added to */
        protected $console;

        /**
         * Takes hold of the command line application, then runs the setup hooks (all but registerPages()).
         */
        function __construct()
        {

            $this->console = application();

            $this->registerLibraries();
            $this->init();
            $this->registerEventHooks();

            $this->registerTranslations();
        }

        /**
         * Does nothing by default. A console plugin that needs start-up work overrides it.
         */
        function init()
        {
        }

        /**
         * Return a string defining the command name to execute, as typed on the command line (for example `export`).
         */
        abstract function getCommand();
        /**
         * Return a one-line description of the command, shown in the command list.
         */
        abstract function getDescription();
        /**
         * Return an array of \Symfony\Component\Console\Input\InputArgument defining the parameters to use.
         *
         * @return array<int, \Symfony\Component\Console\Input\InputArgument> The command's arguments, in the order they are typed; empty when it takes none
         */
        abstract function getParameters();

        /**
         * Runs the command with the arguments the person typed. Write what the command prints to $output.
         *
         * @param \Symfony\Component\Console\Input\InputInterface   $input  The command's arguments, as typed
         * @param \Symfony\Component\Console\Output\OutputInterface $output Where the command writes what it prints
         */
        abstract function execute(\Symfony\Component\Console\Input\InputInterface $input, \Symfony\Component\Console\Output\OutputInterface $output);

    }

}
