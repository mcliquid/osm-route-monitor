<?php

declare(strict_types=1);

namespace App\Http;

/**
 * One uploaded file. The client file name is for display only and must never be used as a path.
 */
final class UploadedFile
{
    /** Error code used when a temporary file is not a genuine PHP upload. */
    public const ERR_NOT_UPLOADED = 99;

    private function __construct(
        public readonly string $clientName,
        public readonly int $size,
        public readonly int $error,
        private readonly ?string $path,
        private readonly ?string $content,
    ) {
    }

    /** @param array<string,mixed> $entry one element of $_FILES */
    public static function fromPhp(array $entry): ?self
    {
        $name = $entry['name'] ?? null;
        $tmp = $entry['tmp_name'] ?? null;
        $size = $entry['size'] ?? null;
        $error = $entry['error'] ?? null;
        if (!is_string($name) || !is_string($tmp) || !is_int($size) || !is_int($error)) {
            return null; // arrays (multiple uploads) and malformed entries are not supported
        }
        if ($error === UPLOAD_ERR_OK && !is_uploaded_file($tmp)) {
            $error = self::ERR_NOT_UPLOADED;
        }

        return new self($name, $size, $error, $tmp, null);
    }

    public static function fromString(string $clientName, string $content, int $error = UPLOAD_ERR_OK): self
    {
        return new self($clientName, strlen($content), $error, null, $content);
    }

    public function isOk(): bool
    {
        return $this->error === UPLOAD_ERR_OK;
    }

    /**
     * File content, read with a hard cap: at most $maxBytes + 1 bytes are loaded, so an oversized
     * file is detectable by the caller without holding it in memory.
     */
    public function content(int $maxBytes): string
    {
        if ($this->content !== null) {
            return substr($this->content, 0, $maxBytes + 1);
        }
        if ($this->path === null || !$this->isOk()) {
            return '';
        }
        $data = file_get_contents($this->path, false, null, 0, $maxBytes + 1);

        return $data === false ? '' : $data;
    }
}
