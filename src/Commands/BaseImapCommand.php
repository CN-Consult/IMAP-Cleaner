<?php

/**
 *
 * @file
 * @version 1.0
 * @copyright 2020 CN-Consult GmbH
 * @author Daniel Haas <daniel.haas@cn-consult.eu>
 * @license MIT
 */

namespace ImapCleaner\Commands;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;

/**
 * Base Imap command that adds all imap-specific options / arguments that are necessary for all commands.
 * It also automatically completes missing options interactively.
 * It adds the following options:
 * - server
 * -
 * It also adds the following argument:
 * - email
 *
 * To use it simply inherit from this command, implement configure as usual to add you description and additional
 * options/arguments. Simply don't forget to call parent::configure() so that the parent options arguments are added.
 * Then you can implement your execute() and use all available options.
 */
class BaseImapCommand extends \Symfony\Component\Console\Command\Command
{
    protected const EMAIL_MODE = InputArgument::REQUIRED;

    protected function server(InputInterface $input): \ImapCleaner\Imap\MailServer
    {
        return new \ImapCleaner\Imap\ImapServer(
            $input->getOption('server'),
            (int) $input->getOption('port'),
            $input->getArgument('email'),
            $input->getOption('password')
        );
    }

    public function configure(): void
    {
        parent::configure();
        $this->addOption("server", "s", InputOption::VALUE_REQUIRED, "The server to connect to");
        $this->addOption("port", "p", InputOption::VALUE_REQUIRED, "The port to connect to", 993);
        $this->addOption("password", null, InputOption::VALUE_REQUIRED, "The password to use for authentication");
        $this->addOption("config", "c", InputOption::VALUE_REQUIRED, "A path to the config file containing config options in ini-style format.\nNote: Command-line parameters override options from the config file if present.");

        $this->addArgument("email", static::EMAIL_MODE);
    }

    /**
     * Returns the loaded configuration as an associative array.
     * Returns an empty array if the config file could not be read.
     * @param InputInterface $_input The input to fetch the config path from
     * @return array
     */
    protected function loadConfig(InputInterface $_input)
    {
        $config = [];
        $configFilename = $_input->getOption("config");
        if ($configFilename && is_readable($configFilename)) {
            $parsedConfig = parse_ini_file($configFilename, true, INI_SCANNER_TYPED);
            if (is_array($parsedConfig)) {
                $config = $parsedConfig;
            }
        }

        return $config;
    }

    public function interact(InputInterface $_input, OutputInterface $_output): void
    {
        $requiredOptions = ["server","password"];
        $requiredArguments = ["email"];

        //load argument/options from config file if possible
        $config = $this->loadConfig($_input);
        foreach ($requiredArguments as $requiredArgument) {
            $value = $_input->getArgument($requiredArgument);
            if (!$value && isset($config[$requiredArgument])) {
                $_input->setArgument($requiredArgument, $config[$requiredArgument]);
            }
        }
        foreach ($requiredOptions as $requiredOption) {
            $value = $_input->getOption($requiredOption);
            if (!$value && isset($config[$requiredOption])) {
                $_input->setOption($requiredOption, $config[$requiredOption]);
            }
        }


        /** @var \Symfony\Component\Console\Helper\QuestionHelper $helper */
        $helper = $this->getHelper('question');


        //complete all non available, required arguments
        foreach ($requiredArguments as $requiredArgument) {
            $value = $_input->getArgument($requiredArgument);
            if (!$value) {
                $question = new Question("Please enter the value <info>$requiredArgument</info>:", false);

                $askedValue = $helper->ask($_input, $_output, $question);
                if (!$askedValue) {
                    throw new \Exception("Cannot continue without $requiredArgument, aborting!");
                } else {
                    $_input->setArgument($requiredArgument, $askedValue);
                }
            }
        }

        //complete all non available, required options
        foreach ($requiredOptions as $requiredOption) {
            $value = $_input->getOption($requiredOption);
            if (!$value) {
                $question = new Question("Please enter the value <info>$requiredOption</info>:", false);
                if ($requiredOption == "password") {
                    $question->setHidden(true);
                }

                $askedValue = $helper->ask($_input, $_output, $question);
                if (!$askedValue) {
                    throw new \Exception("Cannot continue without $requiredOption, aborting!");
                } else {
                    $_input->setOption($requiredOption, $askedValue);
                }
            }
        }
    }
}
