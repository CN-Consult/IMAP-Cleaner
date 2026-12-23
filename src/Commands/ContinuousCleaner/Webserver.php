<?php

namespace ImapCleaner\Commands\ContinuousCleaner;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

class Webserver
{
    private $port;
    private $output;
    /**
     * @var Process
     */
    private $webserverProcess;

    public function __construct($_port, OutputInterface $_output)
    {
        $this->port = $_port;
        $this->output = $_output;
    }

    private function prepareDashboardAssets(): void
    {
        $source = __DIR__."/../../../vendor/almasaeed2010/adminlte/";
        $target = __DIR__."/web/adminlte/";
        $files = [
            "dist/css/adminlte.min.css",
            "dist/js/adminlte.min.js",
            "plugins/bootstrap/js/bootstrap.bundle.min.js",
            "plugins/jquery/jquery.min.js",
            "plugins/fontawesome-free/css/all.min.css",
        ];
        foreach (glob($source."plugins/fontawesome-free/webfonts/fa-*") as $font) {
            $files[] = substr($font, strlen($source));
        }

        foreach ($files as $file) {
            $destination = $target.preg_replace('~^dist/~', '', $file);
            $directory = dirname($destination);
            if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
                throw new \RuntimeException("Cannot create dashboard directory $directory");
            }
            if (!copy($source.$file, $destination)) {
                throw new \RuntimeException("Cannot copy $file. Check your Composer installation.");
            }
        }
    }

    public function start()
    {
        $this->prepareDashboardAssets();
        $this->output->write("Starting webserver on port $this->port...");
        $this->webserverProcess = new Process(["php","-S", "0.0.0.0:$this->port"], __DIR__."/web/");
        $this->webserverProcess->start();
        $this->output->writeln(" Done");
    }

    public function stop(): void
    {
        $this->webserverProcess?->stop();
    }

    public function updateOutput()
    {
        if ($this->webserverProcess->isRunning()) {
            $this->output->write($this->webserverProcess->getIncrementalErrorOutput());
            $this->output->write($this->webserverProcess->getIncrementalOutput());
        } else {
            $this->output->writeln("<error>Detected webserver not running anymore, restarting it...</error>");
            $this->start();
        }
    }
}
