<?php

declare(strict_types=1);

namespace App\Services\SchemaTemplates;

/**
 * Holds the active {@see SchemaTemplateEmitContext} for nested Antlers parses
 * where Statamic's tag context does not always retain arbitrary scope keys.
 */
final class SchemaTemplateEmitContextRuntimeStack
{
    /** @var list<SchemaTemplateEmitContext> */
    private static array $stack = [];

    public static function push(SchemaTemplateEmitContext $context): void
    {
        self::$stack[] = $context;
    }

    public static function pop(): void
    {
        if (self::$stack !== []) {
            array_pop(self::$stack);
        }
    }

    public static function peek(): ?SchemaTemplateEmitContext
    {
        // Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves it out (#1851) until tests name this class (#255).
        // @pest-mutate-ignore: IdenticalToNotIdentical, IfNegated
        if (self::$stack === []) {
            // Boot-wide: a mutant here runs every test that declares no covers(), so the full pass leaves it out (#1851) until tests name this class (#255).
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        return self::$stack[\count(self::$stack) - 1];
    }
}
