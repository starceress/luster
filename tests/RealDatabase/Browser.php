<?php

declare(strict_types=1);

namespace Luster\Tests\RealDatabase;

use CurlHandle;
use RuntimeException;

/**
 * A very small web browser: it keeps cookies, follows redirects, and remembers the
 * last CSRF token it saw so forms can be sent back with it, like a real one would.
 */
final class Browser
{
    private readonly CurlHandle $curl;

    private string $csrf = '';

    public function __construct(private readonly string $baseUrl)
    {
        $this->curl = curl_init();
        curl_setopt_array($this->curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 8,
            CURLOPT_TIMEOUT        => 180,
            CURLOPT_COOKIEFILE     => '', // an empty name turns on the in-memory cookie jar
            CURLOPT_HTTPHEADER     => ['Expect:'],
        ]);
    }

    public function get(string $path): Page
    {
        curl_setopt_array($this->curl, [
            CURLOPT_URL     => $this->baseUrl . $path,
            CURLOPT_HTTPGET => true,
        ]);

        return $this->send();
    }

    /** @param array<string, mixed> $fields */
    public function post(string $path, array $fields = []): Page
    {
        $fields += ['_csrf' => $this->csrf];

        curl_setopt_array($this->curl, [
            CURLOPT_URL        => $this->baseUrl . $path,
            CURLOPT_POST       => true,
            CURLOPT_POSTFIELDS => http_build_query($fields),
        ]);

        return $this->send();
    }

    /**
     * Sends a form with a file in it, the way a browser sends an upload.
     *
     * @param array<string, string> $fields
     */
    public function upload(string $path, string $fileField, string $filePath, array $fields = []): Page
    {
        $fields += ['_csrf' => $this->csrf];
        // The file's bytes, not a CURLFile: curl keeps a CURLFile open until this
        // browser is gone, and Windows can't delete an open file, so the site's
        // folder was left behind in the temp folder after every run.
        $bytes = file_get_contents($filePath);
        if ($bytes === false) {
            throw new RuntimeException('Could not read ' . $filePath);
        }
        $fields[$fileField] = new \CURLStringFile($bytes, basename($filePath), 'application/zip');

        curl_setopt_array($this->curl, [
            CURLOPT_URL        => $this->baseUrl . $path,
            CURLOPT_POST       => true,
            CURLOPT_POSTFIELDS => $fields,
        ]);

        return $this->send();
    }

    private function send(): Page
    {
        $body = curl_exec($this->curl);
        if (!is_string($body)) {
            throw new RuntimeException('The web server did not answer: ' . curl_error($this->curl));
        }

        $page  = new Page(
            (int) curl_getinfo($this->curl, CURLINFO_RESPONSE_CODE),
            (string) curl_getinfo($this->curl, CURLINFO_EFFECTIVE_URL),
            $body,
            (string) curl_getinfo($this->curl, CURLINFO_CONTENT_TYPE),
        );

        $token = $page->hiddenValue('_csrf');
        if ($token !== '') {
            $this->csrf = $token;
        }

        return $page;
    }
}
