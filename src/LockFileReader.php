<?php

namespace FizWatch;

use RuntimeException;

/**
 * Reads the installed packages from an application's lock files.
 *
 * Throws instead of returning a partial list: FizWatch closes findings for packages that are missing
 * from a report, so half a list would look like fixed vulnerabilities.
 */
class LockFileReader
{
    /**
     * @param  array<int, string>  $privatePatterns  Name patterns such as "@acme/*" that are never public.
     */
    public function __construct(
        private string $basePath,
        private array $privatePatterns = [],
    ) {}

    /**
     * @return array<int, array{name: string, version: string, dev: bool, direct: bool, public: bool}>
     */
    public function composer(): array
    {
        $lock = $this->readJson('composer.lock');
        $manifest = $this->readJson('composer.json');

        if ($lock === null || $manifest === null || ! is_array($lock['packages'] ?? null)) {
            throw new RuntimeException('composer.lock or composer.json is missing or not valid.');
        }

        $direct = array_change_key_case(($manifest['require'] ?? []) + ($manifest['require-dev'] ?? []));
        $packages = [];

        foreach (['packages' => false, 'packages-dev' => true] as $section => $isDev) {
            foreach ($lock[$section] ?? [] as $package) {
                $host = parse_url((string) ($package['notification-url'] ?? ''), PHP_URL_HOST);

                $packages[] = [
                    'name' => $package['name'],
                    'version' => (string) $package['version'],
                    'dev' => $isDev,
                    'direct' => isset($direct[strtolower($package['name'])]),
                    'public' => $host === 'packagist.org' && ! $this->isPrivate($package['name']),
                ];
            }
        }

        return $packages;
    }

    /**
     * @return array<int, array{name: string, version: string, dev: bool, direct: bool, public: bool}>|null Null when the app has no package-lock.json.
     */
    public function npm(): ?array
    {
        $lock = $this->readJson('package-lock.json');

        if ($lock === null) {
            return null;
        }

        if (! is_array($lock['packages'] ?? null)) {
            throw new RuntimeException('package-lock.json has no "packages" section (lockfileVersion 2 or 3 is required).');
        }

        $entries = $lock['packages'];
        $root = $entries[''] ?? [];
        $direct = ($root['dependencies'] ?? []) + ($root['devDependencies'] ?? []) + ($root['optionalDependencies'] ?? []);
        $packages = [];

        foreach ($entries as $path => $entry) {
            $position = strrpos((string) $path, 'node_modules/');

            // Skips the app itself, workspace folders and the links that point at them.
            if ($position === false || ! empty($entry['link'])) {
                continue;
            }

            $installedAs = substr($path, $position + strlen('node_modules/'));
            $name = $entry['name'] ?? $installedAs;
            $version = (string) ($entry['version'] ?? 'unknown');
            $key = $name . '|' . $version;

            $package = [
                'name' => $name,
                'version' => $version,
                'dev' => ! empty($entry['dev']),
                'direct' => $position === 0 && isset($direct[$installedAs]),
                'public' => $this->isFromNpmRegistry($entries, $path) && ! $this->isPrivate($name),
            ];

            // The same version can be installed at several paths. It is dev only if every copy is.
            if (isset($packages[$key])) {
                $package['dev'] = $package['dev'] && $packages[$key]['dev'];
                $package['direct'] = $package['direct'] || $packages[$key]['direct'];
                $package['public'] = $package['public'] && $packages[$key]['public'];
            }

            $packages[$key] = $package;
        }

        return array_values($packages);
    }

    /**
     * Packages bundled inside another package have no source of their own, so the containing one decides.
     *
     * @param  array<string, array<string, mixed>>  $entries
     */
    private function isFromNpmRegistry(array $entries, string $path): bool
    {
        while (empty($entries[$path]['resolved']) && ! empty($entries[$path]['inBundle'])) {
            $parentEnd = strrpos($path, '/node_modules/');

            if ($parentEnd === false) {
                return false;
            }

            $path = substr($path, 0, $parentEnd);
        }

        return parse_url((string) ($entries[$path]['resolved'] ?? ''), PHP_URL_HOST) === 'registry.npmjs.org';
    }

    private function isPrivate(string $name): bool
    {
        foreach ($this->privatePatterns as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>|null Null when the file does not exist.
     */
    private function readJson(string $file): ?array
    {
        $path = $this->basePath . DIRECTORY_SEPARATOR . $file;

        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data)) {
            throw new RuntimeException("{$file} could not be read as JSON.");
        }

        return $data;
    }
}
