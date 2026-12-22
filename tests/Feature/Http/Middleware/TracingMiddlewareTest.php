<?php

declare(strict_types=1);

use App\Domain\Monitoring\Services\TracingService;
use App\Http\Middleware\TracingMiddleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * @param  array<mixed>  $broken  the tracing calls that fail
 */
function tracingThatFails(array $broken): TracingMiddleware
{
    $tracing = Mockery::mock(TracingService::class);
    foreach (['startTrace', 'extractContext', 'setAttribute', 'endSpan', 'injectContext', 'recordError', 'endTrace'] as $call) {
        $expected = $tracing->shouldReceive($call);
        if (in_array($call, $broken, true)) {
            $expected->andThrow(new LogicException('The trace holds the secret code 1234.'));
        } elseif ($call === 'startTrace') {
            $expected->andReturn('trace-1');
        }
    }

    return new TracingMiddleware($tracing);
}

dataset('broken tracing calls', [
    'the start'    => [['startTrace']],
    'the context'  => [['extractContext']],
    'an attribute' => [['setAttribute']],
    'the error'    => [['recordError']],
    'the end'      => [['endSpan', 'endTrace']],
    'the headers'  => [['injectContext']],
    'every call'   => [['startTrace', 'extractContext', 'setAttribute', 'endSpan', 'injectContext', 'recordError', 'endTrace']],
]);

it('gives a successful request its own answer', function (array $broken) {
    $response = tracingThatFails($broken)->handle(Request::create('/test'), fn () => response('done'));

    expect($response->getContent())->toBe('done')->and($response->getStatusCode())->toBe(200);
})->with('broken tracing calls');

it('gives a failed request its own error', function (array $broken) {
    expect(fn () => tracingThatFails($broken)->handle(Request::create('/test'), fn () => throw new RuntimeException('The real error.')))
        ->toThrow(RuntimeException::class, 'The real error.');
})->with('broken tracing calls');

it('logs the tracing failure without its message', function () {
    $log = Log::spy();

    tracingThatFails(['endTrace'])->handle(Request::create('/test'), fn () => response('done'));

    $log->shouldHaveReceived('warning')->once()->with('Tracing failed', ['error' => LogicException::class]);
});

it('runs the request once', function () {
    $runs = 0;
    tracingThatFails(['endSpan'])->handle(Request::create('/test'), function () use (&$runs) {
        $runs++;

        return response('done');
    });

    expect($runs)->toBe(1);
});

it('ends the step as failed when its details cannot be saved', function (string $broken, Closure $request) {
    $tracing = Mockery::mock(TracingService::class)->shouldIgnoreMissing();
    $tracing->shouldReceive('startTrace')->andReturn('trace-1');
    $tracing->shouldReceive($broken)->andThrow(new LogicException('broken'));
    $tracing->shouldReceive('endSpan')->once()->with('trace-1', 'error');

    try {
        (new TracingMiddleware($tracing))->handle(Request::create('/test'), $request);
    } catch (RuntimeException) {
        // The request's own error, checked above.
    }
})->with([
    'a refused request' => ['setAttribute', fn () => response('no', 422)],
    'a failed request'  => ['recordError', fn () => throw new RuntimeException('The real error.')],
]);
