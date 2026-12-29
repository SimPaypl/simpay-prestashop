<?php

declare(strict_types=1);

namespace SimPaypl\PrestaShop\Update;

use Configuration;
use Tools;

final class UpdateChecker
{
    private const ENDPOINT = 'https://api.simpay.pl/ecommerce/plugin/prestashop/version/';
    private const TTL_SECONDS = 3600;

    /** The only address a package may be installed from. */
    private const PACKAGE_URL = 'https://github.com/SimPaypl/simpay-prestashop/releases/download/v%s/simpay-prestashop.zip';
    private const PACKAGE_DIR = _PS_ROOT_DIR_ . '/var/modules/simpay/';

    private const CONFIG_LATEST_VERSION = 'SIMPAY_UPDATE_LATEST_VERSION';
    private const CONFIG_ZIP_URL = 'SIMPAY_UPDATE_ZIP_URL';
    private const CONFIG_CHECKED_AT = 'SIMPAY_UPDATE_CHECKED_AT';

    private ?string $moduleVersion = null;

    public function __construct(?\Module $module = null)
    {
        $this->moduleVersion = $module?->version;
    }

    /**
     * Returns update data if a newer version is available, otherwise null.
     * Array format: ['latest_version' => string, 'zip_url' => string, 'checked_at' => int, 'package_path' => ?string]
     * `package_path` is a verified local ZIP PrestaShop can install, null when only the download link can be offered.
     */
    public function getUpdateIfAvailable(): ?array
    {
        if ($this->moduleVersion === '') {
            return null;
        }

        $cache = $this->readCache();

        if ($this->isFresh($cache)) {
            return $this->buildResultIfNewer($cache, $this->moduleVersion);
        }

        // When the check fails, keep the last known version and try again after the TTL,
        // so an unavailable API does not slow down every Back Office page
        $latest = $this->fetchLatest() ?? $cache;

        $payload = [
            'latest_version' => $latest['latest_version'],
            'zip_url' => $latest['zip_url'],
            'checked_at' => time(),
        ];

        $this->writeCache($payload);

        if ($this->buildResultIfNewer($payload, $this->moduleVersion)) {
            $this->downloadPackage($payload['latest_version'], $payload['zip_url']);
        }

        return $this->buildResultIfNewer($payload, $this->moduleVersion);
    }

    private function buildResultIfNewer(array $cache, string $currentVersion): ?array
    {
        $latest = (string) ($cache['latest_version'] ?? '');
        $zipUrl = (string) ($cache['zip_url'] ?? '');

        if ($latest === '' || $zipUrl === '') {
            return null;
        }

        if (version_compare($latest, $currentVersion, '<=')) {
            return null;
        }

        return [
            'latest_version' => $latest,
            'zip_url' => $zipUrl,
            'checked_at' => (int) ($cache['checked_at'] ?? 0),
            'package_path' => is_file($this->packagePath($latest)) ? $this->packagePath($latest) : null,
        ];
    }

    private function packagePath(string $version): string
    {
        return self::PACKAGE_DIR . 'simpay-' . basename($version) . '.zip';
    }

    /**
     * PrestaShop cannot install straight from GitHub (it only accepts the application/zip content type)
     * and has no rollback, so the package is downloaded and checked before the update is offered.
     */
    private function downloadPackage(string $version, string $zipUrl): void
    {
        // Older versions show the "Upgrade" button but do not install the package it points to
        if (version_compare(_PS_VERSION_, '8.0.2', '<')) {
            return;
        }

        $path = $this->packagePath($version);
        if (is_file($path) || $zipUrl !== sprintf(self::PACKAGE_URL, $version)) {
            return;
        }

        $tmpPath = $path . '.' . uniqid('', true) . '.tmp';

        try {
            if (!is_dir(self::PACKAGE_DIR) && !@mkdir(self::PACKAGE_DIR, 0755, true) && !is_dir(self::PACKAGE_DIR)) {
                return;
            }

            $content = Tools::file_get_contents($zipUrl, false, null, 15);
            if (!is_string($content) || @file_put_contents($tmpPath, $content) !== strlen($content)) {
                return;
            }

            if (!$this->isValidPackage($tmpPath, $version)) {
                return;
            }

            array_map('unlink', glob(self::PACKAGE_DIR . 'simpay-*.zip') ?: []);
            rename($tmpPath, $path);
        } catch (\Throwable $e) {
            // The notice with the download link stays available
        } finally {
            @unlink($tmpPath);
        }
    }

    private function isValidPackage(string $path, string $version): bool
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        try {
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = (string) $zip->getNameIndex($i);
                // Reading an entry verifies its checksum
                if (!str_starts_with($name, 'simpay/') || @$zip->getFromIndex($i) === false) {
                    return false;
                }
            }

            $moduleFile = (string) $zip->getFromName('simpay/simpay.php');

            return str_contains($moduleFile, sprintf("\$this->version = '%s';", $version));
        } finally {
            $zip->close();
        }
    }

    /**
     * Fetches latest version data from API and validates URL.
     */
    private function fetchLatest(): ?array
    {
        try {
            $response = $this->httpGet(self::ENDPOINT, 3);
            $json = json_decode($response, true);

            if (!is_array($json) || empty($json['success']) || empty($json['data'])) {
                return null;
            }

            $data = (array) $json['data'];
            $latestVersion = (string) ($data['version'] ?? '');
            $zipUrl = (string) ($data['zip_url'] ?? '');

            if ($latestVersion === '' || !$this->isValidUrl($zipUrl)) {
                return null;
            }

            if (!$this->isUrlReachable($zipUrl, 3)) {
                return null;
            }

            return [
                'latest_version' => $latestVersion,
                'zip_url' => $zipUrl,
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function httpGet(string $url, int $timeout): string
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => $timeout,
                'method' => 'GET',
                'header' => "Accept: application/json\r\n",
            ],
        ]);

        $raw = Tools::file_get_contents($url, false, $context);

        return is_string($raw) ? $raw : '';
    }

    private function isValidUrl(string $url): bool
    {
        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            return false;
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);

        return in_array($scheme, ['http', 'https'], true);
    }

    /**
     * Lightweight URL check (HEAD/GET) with short timeout.
     */
    private function isUrlReachable(string $url, int $timeout): bool
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_NOBODY, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            return $code >= 200 && $code < 400;
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => $timeout,
                'method' => 'HEAD',
            ],
        ]);

        $headers = @get_headers($url, true, $context);

        if (!is_array($headers) || empty($headers[0])) {
            return false;
        }

        return preg_match('/\s(2\d\d|3\d\d)\s/', (string) $headers[0]) === 1;
    }

    private function readCache(): array
    {
        return [
            'latest_version' => (string) Configuration::get(self::CONFIG_LATEST_VERSION),
            'zip_url' => (string) Configuration::get(self::CONFIG_ZIP_URL),
            'checked_at' => (int) Configuration::get(self::CONFIG_CHECKED_AT),
        ];
    }

    private function writeCache(array $payload): void
    {
        Configuration::updateValue(self::CONFIG_LATEST_VERSION, (string) ($payload['latest_version'] ?? ''));
        Configuration::updateValue(self::CONFIG_ZIP_URL, (string) ($payload['zip_url'] ?? ''));
        Configuration::updateValue(self::CONFIG_CHECKED_AT, (int) ($payload['checked_at'] ?? time()));
    }

    private function isFresh(array $cache): bool
    {
        $checkedAt = (int) ($cache['checked_at'] ?? 0);
        if ($checkedAt <= 0) {
            return false;
        }

        $age = time() - $checkedAt;

        return $age >= 0 && $age < self::TTL_SECONDS;
    }
}
