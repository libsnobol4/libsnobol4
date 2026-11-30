<?php

declare(strict_types=1);

namespace Snobol\Tests;

/**
 * Normalises a PHP reflection surface so it can cross a process boundary.
 *
 * StubParityTest reflects the live extension in the PHPUnit process and the
 * stub declarations in `php -n` subprocesses. Both sides are described through
 * this class, so the two dumps are directly comparable and a divergence names
 * the same symbol on either side.
 */
final class StubSurface
{
    /**
     * @param list<string> $classNames
     * @return array<string, array{interfaces: list<string>, methods: array<string, array{static: bool, params: list<array{name: string, type: string|null, optional: bool, byRef: bool, variadic: bool}>}>}>
     */
    public static function classes(array $classNames): array
    {
        $classes = [];
        foreach ($classNames as $name) {
            $classes[$name] = self::describeClass(new \ReflectionClass($name));
        }
        ksort($classes);

        return $classes;
    }

    /**
     * @param list<string> $functionNames
     * @return array<string, array{params: list<array{name: string, type: string|null, optional: bool, byRef: bool, variadic: bool}>}>
     */
    public static function functions(array $functionNames): array
    {
        $functions = [];
        foreach ($functionNames as $name) {
            $functions[$name] = self::describeFunction(new \ReflectionFunction($name));
        }
        ksort($functions);

        return $functions;
    }

    /**
     * @return array{interfaces: list<string>, methods: array<string, array{static: bool, params: list<array{name: string, type: string|null, optional: bool, byRef: bool, variadic: bool}>}>}
     */
    public static function describeClass(\ReflectionClass $class): array
    {
        $methods = [];
        foreach ($class->getMethods() as $method) {
            $methods[$method->getName()] = self::describeMethod($method);
        }
        ksort($methods);

        $interfaces = $class->getInterfaceNames();
        sort($interfaces);

        return ['interfaces' => $interfaces, 'methods' => $methods];
    }

    /**
     * @return array{static: bool, params: list<array{name: string, type: string|null, optional: bool, byRef: bool, variadic: bool}>}
     */
    public static function describeMethod(\ReflectionMethod $method): array
    {
        return ['static' => $method->isStatic(), 'params' => self::params($method)];
    }

    /**
     * @return array{params: list<array{name: string, type: string|null, optional: bool, byRef: bool, variadic: bool}>}
     */
    public static function describeFunction(\ReflectionFunction $function): array
    {
        return ['params' => self::params($function)];
    }

    /**
     * @return list<array{name: string, type: string|null, optional: bool, byRef: bool, variadic: bool}>
     */
    public static function params(\ReflectionFunctionAbstract $function): array
    {
        $params = [];
        foreach ($function->getParameters() as $parameter) {
            $params[] = [
                'name' => $parameter->getName(),
                'type' => $parameter->hasType() ? (string) $parameter->getType() : null,
                'optional' => $parameter->isOptional(),
                'byRef' => $parameter->isPassedByReference(),
                'variadic' => $parameter->isVariadic(),
            ];
        }

        return $params;
    }

    /**
     * Render a parameter list for assertion messages.
     *
     * @param list<array{name: string, type: string|null, optional: bool, byRef: bool, variadic: bool}> $params
     */
    public static function signature(array $params): string
    {
        $parts = [];
        foreach ($params as $param) {
            $parts[] = sprintf(
                '%s%s%s$%s%s',
                $param['byRef'] ? '&' : '',
                $param['variadic'] ? '...' : '',
                $param['type'] !== null ? $param['type'] . ' ' : '',
                $param['name'],
                $param['optional'] ? '?' : ''
            );
        }

        return implode(', ', $parts);
    }
}
