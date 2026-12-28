<?php

// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/*
 * Whether stubs/ still says what the plugins it stands for do: a method that changed would pass PHPStan, and fail on a
 * site. In two steps, since a stub and its plugin can't be loaded together:
 *
 *   php tests/e2e/stubs.php <list>                               writes down what each stub declares
 *   wp eval-file --use-include tests/e2e/stubs.php <list>        compares that with the plugins of this site
 *
 * Comments aren't compared, nor a type where the plugin itself gives none. A plugin may have more than its stub, but
 * for a parameter that has to be given.
 */

/**
 * The parts of a function's declaration that a caller depends on.
 *
 * @return array<string, string>
 */
function iim_stub_function(ReflectionFunctionAbstract $function, string $name): array
{
    $parts = ["{$name} returns" => (string) $function->getReturnType()];
    foreach ($function->getParameters() as $position => $parameter) {
        $its = "{$name} parameter " . ($position + 1);
        $parts["{$its} name"] = ($parameter->isPassedByReference() ? '&' : '') . ($parameter->isVariadic() ? '...' : '') . $parameter->getName();
        $parts["{$its} type"] = (string) $parameter->getType();
        $parts["{$its} default"] = match (true) {
            $parameter->isDefaultValueAvailable() => var_export($parameter->getDefaultValue(), true),
            $parameter->isOptional() => 'optional',
            default => 'required',
        };
    }

    return $parts;
}

/**
 * What a class itself declares for others to use.
 *
 * @param class-string $name
 *
 * @return array<string, string>
 */
function iim_stub_class(string $name): array
{
    $class = new ReflectionClass($name);
    $parts = [
        "{$name} kind" => $class->isEnum() ? 'enum' : ($class->isInterface() ? 'interface' : 'class'),
        "{$name} parent" => ($class->getParentClass() ?: null)?->getName() ?? '',
    ];
    foreach ($class->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $constant) {
        $value = $constant->getValue();
        $parts["{$name}::{$constant->getName()}"] = var_export($value instanceof BackedEnum ? $value->value : $value, true);
    }
    foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
        $its = "{$name}::\${$property->getName()}";
        $parts[$its] = ($property->isStatic() ? 'static ' : '') . ($property->isReadOnly() ? 'readonly' : '');
        $parts["{$its} type"] = (string) $property->getType();
    }
    foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->getDeclaringClass()->getName() === $name || !$method->isInternal()) {
            $its = "{$name}::{$method->getName()}()";
            $parts += [$its => $method->isStatic() ? 'static' : 'of an object', ...iim_stub_function($method, $its)];
        }
    }

    return $parts;
}

/** @return array<string, array<string, array<string, string>>> by stub, then by class or function */
function iim_stubs_declared(): array
{
    $root = dirname(__DIR__, 2);
    require "{$root}/vendor/php-stubs/wordpress-stubs/wordpress-stubs.php";
    require "{$root}/vendor/php-stubs/woocommerce-stubs/woocommerce-stubs.php";
    $declared = [];
    foreach (glob("{$root}/stubs/*.php") ?: [] as $file) {
        $classes = [...get_declared_classes(), ...get_declared_interfaces()];
        $functions = get_defined_functions()['user'];
        require $file;
        $stub = basename($file, '.php');
        $declared[$stub] = [];
        foreach (array_diff([...get_declared_classes(), ...get_declared_interfaces()], $classes) as $class) {
            // What it only inherits is not the stub's word.
            $own = static fn(string $part): bool => !preg_match('/::(\$?\w+)/', $part, $member) || iim_stub_owns($class, $member[1]);
            $declared[$stub]["class {$class}"] = array_filter(iim_stub_class($class), $own, ARRAY_FILTER_USE_KEY);
        }
        foreach (array_diff(get_defined_functions()['user'], $functions) as $function) {
            $declared[$stub]["function {$function}"] = iim_stub_function(new ReflectionFunction($function), "{$function}()");
        }
    }

    return $declared;
}

/** @param class-string $class */
function iim_stub_owns(string $class, string $member): bool
{
    $its = new ReflectionClass($class);

    return match (true) {
        str_starts_with($member, '$') => $its->getProperty(substr($member, 1))->getDeclaringClass()->getName() === $class,
        $its->hasMethod($member) => $its->getMethod($member)->getDeclaringClass()->getName() === $class,
        default => ($its->getReflectionConstant($member) ?: null)?->getDeclaringClass()->getName() === $class,
    };
}

/**
 * @param array<string, string> $stub
 * @param array<string, string> $real
 *
 * @return list<string> what differs
 */
function iim_stub_differences(array $stub, array $real): array
{
    $wrong = [];
    foreach ($stub as $part => $said) {
        $is = $real[$part] ?? null;
        $untyped = $is === '' && (str_ends_with($part, ' type') || str_ends_with($part, ' returns'));
        if ($is !== $said && !$untyped) {
            $wrong[] = "{$part}: the stub says \"{$said}\", the plugin " . ($is === null ? 'has none' : "\"{$is}\"");
        }
    }
    foreach ($real as $part => $is) {
        $function = preg_replace('/ parameter \d+ default$/', '', $part);
        if ($is === 'required' && !isset($stub[$part]) && isset($stub["{$function} returns"])) {
            $wrong[] = "{$part}: required, and not in the stub";
        }
    }

    return $wrong;
}

/** @param array<string, array<string, array<string, string>>> $stubs */
function iim_stubs_compare(array $stubs): bool
{
    $right = true;
    foreach ($stubs as $stub => $declarations) {
        if (str_starts_with($stub, 'wp-woo-') && !is_plugin_active("{$stub}/{$stub}.php")) {
            echo "stub {$stub}: not compared, the plugin isn't in this site\n";
            continue;
        }
        $wrong = [];
        $parts = 0;
        foreach ($declarations as $what => $said) {
            [$kind, $name] = explode(' ', $what, 2);
            $parts += count($said);
            $wrong = [...$wrong, ...match (true) {
                $kind === 'function' && function_exists($name) => iim_stub_differences($said, iim_stub_function(new ReflectionFunction($name), "{$name}()")),
                $kind === 'class' && (class_exists($name) || interface_exists($name)) => iim_stub_differences($said, iim_stub_class($name)),
                default => ["{$what}: the plugin has none"],
            }];
        }
        echo "stub {$stub}: " . ($wrong === [] && $parts > 0 ? 'as the plugin' : 'WRONG') . ", {$parts} parts compared\n" . implode('', array_map(static fn(string $line): string => "    {$line}\n", $wrong));
        $right = $right && $wrong === [] && $parts > 0;
    }

    return $right && $stubs !== [];
}

if (defined('ABSPATH')) {
    /** @var list<string> $args WP-CLI's */
    /** @var array<string, array<string, array<string, string>>> $iimStubs */
    $iimStubs = json_decode((string) file_get_contents($args[0]), true, 512, JSON_THROW_ON_ERROR);
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    if (!iim_stubs_compare($iimStubs)) {
        exit(1);
    }
} else {
    /** @var list<string> $argv */
    file_put_contents($argv[1], json_encode(iim_stubs_declared(), JSON_THROW_ON_ERROR));
}
