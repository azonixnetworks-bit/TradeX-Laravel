<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Security\AbuseDetectionService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MonitorPaymentAbuse
{
    public function __construct(private readonly AbuseDetectionService $detector) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $user = $request->user();

        if ($user instanceof User && $response->getStatusCode() >= 400 && $response->getStatusCode() < 500) {
            $this->detector->recordRejectedPayment($user, $request, $response->getStatusCode());
        }

        return $response;
    }
}
