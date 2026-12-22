<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Domain\Monitoring\Services\TracingService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class TracingMiddleware
{
    /**
     * Request fields never copied into an error trace or its log line:
     * passwords, one-time codes (the card withdrawal code among them) and
     * secrets.
     */
    private const REDACTED = ['password', 'password_confirmation', 'current_password', 'code', 'otp', 'otp_code', 'pin', 'cvv', 'token', 'secret'];

    public function __construct(
        private readonly TracingService $tracingService
    ) {
    }

    /**
     * Tracing only watches the request. Whatever goes wrong in it, the caller
     * gets the request's own response or the request's own error.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $traceId = $this->start($request);

        try {
            $response = $next($request);
        } catch (Throwable $e) {
            $this->finishWithError($traceId, $request, $e);

            throw $e;
        }

        $this->finish($traceId, $response);

        return $response;
    }

    private function start(Request $request): ?string
    {
        // Continue the trace of the caller, if it sent one
        $this->quietly(fn () => $this->tracingService->extractContext($request->headers->all()));

        return $this->quietly(fn (): string => $this->tracingService->startTrace(
            $request->method() . ' ' . $request->path(),
            [
                'http.method'     => $request->method(),
                'http.url'        => $request->fullUrl(),
                'http.target'     => $request->path(),
                'http.host'       => $request->getHost(),
                'http.scheme'     => $request->getScheme(),
                'http.user_agent' => $request->userAgent(),
                'http.client_ip'  => $request->ip(),
                'user.id'         => $request->user()?->id,
            ]
        ));
    }

    private function finish(?string $traceId, Response $response): void
    {
        if ($traceId !== null) {
            $this->quietly(function () use ($traceId, $response): void {
                $this->tracingService->setAttribute($traceId, 'http.status_code', $response->getStatusCode());
                // Streamed and file responses have no buffered body (getContent() is false).
                $content = $response->getContent();
                if (is_string($content)) {
                    $this->tracingService->setAttribute($traceId, 'http.response_size', strlen($content));
                }
            });
            $this->quietly(fn () => $this->tracingService->endSpan($traceId, $response->getStatusCode() >= 400 ? 'error' : 'ok'));

            // Send the trace context back in the response headers
            $this->quietly(function () use ($response): void {
                $headers = [];
                $this->tracingService->injectContext($headers);
                foreach ($headers as $key => $value) {
                    $response->headers->set($key, $value);
                }
            });
        }

        $this->quietly(fn () => $this->tracingService->endTrace());
    }

    private function finishWithError(?string $traceId, Request $request, Throwable $error): void
    {
        if ($traceId !== null) {
            $this->quietly(function () use ($traceId, $request, $error): void {
                $this->tracingService->recordError($traceId, $error, [
                    'request' => [
                        'method' => $request->method(),
                        'path'   => $request->path(),
                        'input'  => Arr::except($request->all(), self::REDACTED),
                    ],
                ]);
            });
            $this->quietly(fn () => $this->tracingService->endSpan($traceId, 'error'));
        }

        $this->quietly(fn () => $this->tracingService->endTrace());
    }

    /**
     * Runs a tracing call and logs its failure instead of throwing it. The
     * log names only the kind of the error, because the message can hold the
     * content of the request.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T|null
     */
    private function quietly(Closure $call): mixed
    {
        try {
            return $call();
        } catch (Throwable $e) {
            Log::warning('Tracing failed', ['error' => $e::class]);

            return null;
        }
    }
}
