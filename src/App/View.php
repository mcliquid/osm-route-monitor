<?php

declare(strict_types=1);

namespace App\App;

use App\Http\Auth;
use App\Http\Csrf;
use App\Http\Flash;
use App\Support\Format;
use InvalidArgumentException;

/**
 * Renders templates/*.php inside templates/layout.php. Templates only produce output;
 * every value must go through e().
 */
final class View
{
    public function __construct(
        private readonly string $templateDir,
        private readonly Csrf $csrf,
        private readonly Auth $auth,
        private readonly Config $config,
        private readonly Flash $flash,
    ) {
    }

    /**
     * @param array<string,mixed> $vars
     */
    public function render(string $template, array $vars = []): string
    {
        $shared = [
            'csrfToken' => $this->csrf->token(),
            'authenticated' => $this->auth->check(),
            'appVersion' => $this->config->string('app.version'),
            'fmt' => new Format($this->config->string('app.timezone_display')),
            'flash' => $this->flash->pull(),
        ];
        $vars += ['title' => 'OSM Route Monitor', 'styles' => [], 'scripts' => []];

        $content = $this->capture($template, $shared + $vars);

        return $this->capture('layout', $shared + $vars + ['content' => $content]);
    }

    /**
     * @param array<string,mixed> $vars
     */
    private function capture(string $template, array $vars): string
    {
        if (preg_match('#^[a-z0-9_]+(/[a-z0-9_]+)*$#', $template) !== 1) {
            throw new InvalidArgumentException('Invalid template name: ' . $template);
        }
        $file = $this->templateDir . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new InvalidArgumentException('Template not found: ' . $template);
        }

        $level = ob_get_level();
        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                require $__file;
            })($file, $vars);

            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }

            throw $e;
        }
    }
}
