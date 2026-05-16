<?php

namespace App\Logging;

use Monolog\Formatter\JsonFormatter;
use Illuminate\Support\Facades\Auth;

if (!defined('DEFAULT_BATCH_MODE')) {
    define('DEFAULT_BATCH_MODE', JsonFormatter::BATCH_MODE_JSON); // Ensure batching constant
}

class RESTAPILogFormatter
{
    public function __invoke($logger)
    {
        foreach ($logger->getHandlers() as $handler) {

            // Use JsonFormatter for structured JSON logs
            $formatter = new JsonFormatter(
                JsonFormatter::BATCH_MODE_JSON, // batch mode
                false,                          // not append newline automatically
                false,                          // not include stack traces
                true                            // ensure UTF-8 encoding
            );

            $handler->setFormatter($formatter);

            // Optional: if handler supports batch mode explicitly
            if (method_exists($handler, 'setBatchMode')) {
                $handler->setBatchMode(JsonFormatter::BATCH_MODE_JSON);
            }
        }
    }
}
