<?php

declare(strict_types=1);

namespace Snobol\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards that the IDE stubs in bindings/php/stubs declare exactly the surface
 * the extension registers.
 *
 * The extension is reflected in-process. The stubs are reflected in `php -n`
 * subprocesses, one per stub file, because the extension has already defined
 * the classes here: an in-process reflection of the stub files would see the
 * extension's classes instead of what the files declare. Both sides are
 * normalised by StubSurface, so a missing class, method or function, a changed
 * parameter type, a changed optionality, static-ness or interface shows up as
 * a failure that names the symbol.
 */
class StubParityTest extends TestCase
{
    private const STUBS_DIR = __DIR__ . '/../../stubs';

    public function testStubClassesMatchExtensionClasses(): void
    {
        $live = $this->liveSurface();
        $stub = $this->stubSurface();
        $problems = [];

        $liveClasses = array_keys($live['classes']);
        $stubClasses = array_keys($stub['classes']);
        foreach (array_diff($liveClasses, $stubClasses) as $class) {
            $problems[] = sprintf('%s: registered by the extension but not declared by any stub', $class);
        }
        foreach (array_diff($stubClasses, $liveClasses) as $class) {
            $problems[] = sprintf('%s: declared by a stub but not registered by the extension', $class);
        }

        foreach (array_intersect($liveClasses, $stubClasses) as $class) {
            $liveClass = $live['classes'][$class];
            $stubClass = $stub['classes'][$class];

            if ($liveClass['interfaces'] !== $stubClass['interfaces']) {
                $problems[] = sprintf(
                    '%s: interfaces differ (extension [%s], stubs [%s])',
                    $class,
                    implode(', ', $liveClass['interfaces']),
                    implode(', ', $stubClass['interfaces'])
                );
            }

            foreach (array_diff(array_keys($liveClass['methods']), array_keys($stubClass['methods'])) as $method) {
                $problems[] = sprintf('%s::%s(): registered by the extension but missing from the stubs', $class, $method);
            }
            foreach (array_diff(array_keys($stubClass['methods']), array_keys($liveClass['methods'])) as $method) {
                $problems[] = sprintf('%s::%s(): declared by the stubs but not registered by the extension', $class, $method);
            }

            $sharedMethods = array_intersect(array_keys($liveClass['methods']), array_keys($stubClass['methods']));
            foreach ($sharedMethods as $method) {
                $liveMethod = $liveClass['methods'][$method];
                $stubMethod = $stubClass['methods'][$method];

                if ($liveMethod['static'] !== $stubMethod['static']) {
                    $problems[] = sprintf(
                        '%s::%s(): static-ness differs (extension %s, stubs %s)',
                        $class,
                        $method,
                        $liveMethod['static'] ? 'static' : 'instance',
                        $stubMethod['static'] ? 'static' : 'instance'
                    );
                }

                $liveSignature = StubSurface::signature($liveMethod['params']);
                $stubSignature = StubSurface::signature($stubMethod['params']);
                if ($liveSignature !== $stubSignature) {
                    $problems[] = sprintf(
                        '%s::%s(): signature differs: extension (%s), stubs (%s)',
                        $class,
                        $method,
                        $liveSignature,
                        $stubSignature
                    );
                }
            }
        }

        $this->assertSame(
            [],
            $problems,
            "The stub class surface diverges from the extension:\n" . implode("\n", $problems)
        );
    }

    public function testStubFunctionsMatchExtensionFunctions(): void
    {
        $live = $this->liveSurface();
        $stub = $this->stubSurface();
        $problems = [];

        foreach (array_diff(array_keys($live['functions']), array_keys($stub['functions'])) as $function) {
            $problems[] = sprintf('%s(): registered by the extension but missing from the stubs', $function);
        }
        foreach (array_diff(array_keys($stub['functions']), array_keys($live['functions'])) as $function) {
            $problems[] = sprintf('%s(): declared by the stubs but not registered by the extension', $function);
        }

        $sharedFunctions = array_intersect(array_keys($live['functions']), array_keys($stub['functions']));
        foreach ($sharedFunctions as $function) {
            $liveSignature = StubSurface::signature($live['functions'][$function]['params']);
            $stubSignature = StubSurface::signature($stub['functions'][$function]['params']);
            if ($liveSignature !== $stubSignature) {
                $problems[] = sprintf(
                    '%s(): signature differs: extension (%s), stubs (%s)',
                    $function,
                    $liveSignature,
                    $stubSignature
                );
            }
        }

        $this->assertSame(
            [],
            $problems,
            "The stub function surface diverges from the extension:\n" . implode("\n", $problems)
        );
    }

    /**
     * @return array{classes: array<string, mixed>, functions: array<string, mixed>}
     */
    private function liveSurface(): array
    {
        $classes = [];
        foreach (get_declared_classes() as $name) {
            if (!str_starts_with($name, 'Snobol\\') || str_starts_with($name, 'Snobol\\Tests\\')) {
                continue;
            }
            $extension = (new \ReflectionClass($name))->getExtension();
            if ($extension !== null && $extension->getName() === 'snobol') {
                $classes[] = $name;
            }
        }

        $functions = [];
        $defined = array_merge(
            get_defined_functions()['internal'],
            get_defined_functions()['user']
        );
        foreach ($defined as $name) {
            if (!str_starts_with($name, 'snobol_')) {
                continue;
            }
            $extension = (new \ReflectionFunction($name))->getExtension();
            if ($extension !== null && $extension->getName() === 'snobol') {
                $functions[] = $name;
            }
        }

        return [
            'classes' => StubSurface::classes($classes),
            'functions' => StubSurface::functions($functions),
        ];
    }

    /**
     * @return array{classes: array<string, mixed>, functions: array<string, mixed>}
     */
    private function stubSurface(): array
    {
        $files = glob(self::STUBS_DIR . '/*.php');
        $this->assertIsArray($files, 'No stub files found in ' . self::STUBS_DIR);
        sort($files);

        $classes = [];
        $functions = [];
        foreach ($files as $file) {
            if (basename($file) === '_extension_guard.php') {
                continue;
            }
            $dump = $this->dumpStubFile($file);
            $classes += $dump['classes'];
            $functions += $dump['functions'];
        }
        ksort($classes);
        ksort($functions);

        return ['classes' => $classes, 'functions' => $functions];
    }

    /**
     * Reflection of one stub file in a clean PHP process.
     *
     * `php -n` skips every ini file, so the snobol extension is absent and the
     * declarations come from the stub file alone. The helper is required after
     * the snapshot and filtered out by namespace.
     *
     * @return array{classes: array<string, mixed>, functions: array<string, mixed>}
     */
    private function dumpStubFile(string $file): array
    {
        $script = <<<'PHP'
$beforeClasses = get_declared_classes();
$beforeFunctions = array_merge(get_defined_functions()['internal'], get_defined_functions()['user']);
require $argv[2];
require $argv[1];
$classes = [];
foreach (array_diff(get_declared_classes(), $beforeClasses) as $name) {
    if (!str_starts_with($name, 'Snobol\\') || str_starts_with($name, 'Snobol\\Tests\\')) {
        continue;
    }
    $classes[$name] = Snobol\Tests\StubSurface::describeClass(new ReflectionClass($name));
}
$functions = [];
foreach (array_diff(array_merge(get_defined_functions()['internal'], get_defined_functions()['user']), $beforeFunctions) as $name) {
    if (!str_starts_with($name, 'snobol_')) {
        continue;
    }
    $functions[$name] = Snobol\Tests\StubSurface::describeFunction(new ReflectionFunction($name));
}
ksort($classes);
ksort($functions);
echo json_encode(['classes' => $classes, 'functions' => $functions], JSON_THROW_ON_ERROR);
PHP;

        $command = [PHP_BINARY, '-n', '-r', $script, $file, __DIR__ . '/StubSurface.php'];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($process, 'Could not start `php -n` for ' . basename($file));

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        $this->assertSame(
            0,
            $exitCode,
            sprintf('php -n failed for %s (exit %d): %s', basename($file), $exitCode, trim((string) $stderr))
        );

        $decoded = json_decode((string) $stdout, true);
        $this->assertIsArray(
            $decoded,
            sprintf('php -n produced no JSON surface for %s: %s', basename($file), trim((string) $stdout))
        );

        return $decoded;
    }
}
