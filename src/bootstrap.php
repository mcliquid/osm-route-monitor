<?php

declare(strict_types=1);

/**
 * Minimal bootstrap: PSR-4 autoloader for the App\ namespace and the global e() helper.
 *
 * This file has no side effects beyond that, so the test bootstrap can load it too.
 * Configuration, error handling and the time zone are set up in App\App\Kernel::create().
 */

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    // Classes that share a file with another declaration (the curl client lives in HttpClient.php on purpose).
    $shared = ['App\\Net\\CurlHttpClient' => 'Net/HttpClient'];
    $relative = $shared[$class] ?? str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = __DIR__ . '/' . $relative . '.php';
    if (is_file($file)) {
        require $file;
    }
});

if (!function_exists('e')) {
    /**
     * HTML-escape a value for output in templates.
     */
    function e(mixed $value): string
    {
        return \App\Support\Html::e($value);
    }
}
