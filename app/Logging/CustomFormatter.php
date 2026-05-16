<?php

namespace App\Logging;

use Illuminate\Support\Facades\Auth;
use Monolog\Formatter\LineFormatter;

class CustomFormatter
{
    public function __invoke($logger)
    {
        foreach ($logger->getHandlers() as $handler) {
            $log_arr = [
                '@timestamp' => '%datetime%',
                'V' => env('VERSION', 'unknown'),
                'EC2' => env('EC2_INSTANCE_NAME', 'Local-Server'),
                'IP' => request()->ip() ?? null,
                'TID' => '%context.TID%',   // Pick TID from Log context
                'USER_ID' => Auth::id() ?? auth('sanctum')->id() ?? '',
                'PU' => gethostname(),
                'LEVEL' => '%level_name%',
                'MESSAGE' => '%message%',
                'ERROR' => '%context.error%',
                'DATA' => '%context.data%',
                'EXTRA' => '%context.extra%',
                'SQL' => '%context.sql%',
                "EXCEPTION" => "%context.exception%",
            ];

            $json = json_encode($log_arr, JSON_UNESCAPED_SLASHES);
            $formatter = new LineFormatter($json . "\n", 'Y-m-d\TH:i:s.uP', true, true);
            $handler->setFormatter($formatter);
        }
    }
}
