<?php

namespace TueFind\Http;

use GuzzleHttp\Client;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;
use VuFind\Exception\HttpDownloadException;

class CachingDownloader extends \VuFind\Http\CachingDownloader implements \Psr\Log\LoggerAwareInterface
{
    use \VuFind\Log\LoggerAwareTrait;

    protected bool $useProxy = false;

    public function setUseProxy(bool $useProxy): void
    {
        $this->useProxy = $useProxy;
    }

    /**
     * Get proxy configuration.
     *
     * @return array<string, mixed>
     */
    protected function getProxyConfig(): array
    {
        // If the proxy is disabled, return an empty array to avoid using it.
        $config = $this->configManager->getConfigArray('config');
        return $config['Proxy'] ?? [];
    }

    /**
     * Build Guzzle options for request with proxy support.
     *
     * @param array $headers
     * @return array<string, mixed>
     */
    protected function buildProxyClientConfig(): array
    {
        $proxyConfig = $this->getProxyConfig();

        if (empty($proxyConfig['host'])) {
            throw new \RuntimeException('Proxy requested, but [Proxy] host is not configured');
        }

        $curlOptions = [CURLOPT_PROXY => $proxyConfig['host']];

        if (!empty($proxyConfig['port'])) {
            $curlOptions[CURLOPT_PROXYPORT] = (int)$proxyConfig['port'];
        }

        $curlOptions[CURLOPT_PROXYTYPE] = match ($proxyConfig['type'] ?? 'http') {
            'socks5' => CURLPROXY_SOCKS5,
            'socks5_hostname' => CURLPROXY_SOCKS5_HOSTNAME,
            default => CURLPROXY_HTTP,
        };

        return [
            RequestOptions::CURL => $curlOptions,
            RequestOptions::CONNECT_TIMEOUT => 5,
            RequestOptions::TIMEOUT => 15,
            'http_errors' => false,
        ];
    }

    /**
     * Execute a GET request and guarantee to reset $useProxy.
     *
     * @param string $url
     * @param array  $headers
     * @return ResponseInterface
     */
    protected function sendGetRequest(string $url, array $headers): ResponseInterface
    {
        $useProxy = $this->useProxy;

        try {
            if (!$useProxy) {
                return $this->guzzleService->get($url, [], null, $headers);
            }

            $client = new Client($this->buildProxyClientConfig());
            return $client->request('GET', $url, [
                RequestOptions::HEADERS => $headers,
            ]);
        } finally {
            // Reset the proxy flag always — both on success and on exception
            $this->useProxy = false;
        }
    }

    public function download(
        $url,
        $params = [],
        ?callable $decodeCallback = null
    ) {
        $cache = $this->getDownloaderCache();
        $cacheItemKey = md5($url . http_build_query($params));

        if ($this->logger) {
            $this->logger->debug("CachingDownloader: downloading URL $url (key: $cacheItemKey)");
        }

        try {
            $headers = $params;
            $response = $this->sendGetRequest($url, $headers);
        } catch (\Throwable $e) {
            throw new HttpDownloadException(
                'HttpService download failed (error)',
                $url,
                null,
                null,
                null,
                $e
            );
        }

        $body = $response->getBody()->getContents();
        $response->getBody()->rewind();
        if ($response->getStatusCode() != 200) {
            throw new HttpDownloadException(
                'HttpService download failed (not ok)',
                $url,
                $response->getStatusCode(),
                $response->getHeaders(),
                $body
            );
        }

        $finalValue = $decodeCallback !== null
            ? $decodeCallback($response, $url) : $body;
        if ($cache) {
            $cache->addItem($cacheItemKey, $finalValue);
        }

        return $finalValue;
    }
}
