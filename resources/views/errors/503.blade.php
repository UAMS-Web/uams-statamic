{{--
    @name Error: 503
    @desc Shown while the site is in maintenance mode, and when one part of the site is not
          available. In maintenance mode the home page would answer the same, so there is no
          link to it.
--}}
@php
    $isMaintenance = app()->isDownForMaintenance();
@endphp
@include('errors._standalone', [
    'title' => $isMaintenance ? 'This site is being updated' : 'This page is not available right now',
    'message' => 'Try again later.',
    'home' => ! $isMaintenance,
])
