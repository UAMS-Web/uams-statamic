{{--
    @name Error: 500
    @desc Shown for an uncaught error. It never prints the exception.
--}}
@include('errors._standalone', [
    'title' => 'Something went wrong',
    'message' => 'The problem is on our side. If you were sending a form, it may already have reached us, so check for a confirmation before you send it again.',
    'home' => true,
])
