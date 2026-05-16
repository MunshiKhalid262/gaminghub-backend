<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Carbon\Carbon;

class RESTAPILogger
{
    public function handle($request, Closure $next)
    {
        // Generate tracking ID
        $tid = substr((string) Str::uuid(), 0, 16);

        // Attach to Log context so all logs share this ID
        Log::withContext(['TID' => $tid]);

        $startTime = microtime(true);

        // Run request
        $response = $next($request);

        // Skip specific paths
        if (str_contains($request->path(), 'export')) {
            return $response;
        }

        // Request params (support both form + JSON body)
        $params = $request->all();
        if (empty($params) && $request->isJson()) {
            $params = $request->json()->all();
        }
        unset($params['password']); // mask sensitive

        // Response content (safe decode)
        $responseContent = null;
        try {
            $responseContent = json_decode($response->getContent(), true);
        } catch (\Throwable $e) {
            $responseContent = ['raw' => $response->getContent()];
        }

        $executionTime = number_format(microtime(true) - $startTime, 3);

        $logData = [
            '@timestamp' => Carbon::now()->toIso8601String(),
            'V' => env('VERSION', 'unknown'),
            'EC2' => env('EC2_INSTANCE_NAME', 'Local-Server'),
            'IP' => $request->ip(),
            'PU' => gethostname(),
            'TID' => $tid,
            'USER_ID' => Auth::id() ?? auth('sanctum')->id() ?? '',
            'LEVEL' => 'INFO',
            'PATH' => $request->path(),
            'METHOD' => $request->method(),
            'PARAM' => !empty($params) ? $params : new \stdClass(),
            'STATUS' => method_exists($response, 'getStatusCode') ? $response->getStatusCode() : '',
            'RESPONSE' => $responseContent ?: new \stdClass(),
            'ET' => $executionTime,
        ];

        Log::channel('restapi')->info('', $logData);

        return $response;
    }
}
