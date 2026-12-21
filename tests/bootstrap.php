<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 lambda9 GmbH <support@lambda9.de>
// SPDX-License-Identifier: AGPL-3.0-or-later

require_once __DIR__ . '/../vendor/autoload.php';

// Stub for an internal NC class referenced by OCP but not shipped in the
// nextcloud/ocp package.
if (!class_exists('OC\User\NoUserException', false)) {
    eval('namespace OC\User; class NoUserException extends \Exception {}');
}

if (!interface_exists('OC\Hooks\Emitter')) {
    eval('namespace OC\Hooks; interface Emitter {}');
}

// IDBConnection::quote() references this default via IQueryBuilder::PARAM_STR.
if (!class_exists(\Doctrine\DBAL\ParameterType::class)) {
    enum TestParameterType {
        case STRING;
    }
    class_alias(TestParameterType::class, \Doctrine\DBAL\ParameterType::class);
}

// Stub for OC class — needed by OCP\Util::addInitScript() which calls OC::$server
if (!class_exists('OC', false)) {
    eval('
        class OC {
            /** @var object */
            public static $server;
        }
        // Minimal server mock with get() that returns a no-op object
        OC::$server = new class {
            public function get(string $class): object {
                return new class {
                    public function findLanguage(string $app = null): string { return "en"; }
                };
            }
        };
    ');
}

// nextcloud/ocp package doesn't define autoload — register OCP namespace manually
spl_autoload_register(function (string $class): void {
    $prefix = 'OCP\\';
    if (str_starts_with($class, $prefix)) {
        $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
        $file = __DIR__ . '/../vendor/nextcloud/ocp/OCP/' . $relative . '.php';
        if (file_exists($file)) {
            require_once $file;
        }
    }
});
