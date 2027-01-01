<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\Facade;
use PHPUnit\Event\Code\TestMethod;
use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Event\Test\Prepared;
use PHPUnit\Event\Test\PreparedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade as ExtensionFacade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/** Scratch only (#2843): one line per test class and worker, and a census of static properties at exit. */
final class WorkerMemoryTrace implements Extension
{
    /** @var array{name: string, n: int, start: int, end: int}|null */
    private static ?array $class = null;

    /** @var array<int, array{0: \WeakReference<object>, 1: string}> */
    private static array $apps = [];

    private static int $seq = 0;

    private static int $nodes = 0;

    /** @var array<int, true> */
    private static array $seen = [];

    public function bootstrap(Configuration $configuration, ExtensionFacade $facade, ParameterCollection $parameters): void
    {
        if (getenv('WORKER_MEMORY_DIR') === false) {
            return;
        }

        $facade->registerSubscribers(
            new class implements PreparedSubscriber
            {
                public function notify(Prepared $event): void {}
            },
            new class implements FinishedSubscriber
            {
                public function notify(Finished $event): void
                {
                    WorkerMemoryTrace::finished($event->test() instanceof TestMethod ? $event->test()->className() : '?', $event->test() instanceof TestMethod ? $event->test()->methodName() : '?');
                }
            },
        );

        register_shutdown_function(static function (): void {
            self::flush();
            self::census();
        });
    }

    public static function prepared(string $class): void
    {
        $app = Facade::getFacadeApplication();

        if ($app !== null) {
            self::$apps[] = [\WeakReference::create($app), $class];
        }
    }

    private static int $maxReal = 0;

    private static int $maxPeak = 0;

    private static int $classPeak = 0;

    public static function finished(string $class, string $method): void
    {
        $peak = memory_get_peak_usage();
        $real = memory_get_usage(true);
        $realPeak = memory_get_peak_usage(true);

        // Every test that sets a new high for the worker by 16 MB or more
        if ($real > self::$maxReal + 16777216 || $peak > self::$maxPeak + 16777216) {
            self::$maxReal = max($real, self::$maxReal);
            self::$maxPeak = max($peak, self::$maxPeak);
            self::write(sprintf("H\t%d\t%.0f\t%.0f\t%.0f\t%.0f\t%s\t%s", getmypid(), memory_get_usage() / 1048576, $peak / 1048576, $real / 1048576, $realPeak / 1048576, $class, substr($method, 0, 90)));
        }
        if (self::$class === null || self::$class['name'] !== $class) {
            self::flush();
            self::$class = ['name' => $class, 'n' => 0, 'start' => self::$class['end'] ?? 0, 'end' => 0];
        }

        self::$class['n']++;
        self::$classPeak = max(self::$classPeak, $peak);
        self::$class['end'] = memory_get_usage();
    }

    private static function flush(): void
    {
        if (self::$class === null) {
            return;
        }

        if (getenv('WORKER_MEMORY_GC') === '1') {
            gc_collect_cycles();
        }

        $now = memory_get_usage();
        self::$apps = array_values(array_filter(self::$apps, static fn (array $a): bool => $a[0]->get() !== null));
        $gc = gc_status();
        self::write(sprintf(
            "C\t%d\t%d\t%.1f\t%.1f\t%.1f\t%d\t%d\t%d\t%d\t%s",
            getmypid(),
            ++self::$seq,
            $now / 1048576,
            ($now - self::$class['start']) / 1048576,
            self::$classPeak / 1048576,
            self::$class['n'],
            (int) (memory_get_usage(true) / 1048576),
            $gc['roots'],
            $gc['runs'],
            self::$class['name'],
        ));
        self::$class['end'] = $now;
        self::$classPeak = 0;
    }

    private static function census(): void
    {
        $before = memory_get_usage();
        gc_collect_cycles();
        $after = memory_get_usage();
        self::write(sprintf("G\t%d\t%.1f\t%.1f", getmypid(), $before / 1048576, $after / 1048576));

        $held = [];
        foreach (self::$apps as [$ref, $class]) {
            if ($ref->get() !== null) {
                $held[$class] = ($held[$class] ?? 0) + 1;
            }
        }
        arsort($held);
        foreach (array_slice($held, 0, 25, true) as $class => $n) {
            self::write(sprintf("A\t%d\t%d\t%s", getmypid(), $n, $class));
        }
        unset($ref);

        $sizes = [];
        foreach (get_declared_classes() as $class) {
            if ($class === self::class) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $p) {
                if ($p->getDeclaringClass()->getName() !== $class || ! $p->isInitialized()) {
                    continue;
                }
                $value = $p->getValue();
                $size = self::size($value, 0);
                if ($size > 262144) {
                    $sizes[$class.'::$'.$p->getName()] = $size;
                }
                unset($value);
            }
        }
        arsort($sizes);
        foreach (array_slice($sizes, 0, 30, true) as $name => $size) {
            self::write(sprintf("S\t%d\t%.1f\t%s", getmypid(), $size / 1048576, str_replace("\0", '@', $name)));
        }
        self::write(sprintf("N\t%d\t%d nodes walked", getmypid(), self::$nodes));
    }

    private static function size(mixed $v, int $depth): int
    {
        if (is_string($v)) {
            return strlen($v) + 24;
        }
        if ((! is_array($v) && ! is_object($v)) || $depth > 60 || self::$nodes > 20_000_000) {
            return 0;
        }
        self::$nodes++;
        if (is_object($v)) {
            if (isset(self::$seen[spl_object_id($v)])) {
                return 0;
            }
            self::$seen[spl_object_id($v)] = true;
            $size = 56;
            if ($v instanceof \Closure) {
                $r = new \ReflectionFunction($v);
                $size += self::size($r->getClosureThis(), $depth + 1) + self::size($r->getClosureUsedVariables(), $depth + 1);

                return $size;
            }
            $v = (array) $v;
        } else {
            $size = 56;
        }
        foreach ($v as $k => $item) {
            $size += 32 + (is_string($k) ? 8 : 0) + self::size($item, $depth + 1);
        }

        return $size;
    }

    private static function write(string $line): void
    {
        file_put_contents(getenv('WORKER_MEMORY_DIR').'/'.getmypid().'.tsv', $line."\n", FILE_APPEND);
    }
}
