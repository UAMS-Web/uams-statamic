{{--
    @name Error: 429
    @desc Shown when a rate limit is reached. Most limits count by network address, which
          many visitors can share, and some last an hour, so the page gives the wait that
          the limit itself reports.
--}}
@php
    $headers = isset($exception) && $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
        ? $exception->getHeaders()
        : [];
    $seconds = $headers['Retry-After'] ?? null;
    $minutes = is_numeric($seconds) && $seconds > 0 ? (int) ceil($seconds / 60) : null;
    $wait = match ($minutes) {
        null => 'Wait a while, then try again.',
        1 => 'Try again in about a minute.',
        default => "Try again in about {$minutes} minutes.",
    };
@endphp
@include('errors._standalone', [
    'title' => 'Too many requests',
    'message' => "Too many requests came from your network or account in a short time. {$wait}",
    'home' => true,
])
