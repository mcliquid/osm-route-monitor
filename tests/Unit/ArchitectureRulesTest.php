<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Mechanical checks for the hard rules in AGENTS.md that can be verified by scanning the source.
 */
final class ArchitectureRulesTest extends TestCase
{
    private const HTTP_CLIENT = 'src/Net/HttpClient.php';

    /** @return list<string> paths relative to the project root, with forward slashes */
    private function phpFiles(string $directory): array
    {
        $root = dirname(__DIR__, 2);
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }
        sort($files);

        return $files;
    }

    private function read(string $relative): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
    }

    public function testEveryPhpFileDeclaresStrictTypes(): void
    {
        $files = array_merge(
            $this->phpFiles('src'),
            $this->phpFiles('public'),
            $this->phpFiles('templates'),
            $this->phpFiles('tests'),
            $this->phpFiles('config'),
        );
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            self::assertMatchesRegularExpression('/^<\?php\s+declare\(strict_types=1\);/', $this->read($file), $file);
        }
    }

    /** AGENTS rule 3: no raw HTTP outside src/Net/HttpClient.php; curl_multi is forbidden everywhere. */
    public function testNoDirectNetworkAccessOutsideHttpClient(): void
    {
        foreach (array_merge($this->phpFiles('src'), $this->phpFiles('public')) as $file) {
            $code = $this->read($file);
            self::assertStringNotContainsString('curl_multi', $code, $file);
            if ($file === self::HTTP_CLIENT) {
                continue;
            }
            self::assertDoesNotMatchRegularExpression('/\bcurl_[a-z_]+\s*\(/', $code, $file . ': curl_* outside HttpClient');
            self::assertDoesNotMatchRegularExpression('/\b(file_get_contents|fopen|file|readfile|get_headers)\s*\(\s*[\'"]https?:/i', $code, $file);
            self::assertDoesNotMatchRegularExpression('/\b(fsockopen|stream_socket_client|pfsockopen)\s*\(/', $code, $file);
        }
    }

    /** AGENTS: no silent "@" suppression except in front of set_time_limit. */
    public function testNoErrorSuppression(): void
    {
        $files = array_merge($this->phpFiles('src'), $this->phpFiles('public'), $this->phpFiles('templates'));
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            $tokens = token_get_all($this->read($file));
            foreach ($tokens as $i => $token) {
                if ($token !== '@') {
                    continue;
                }
                $next = '';
                for ($j = $i + 1; $j < count($tokens); $j++) {
                    $candidate = $tokens[$j];
                    if (is_array($candidate) && in_array($candidate[0], [T_WHITESPACE, T_COMMENT], true)) {
                        continue;
                    }
                    $next = is_array($candidate) ? $candidate[1] : $candidate;
                    break;
                }
                self::assertSame('set_time_limit', $next, $file . ': "@" suppression');
            }
        }
    }

    /** AGENTS: SQL only in src/Repository/* (and the Db layer). */
    public function testSqlIsOnlyUsedInRepositoriesAndDbLayer(): void
    {
        foreach ($this->phpFiles('src') as $file) {
            if (str_starts_with($file, 'src/Repository/') || str_starts_with($file, 'src/Db/')) {
                continue;
            }
            foreach (token_get_all($this->read($file)) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                    self::assertDoesNotMatchRegularExpression(
                        '/^[\'"]?\s*(SELECT\s.+\sFROM|INSERT\s+INTO|UPDATE\s+\w+\s+SET|DELETE\s+FROM|CREATE\s+TABLE|DROP\s+TABLE)\b/is',
                        $token[1],
                        $file . ': SQL outside Repository/Db',
                    );
                }
            }
        }
    }

    /** AGENTS rule 5/6: no CDN references, no inline handlers in public assets or templates. */
    public function testNoCdnOrInnerHtmlUsage(): void
    {
        $root = dirname(__DIR__, 2);
        $files = array_merge($this->phpFiles('templates'), $this->phpFiles('src'));
        foreach (glob($root . '/public/assets/{css,js}/*', GLOB_BRACE) ?: [] as $asset) {
            $files[] = str_replace('\\', '/', substr($asset, strlen($root) + 1));
        }
        foreach ($files as $file) {
            $code = $this->read($file);
            self::assertDoesNotMatchRegularExpression('#https?://(cdn\.|unpkg\.com|cdnjs\.|ajax\.googleapis|fonts\.googleapis)#i', $code, $file);
            self::assertStringNotContainsString('innerHTML', $code, $file);
        }
    }

    /** AGENTS rule 1: the tool never writes to OSM. */
    public function testNoOsmWriteEndpointsAreReferenced(): void
    {
        foreach ($this->phpFiles('src') as $file) {
            self::assertDoesNotMatchRegularExpression('#/api/0\.6/(changeset|node|way|relation)/(create|\d+/(upload|close))|oauth#i', $this->read($file), $file);
        }
    }

    public function testRuntimeHasNoComposerDependencies(): void
    {
        /** @var array<string,mixed> $composer */
        $composer = json_decode($this->read('composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $require = $composer['require'];
        self::assertIsArray($require);
        self::assertSame(['php'], array_keys($require));
    }

    public function testProtectedDirectoriesDenyWebAccess(): void
    {
        foreach (['data', 'config', 'src', 'templates', 'migrations', 'tools'] as $directory) {
            $htaccess = $this->read($directory . '/.htaccess');
            self::assertStringContainsString('Require all denied', $htaccess, $directory);
            self::assertStringContainsString('Deny from all', $htaccess, $directory);
        }
    }
}
