{{--
    @name Error: 419
    @desc Shown when a form is sent after its session has ended. It links back to the
          form's page when the browser names one on this site.
--}}
@php
    // Read the request's own header: `url()->previous()` would need the session that has ended
    $referrer = (string) request()->headers->get('referer');
    $isOwnPage = in_array(parse_url($referrer, PHP_URL_SCHEME), ['http', 'https'], true)
        && parse_url($referrer, PHP_URL_HOST) === request()->getHost();
@endphp
@include('errors._standalone', [
    'title' => 'This page was open too long',
    'message' => 'The form was not sent, and what you entered may be lost. The Back button of your browser may still show it, so copy what you need before you open the form again.',
    'home' => true,
    'back' => $isOwnPage ? $referrer : null,
])
