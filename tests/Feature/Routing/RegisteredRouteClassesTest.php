<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * Every route can be answered: the middleware and the controller it names exist (#2564).
 *
 * A class that moves to an add-on leaves a route behind that still names it. The route is listed
 * and matched as before, and only a request shows that the container cannot build the class.
 *
 * @command  php artisan test --compact tests/Feature/Routing/RegisteredRouteClassesTest.php
 */
uses(TestCase::class);

it('names no middleware or controller class that does not exist', function (): void {
    $router = app(Router::class);

    // Each class is looked up once, and kept with the first route that names it
    $classes = [];

    foreach ($router->getRoutes()->getRoutes() as $route) {
        $route = mustBe(Route::class, $route, 'a registered route');

        // Read from the route itself: asking the controller for its middleware would build it
        foreach ($router->resolveMiddleware((array) $route->middleware()) as $middleware) {
            if (is_string($middleware)) {
                $classes[explode(':', $middleware)[0]] ??= $route->uri();
            }
        }

        $controller = $route->getControllerClass();

        if (is_string($controller)) {
            $classes[$controller] ??= $route->uri();
        }
    }

    $missing = array_filter(
        $classes,
        static fn (string $class): bool => ! class_exists($class),
        ARRAY_FILTER_USE_KEY,
    );

    expect($missing)->toBe([])
        ->and($classes)->not->toBeEmpty();
})->coversNothing();

it('leaves `/entries/` to the route that serves every page', function (): void {
    $routes = app(Router::class)->getRoutes();

    $entries = $routes->match(Request::create('/entries/example'));
    $unknown = $routes->match(Request::create('/no-such-section/example'));

    expect($entries->uri())->toBe($unknown->uri())
        ->and($entries->getActionName())->toBe($unknown->getActionName());
})->coversNothing();
