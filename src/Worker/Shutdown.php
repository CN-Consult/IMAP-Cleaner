<?php

namespace ImapCleaner\Worker;

final class Shutdown
{
    public private(set) bool $requested = false;

    public function __construct()
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $signal) {
                pcntl_signal($signal, function () {
                    $this->requested = true;
                });
            }
        }
    }
}
