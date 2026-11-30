<?php

declare(strict_types=1);

namespace Snobol\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Guards the PIE metadata published through bindings/php/composer.json.
 *
 * Packagist serves this manifest to PIE, which resolves the build path and
 * the download strategy from the top-level "php-ext" section. The values are
 * contract, not defaults: dropping the section silently sends PIE to the
 * repository root (where no config.m4 exists) and makes it ignore the
 * pre-built release binaries. This test fails when the section or any of its
 * values drifts from openspec/specs/packagist-publish/spec.md.
 */
class ComposerManifestTest extends TestCase
{
    private const MANIFEST = __DIR__ . '/../../composer.json';

    /** @return array<string, mixed> */
    private function manifest(): array
    {
        $this->assertFileExists(
            self::MANIFEST,
            'The binding manifest composer.json must exist'
        );

        return json_decode(
            (string) file_get_contents(self::MANIFEST),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
    }

    /** @return array<string, mixed> */
    private function phpExt(): array
    {
        $manifest = $this->manifest();
        $this->assertArrayHasKey(
            'php-ext',
            $manifest,
            'composer.json must declare a top-level "php-ext" section for PIE'
        );
        $this->assertIsArray(
            $manifest['php-ext'],
            'The "php-ext" section must be a JSON object'
        );

        return $manifest['php-ext'];
    }

    public function testPackageName(): void
    {
        $manifest = $this->manifest();
        $this->assertArrayHasKey('name', $manifest);
        $this->assertSame('libsnobol4/snobol', $manifest['name']);
    }

    public function testPackageTypeIsPhpExt(): void
    {
        $manifest = $this->manifest();
        $this->assertArrayHasKey('type', $manifest);
        $this->assertSame('php-ext', $manifest['type']);
    }

    public function testPhpExtSectionIsDeclared(): void
    {
        $this->phpExt();
    }

    public function testExtensionName(): void
    {
        $phpExt = $this->phpExt();
        $this->assertArrayHasKey(
            'extension-name',
            $phpExt,
            'php-ext.extension-name must be declared'
        );
        $this->assertSame('snobol', $phpExt['extension-name']);
    }

    public function testBuildPathPointsAtTheExtensionDirectory(): void
    {
        $phpExt = $this->phpExt();
        $this->assertArrayHasKey(
            'build-path',
            $phpExt,
            'php-ext.build-path must be declared'
        );
        $this->assertSame('bindings/php', $phpExt['build-path']);
    }

    public function testDownloadUrlMethodPrefersThePrePackagedBinary(): void
    {
        $phpExt = $this->phpExt();
        $this->assertArrayHasKey(
            'download-url-method',
            $phpExt,
            'php-ext.download-url-method must be declared'
        );
        $this->assertSame(
            ['pre-packaged-binary', 'composer-default'],
            $phpExt['download-url-method'],
            'PIE tries the methods in order; the pre-packaged binary must win over the source archive'
        );
    }
}
