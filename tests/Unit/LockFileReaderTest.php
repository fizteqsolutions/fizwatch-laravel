<?php

namespace FizWatch\Tests\Unit;

use FizWatch\LockFileReader;
use FizWatch\Tests\WritesLockFiles;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class LockFileReaderTest extends TestCase
{
    use WritesLockFiles;

    protected function setUp(): void
    {
        parent::setUp();
        $this->createDirectory();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory();
        parent::tearDown();
    }

    public function test_reads_composer_packages(): void
    {
        $this->writeComposer([
            $this->composerPackage('laravel/framework', 'v13.46.0'),
            $this->composerPackage('symfony/console', 'v7.2.1'),
            $this->composerPackage('acme/secret', 'dev-main', 'https://satis.acme.test/downloads'),
            ['name' => 'acme/from-git', 'version' => '1.0.0'],
        ], [
            $this->composerPackage('phpunit/phpunit', '12.5.0', 'https://packagist.org/downloads/'),
        ], ['Laravel/Framework' => '^13.0', 'php' => '^8.2'], ['phpunit/phpunit' => '^12.5']);

        $this->assertSame([
            ['name' => 'laravel/framework', 'version' => 'v13.46.0', 'dev' => false, 'direct' => true, 'public' => true],
            ['name' => 'symfony/console', 'version' => 'v7.2.1', 'dev' => false, 'direct' => false, 'public' => true],
            ['name' => 'acme/secret', 'version' => 'dev-main', 'dev' => false, 'direct' => false, 'public' => false],
            ['name' => 'acme/from-git', 'version' => '1.0.0', 'dev' => false, 'direct' => false, 'public' => false],
            ['name' => 'phpunit/phpunit', 'version' => '12.5.0', 'dev' => true, 'direct' => true, 'public' => true],
        ], $this->reader()->composer());
    }

    public function test_reads_npm_packages(): void
    {
        $this->writeNpm([
            '' => ['dependencies' => ['axios' => '^1.0', 'renamed' => 'npm:real-name@1.0'], 'devDependencies' => ['vite' => '^8.0'], 'optionalDependencies' => ['fsevents' => '^2.0']],
            'node_modules/axios' => $this->npmEntry('1.6.0'),
            'node_modules/renamed' => ['name' => 'real-name'] + $this->npmEntry('1.0.0'),
            'node_modules/vite' => ['dev' => true] + $this->npmEntry('8.0.0'),
            'node_modules/fsevents' => ['optional' => true] + $this->npmEntry('2.3.3'),
            'node_modules/@scope/pkg' => $this->npmEntry('3.0.0'),
            'node_modules/vite/node_modules/axios' => ['dev' => true] + $this->npmEntry('0.9.0'),
            'node_modules/shared' => ['resolved' => 'packages/shared', 'link' => true],
            'packages/shared' => ['name' => 'shared', 'version' => '1.0.0'],
            'node_modules/no-version' => ['resolved' => 'https://registry.npmjs.org/x.tgz'],
            'node_modules/from-github' => ['version' => '1.0.0', 'resolved' => 'git+ssh://git@github.com/acme/x.git#abc'],
        ]);

        $packages = $this->byNameAndVersion($this->reader()->npm());

        $this->assertSame(['axios 1.6.0', 'real-name 1.0.0', 'vite 8.0.0', 'fsevents 2.3.3', '@scope/pkg 3.0.0', 'axios 0.9.0', 'no-version unknown', 'from-github 1.0.0'], array_keys($packages));
        $this->assertSame(['dev' => false, 'direct' => true, 'public' => true], $packages['axios 1.6.0']);
        $this->assertSame(['dev' => true, 'direct' => false, 'public' => true], $packages['axios 0.9.0']);
        $this->assertTrue($packages['real-name 1.0.0']['direct']);
        $this->assertTrue($packages['fsevents 2.3.3']['direct']);
        $this->assertTrue($packages['vite 8.0.0']['dev']);
        $this->assertFalse($packages['@scope/pkg 3.0.0']['direct']);
        $this->assertFalse($packages['from-github 1.0.0']['public']);
    }

    public function test_the_same_npm_version_at_several_paths_becomes_one_entry(): void
    {
        $this->writeNpm([
            '' => ['devDependencies' => ['a' => '1']],
            'node_modules/a' => ['dev' => true] + $this->npmEntry('1.0.0'),
            'node_modules/b/node_modules/a' => $this->npmEntry('1.0.0'),
            'node_modules/c/node_modules/a' => ['version' => '1.0.0', 'resolved' => 'https://npm.acme.test/a.tgz'],
        ]);

        $this->assertSame(
            [['name' => 'a', 'version' => '1.0.0', 'dev' => false, 'direct' => true, 'public' => false]],
            $this->reader()->npm()
        );
    }

    public function test_a_bundled_package_takes_the_source_of_the_one_that_contains_it(): void
    {
        $this->writeNpm([
            '' => [],
            'node_modules/open' => $this->npmEntry('1.0.0'),
            'node_modules/open/node_modules/inner' => ['version' => '2.0.0', 'inBundle' => true],
            'node_modules/open/node_modules/inner/node_modules/deep' => ['version' => '3.0.0', 'inBundle' => true],
            'node_modules/closed' => ['version' => '1.0.0', 'resolved' => 'https://npm.acme.test/closed.tgz'],
            'node_modules/closed/node_modules/hidden' => ['version' => '4.0.0', 'inBundle' => true],
            'node_modules/orphan' => ['version' => '5.0.0', 'inBundle' => true],
        ]);

        $public = array_map(function (array $package) {
            return $package['public'];
        }, $this->byNameAndVersion($this->reader()->npm()));

        $this->assertSame([
            'open 1.0.0' => true, 'inner 2.0.0' => true, 'deep 3.0.0' => true,
            'closed 1.0.0' => false, 'hidden 4.0.0' => false, 'orphan 5.0.0' => false,
        ], $public);
    }

    public function test_names_matching_a_private_pattern_are_never_public(): void
    {
        $this->writeComposer([$this->composerPackage('acme/tool', '1.0.0'), $this->composerPackage('other/tool', '1.0.0')]);
        $this->writeNpm(['' => [], 'node_modules/@acme/ui' => $this->npmEntry('1.0.0')]);

        $reader = new LockFileReader($this->directory, ['@acme/*', 'acme/*']);

        $this->assertSame([false, true], array_column($reader->composer(), 'public'));
        $this->assertSame([false], array_column($reader->npm(), 'public'));
    }

    public function test_an_app_without_npm_has_no_list(): void
    {
        $this->assertNull($this->reader()->npm());
    }

    public function test_a_missing_composer_lock_is_an_error(): void
    {
        $this->expectException(RuntimeException::class);
        $this->reader()->composer();
    }

    public function test_a_composer_lock_without_packages_is_an_error(): void
    {
        $this->write('composer.json', '{}');
        $this->write('composer.lock', '{"content-hash": "x"}');

        $this->expectException(RuntimeException::class);
        $this->reader()->composer();
    }

    public function test_broken_json_is_an_error(): void
    {
        $this->write('package-lock.json', '{"packages": {');

        $this->expectException(RuntimeException::class);
        $this->reader()->npm();
    }

    public function test_an_old_npm_lock_file_is_an_error(): void
    {
        $this->write('package-lock.json', '{"lockfileVersion": 1, "dependencies": {"axios": {"version": "1.6.0"}}}');

        $this->expectException(RuntimeException::class);
        $this->reader()->npm();
    }

    private function reader(): LockFileReader
    {
        return new LockFileReader($this->directory);
    }

    private function byNameAndVersion(array $packages): array
    {
        $result = [];

        foreach ($packages as $package) {
            $result["{$package['name']} {$package['version']}"] = ['dev' => $package['dev'], 'direct' => $package['direct'], 'public' => $package['public']];
        }

        return $result;
    }
}
