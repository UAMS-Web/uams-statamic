<?php

declare(strict_types=1);
use Mockery\MockInterface;

/**
 * Reach a method that `uams-web/aether-schema` v0.4.0 moved off a service and
 * onto one of its collaborators (#2113).
 *
 * v0.4.0 split `SchemaOutputService` and `SchemaThingFromRelationshipResolver`
 * into collaborator classes, each service building them in a private `parts()`
 * method that returns a bag of `public readonly` collaborators. The suites that
 * pinned those services' private helpers by reflection now find each helper on
 * the collaborator that declares it, through these functions, so a helper that
 * moves again between collaborators needs no test change.
 */
if (! function_exists('schemaMethodOwner')) {
    /**
     * Return the object that declares a method: the service itself, or the
     * collaborator in its `parts()` bag that does.
     *
     * @param  object  $service  The service the method used to live on.
     * @param  string  $method  The method name.
     *
     * @throws LogicException When neither the service nor any collaborator declares the method.
     */
    function schemaMethodOwner(object $service, string $method): object
    {
        if (method_exists($service, $method)) {
            return $service;
        }

        // A Mockery partial overrides `parts()` with an expectation-less stub, so
        // call the one the first non-mock class in the hierarchy declares.
        $class = new ReflectionClass($service);
        while ($class->implementsInterface(MockInterface::class) && $class->getParentClass() !== false) {
            $class = $class->getParentClass();
        }

        if ($class->hasMethod('parts')) {
            $parts = $class->getMethod('parts')->invoke($service);

            if (is_object($parts)) {
                foreach ((new ReflectionObject($parts))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
                    $collaborator = $property->getValue($parts);

                    if (is_object($collaborator) && method_exists($collaborator, $method)) {
                        return $collaborator;
                    }
                }
            }
        }

        throw new LogicException(sprintf('Neither %s nor any of its collaborators declares %s().', $service::class, $method));
    }
}

if (! function_exists('schemaMethodCall')) {
    /**
     * Call a method of a service, or of the collaborator that now declares it,
     * whatever its visibility.
     *
     * @param  object  $service  The service the method used to live on.
     * @param  string  $method  The method name.
     * @param  mixed  ...$args  Arguments.
     */
    function schemaMethodCall(object $service, string $method, mixed ...$args): mixed
    {
        $owner = schemaMethodOwner($service, $method);

        return (new ReflectionMethod($owner, $method))->invoke($owner, ...$args);
    }
}
