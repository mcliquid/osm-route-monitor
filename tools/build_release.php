<?php

declare(strict_types=1);

/**
 * Build release.zip for ALL-INKL: runtime files, empty data layout, no dev/tests.
 *
 * Usage: php tools/build_release.php
 */

$root = dirname(__DIR__);
$zipPath = $root . DIRECTORY_SEPARATOR . 'release.zip';

echo "Composer install (no dev)…\n";
if (is_file($root . '/composer.phar')) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/composer.phar')
        . ' install --no-dev --no-interaction --optimize-autoloader';
} else {
    $cmd = 'composer install --no-dev --no-interaction --optimize-autoloader';
}
$cwd = getcwd();
chdir($root);
passthru($cmd, $code);
if ($cwd !== false) {
    chdir($cwd);
}
if ($code !== 0) {
    fwrite(STDERR, "composer install failed.\n");
    exit(1);
}

$staging = $root . DIRECTORY_SEPARATOR . 'build' . DIRECTORY_SEPARATOR . 'release-staging';
if (is_dir($staging)) {
    removeTree($staging);
}
mkdir($staging, 0775, true);

$copyDirs = ['public', 'src', 'templates', 'migrations', 'vendor'];
foreach ($copyDirs as $dir) {
    copyTree($root . DIRECTORY_SEPARATOR . $dir, $staging . DIRECTORY_SEPARATOR . $dir);
}

mkdir($staging . DIRECTORY_SEPARATOR . 'config', 0775, true);
copy(
    $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.example.php',
    $staging . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.example.php',
);
copy(
    $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . '.htaccess',
    $staging . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . '.htaccess',
);

foreach (['README.md', 'INSTALL.md', 'hosting_check.php', 'AGENTS.md'] as $file) {
    $src = $root . DIRECTORY_SEPARATOR . $file;
    if (is_file($src)) {
        copy($src, $staging . DIRECTORY_SEPARATOR . $file);
    }
}

mkdir($staging . DIRECTORY_SEPARATOR . 'tools', 0775, true);
copy($root . '/tools/hash_password.php', $staging . '/tools/hash_password.php');

$dataRoot = $staging . DIRECTORY_SEPARATOR . 'data';
mkdir($dataRoot, 0775, true);
copy($root . '/data/.htaccess', $dataRoot . '/.htaccess');
foreach (['logs', 'backups', 'sessions'] as $sub) {
    $d = $dataRoot . DIRECTORY_SEPARATOR . $sub;
    mkdir($d, 0775, true);
    file_put_contents($d . DIRECTORY_SEPARATOR . '.gitkeep', '');
}

if (is_file($zipPath)) {
    unlink($zipPath);
}

$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "Cannot create {$zipPath}\n");
    exit(1);
}

addTreeToZip($zip, $staging, '');
$zip->close();

removeTree($staging);

$size = filesize($zipPath);
$sizeLabel = $size === false ? '?' : number_format($size / 1024 / 1024, 2) . ' MiB';
echo 'Created ' . $zipPath . ' (' . $sizeLabel . ')' . "\n";

function copyTree(string $src, string $dest): void
{
    if (!is_dir($src)) {
        throw new RuntimeException('Missing directory: ' . $src);
    }
    mkdir($dest, 0775, true);
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($it as $item) {
        /** @var SplFileInfo $item */
        $target = $dest . DIRECTORY_SEPARATOR . $it->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0775, true);
            }
            copy($item->getPathname(), $target);
        }
    }
}

function addTreeToZip(ZipArchive $zip, string $base, string $prefix): void
{
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($it as $item) {
        /** @var SplFileInfo $item */
        $rel = $prefix === '' ? $it->getSubPathName() : $prefix . '/' . $it->getSubPathName();
        $rel = str_replace('\\', '/', $rel);
        if ($item->isDir()) {
            $zip->addEmptyDir($rel);
        } else {
            $zip->addFile($item->getPathname(), $rel);
        }
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($it as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($path);
}