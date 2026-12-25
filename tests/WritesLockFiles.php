<?php

namespace FizWatch\Tests;

trait WritesLockFiles
{
    private string $directory;

    private function createDirectory(): void
    {
        $this->directory = sys_get_temp_dir() . '/fizwatch-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    private function removeDirectory(): void
    {
        array_map('unlink', glob($this->directory . '/*'));
        rmdir($this->directory);
    }

    private function write(string $file, string $contents): void
    {
        file_put_contents($this->directory . '/' . $file, $contents);
    }

    private function writeComposer(array $packages, array $devPackages = [], array $require = [], array $requireDev = []): void
    {
        $this->write('composer.lock', json_encode(['packages' => $packages, 'packages-dev' => $devPackages]));
        $this->write('composer.json', json_encode(['require' => (object) $require, 'require-dev' => (object) $requireDev]));
    }

    private function writeNpm(array $entries): void
    {
        $this->write('package-lock.json', json_encode(['lockfileVersion' => 3, 'packages' => $entries]));
    }

    private function composerPackage(string $name, string $version, string $notificationUrl = 'https://packagist.org/downloads/'): array
    {
        return ['name' => $name, 'version' => $version, 'notification-url' => $notificationUrl];
    }

    private function npmEntry(string $version): array
    {
        return ['version' => $version, 'resolved' => "https://registry.npmjs.org/x/-/x-{$version}.tgz"];
    }
}
