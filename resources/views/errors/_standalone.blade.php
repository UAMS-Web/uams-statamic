{{--
    @name Error: standalone page
    @desc The page behind the 419, 429, 500 and 503 errors.

    It is complete on its own: no site layout, globals, navigation, session, query,
    built asset or script, because any of those can be what failed. The home link is a
    plain path for the same reason. The nonce comes from `SecurityHeaders` and is absent
    when a request ends before that middleware, such as in maintenance mode.

    @param  string  $title    The heading, and the first part of the document title
    @param  string  $message  What happened and what to do next
    @param  bool    $home     Whether to link to the home page
    @param  string  $back     The page the visitor came from, linked first when given
--}}
<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <meta name="color-scheme" content="light dark">
        <title>{{ $title }} | UAMS</title>
        <style @isset($csp_nonce) nonce="{{ $csp_nonce }}" @endisset>
            :root {
                --background: #ffffff;
                --text: #222222;
                --accent: #9d2235;
            }

            @media (prefers-color-scheme: dark) {
                :root {
                    --background: #1c1c1c;
                    --text: #f2f2f2;
                    --accent: #ffa3b1;
                }
            }

            body {
                margin: 0;
                background: var(--background);
                color: var(--text);
                font: 1.125rem/1.6 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif;
            }

            main {
                max-width: 38rem;
                margin: 0 auto;
                padding: 15vh 1.5rem 3rem;
            }

            .organization {
                margin: 0;
                color: var(--accent);
                font-weight: 700;
            }

            h1 {
                margin: 0.5rem 0 1rem;
                font-size: 2rem;
                line-height: 1.25;
            }

            a {
                color: var(--accent);
            }
        </style>
    </head>
    <body>
        <main>
            <p class="organization">University of Arkansas for Medical Sciences</p>
            <h1>{{ $title }}</h1>
            <p>{{ $message }}</p>
            @isset($back)
                <p><a href="{{ $back }}">Open the form again</a></p>
            @endisset
            @if ($home)
                <p><a href="/">Go to the home page</a></p>
            @endif
        </main>
    </body>
</html>
