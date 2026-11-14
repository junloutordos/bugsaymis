<?php

namespace App\Support\Impersonation;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;

/**
 * The storage a Rehearsal request sees. Every write goes to a throwaway sandbox (an S3 prefix); reads look in
 * the sandbox first and fall through to the real bucket, so the request still finds the real signature
 * images and documents it needs. A delete or move of a real file only hides it from this request — the real
 * object is never touched.
 */
class SandboxS3Adapter implements FilesystemAdapter
{
    /** @var array<string,true> real paths this request deleted or moved away */
    private array $hidden = [];

    public function __construct(private FilesystemAdapter $real, private FilesystemAdapter $sandbox) {}

    public function fileExists(string $path): bool
    {
        return $this->sandbox->fileExists($path) || (! isset($this->hidden[$path]) && $this->real->fileExists($path));
    }

    public function directoryExists(string $path): bool
    {
        return $this->sandbox->directoryExists($path) || $this->real->directoryExists($path);
    }

    public function write(string $path, string $contents, Config $config): void
    {
        unset($this->hidden[$path]);
        $this->sandbox->write($path, $contents, $config);
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        unset($this->hidden[$path]);
        $this->sandbox->writeStream($path, $contents, $config);
    }

    public function read(string $path): string
    {
        return $this->source($path)->read($path);
    }

    public function readStream(string $path)
    {
        return $this->source($path)->readStream($path);
    }

    public function delete(string $path): void
    {
        if ($this->sandbox->fileExists($path)) {
            $this->sandbox->delete($path);
        }
        $this->hidden[$path] = true;
    }

    public function deleteDirectory(string $path): void
    {
        $this->sandbox->deleteDirectory($path);
    }

    public function createDirectory(string $path, Config $config): void
    {
        $this->sandbox->createDirectory($path, $config);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        if ($this->sandbox->fileExists($path)) {
            $this->sandbox->setVisibility($path, $visibility);
        }
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->source($path)->visibility($path);
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->source($path)->mimeType($path);
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->source($path)->lastModified($path);
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->source($path)->fileSize($path);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $seen = [];
        foreach ($this->sandbox->listContents($path, $deep) as $item) {
            $seen[$item->path()] = true;
            yield $item;
        }
        foreach ($this->real->listContents($path, $deep) as $item) {
            if (! isset($seen[$item->path()]) && ! isset($this->hidden[$item->path()])) {
                yield $item;
            }
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        $this->copy($source, $destination, $config);
        $this->delete($source);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        unset($this->hidden[$destination]);
        $this->sandbox->writeStream($destination, $this->source($source)->readStream($source), $config);
    }

    private function source(string $path): FilesystemAdapter
    {
        return $this->sandbox->fileExists($path) ? $this->sandbox : $this->real;
    }
}
