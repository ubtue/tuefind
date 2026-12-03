<?php

/**
 * DSpace 8 REST API implementation (replacement for DSpace6)
 *
 * Documentation:
 * - https://wiki.lyrasis.org/display/DSDOC8x/REST+API
 * - https://github.com/DSpace/RestContract
 *
 * Demo instance:
 * - https://demo.dspace.org/server/api
 *
 * IMPORTANT: $baseUrl must now point to the REST root, e.g.
 *   https://dspace.example.org/server/api
 * (in DSpace 6 it was https://host/rest).
 */

namespace TueFind\Service;

class DSpace8 {

    const ENDPOINT_AUTHN_LOGIN = '/authn/login';
    const ENDPOINT_AUTHN_LOGOUT = '/authn/logout';
    const ENDPOINT_AUTHN_STATUS = '/authn/status';

    const ENDPOINT_COMMUNITIES = '/core/communities';
    const ENDPOINT_COLLECTIONS = '/core/collections';

    const ENDPOINT_WORKSPACE_ITEM = '/submission/workspaceitems';

    const HEADER_XSRF_REQUEST = 'X-XSRF-TOKEN';
    const HEADER_XSRF_RESPONSE = 'DSPACE-XSRF-TOKEN';

    const HEADER_ACCEPT = 'Accept';
    const HEADER_AUTHORIZATION = 'Authorization';
    const HEADER_CONTENT_DISPOSITION = 'Content-Disposition';
    const HEADER_CONTENT_LENGTH = 'Content-Length';
    const HEADER_CONTENT_TRANSFER_ENCODING = 'Content-Transfer-encoding';
    const HEADER_CONTENT_TYPE = 'Content-Type';

    const METHOD_GET = 'GET';
    const METHOD_PATCH = 'PATCH';
    const METHOD_POST = 'POST';

    // DSpace 7+ limits the maximum page size (default: 100), so we have to paginate.
    const PAGE_SIZE = 100;

    protected $baseUrl;
    protected $username;
    protected $password;

    /** JWT, received on login (header "Authorization: Bearer ...") */
    protected $bearerToken = null;

    /** CSRF token, DSpace sends a new one in header DSPACE-XSRF-TOKEN */
    protected $csrfToken = null;

    public function __construct(string $baseUrl, string $username, string $password)
    {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->username = trim($username);
        $this->password = trim($password);
    }

    protected $curlHandle = null;

    public function __destruct()
    {
        if ($this->curlHandle !== null) {
            curl_close($this->curlHandle);
        }
    }

    /**
     * Call the API & return its result
     *
     * @param string       $endpoint One of the ENDPOINT_... class constants (+ path/query)
     * @param string       $method   One of the METHOD_... class constants
     * @param array        $headers  Additional headers (name => value)
     * @param string|array $data     Request body (string) or array with CURLFile for multipart
     * @param bool         $retry    Internal: retry once if CSRF token was refreshed
     *
     * @return mixed The decoded JSON response (null if empty).
     */
    protected function call(string $endpoint, string $method, array $headers=[], $data=null, bool $retry=true)
    {
        $fullUrl = $this->baseUrl . $endpoint;

        if ($this->curlHandle === null) {
            $this->curlHandle = curl_init();
        } else {
            curl_reset($this->curlHandle); // reset options, connection and cookies remain
        }
        $curlHandle = $this->curlHandle;

        curl_setopt($curlHandle, CURLOPT_URL, $fullUrl);
        curl_setopt($curlHandle, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curlHandle, CURLOPT_CUSTOMREQUEST, $method);
        curl_setopt($curlHandle, CURLOPT_USERAGENT, 'TueFind/1.0 (DSpace client)');
        curl_setopt($curlHandle, CURLOPT_COOKIEFILE, ''); // cookie-engine in memory, without file

        if (!isset($headers[self::HEADER_ACCEPT])) {
            $headers[self::HEADER_ACCEPT] = 'application/json';
        }
        if ($this->bearerToken !== null) {
            $headers[self::HEADER_AUTHORIZATION] = $this->bearerToken;
        }
        if ($this->csrfToken !== null) {
            $headers[self::HEADER_XSRF_REQUEST] = $this->csrfToken;
        }

        $curlHeaders = [];
        foreach ($headers as $headerName => $headerValue) {
            $curlHeaders[] = $headerName . ': ' . $headerValue;
        }
        curl_setopt($curlHandle, CURLOPT_HTTPHEADER, $curlHeaders);

        if ($data !== null && $data !== '') {
            curl_setopt($curlHandle, CURLOPT_POSTFIELDS, $data);
        }

        $responseHeaders = [];
        curl_setopt($curlHandle, CURLOPT_HEADERFUNCTION, function ($ch, $line) use (&$responseHeaders) {
            $parts = explode(':', $line, 2);
            if (count($parts) == 2) {
                $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        });

        $body = curl_exec($curlHandle);
        if ($body === false) {
            $error = curl_error($curlHandle);
            throw new \Exception('Error when calling ' . $fullUrl . ' (method: ' . $method . '), message: ' . $error);
        }
        $httpCode = curl_getinfo($curlHandle, CURLINFO_RESPONSE_CODE);

        $oldCsrfToken = $this->csrfToken;
        $csrfHeader = strtolower(self::HEADER_XSRF_RESPONSE);
        if (isset($responseHeaders[$csrfHeader])) {
            $this->csrfToken = $responseHeaders[$csrfHeader];
        }
        if (isset($responseHeaders['authorization']) && stripos($responseHeaders['authorization'], 'Bearer ') === 0) {
            $this->bearerToken = $responseHeaders['authorization'];
        }

        if ($httpCode == 403 && $retry && $this->csrfToken !== null && $this->csrfToken !== $oldCsrfToken) {
            return $this->call($endpoint, $method, $headers, $data, false);
        }

        if ($httpCode >= 400) {
            throw new \Exception('Error when calling ' . $fullUrl . ' (method: ' . $method . '), HTTP ' . $httpCode . ': ' . $body);
        }

        if ($body === '' || $httpCode == 204) {
            return null;
        }
        return json_decode($body);
    }

    /**
     * Fetch all pages of a paginated HAL collection.
     *
     * @param string $endpoint     Endpoint, may already contain a query string
     * @param string $embeddedKey  Key below "_embedded", e.g. "collections"
     *
     * @return array
     */
    protected function getAllPages(string $endpoint, string $embeddedKey): array
    {
        $result = [];
        $page = 0;
        $separator = (strpos($endpoint, '?') === false) ? '?' : '&';

        do {
            $response = $this->call($endpoint . $separator . 'size=' . self::PAGE_SIZE . '&page=' . $page, self::METHOD_GET);
            if (isset($response->_embedded->$embeddedKey)) {
                $result = array_merge($result, $response->_embedded->$embeddedKey);
            }
            $totalPages = $response->page->totalPages ?? 1;
            $page++;
        } while ($page < $totalPages);

        return $result;
    }

    /**
     * @return array of collection objects
     */
    protected function getCollections(string $communityId=null)
    {
        if (isset($communityId))
            return $this->getAllPages(self::ENDPOINT_COMMUNITIES . '/' . urlencode($communityId) . '/collections', 'collections');
        else
            return $this->getAllPages(self::ENDPOINT_COLLECTIONS, 'collections');
    }

    public function getCollectionByName(string $name, string $communityId=null)
    {
        $result = null;

        $collections = $this->getCollections($communityId);
        foreach ($collections as $collection) {
            if ($collection->name == $name) {
                if ($result != null)
                    throw new \Exception('Multiple collections found with the same name: ' . $name);
                $result = $collection;
            }
        }

        if ($result == null)
            throw new \Exception('Collection not found: ' . $name);

        return $result;
    }

    /**
     * Try to login using the given credentials.
     *
     * @throws \Exception
     */
    public function login()
    {
        $cookiePath = $this->getCookiePath();
        if (file_exists($cookiePath)) {
            unlink($cookiePath);
        }
    
        $this->bearerToken = null;
        $this->csrfToken = null;

        // 1) Any GET request returns a fresh CSRF token (header + cookie)
        $this->call(self::ENDPOINT_AUTHN_STATUS, self::METHOD_GET);

        // 2) Login, JWT is returned in the "Authorization" response header
        $params = ['user' => $this->username, 'password' => $this->password];
        $postData = http_build_query($params);
        $headers = [self::HEADER_CONTENT_TYPE => 'application/x-www-form-urlencoded'];

        $this->call(self::ENDPOINT_AUTHN_LOGIN, self::METHOD_POST, $headers, $postData);

        if ($this->bearerToken === null) {
            throw new \Exception('Login failed: no bearer token received from DSpace');
        }
    }

    public function logout()
    {
        $this->call(self::ENDPOINT_AUTHN_LOGOUT, self::METHOD_POST);
        $this->bearerToken = null;
    }

    protected function getCookiePath(): string
    {
        return sys_get_temp_dir() . '/DSpaceCookies_' . md5($this->baseUrl . $this->username);
    }

    public function addWorkspaceItem(string $documentUrl, string $collectionId)
    {
        $endpointUrl = self::ENDPOINT_WORKSPACE_ITEM;

        // POST the whole file
        $fileHandle = fopen($documentUrl, "rb");
        $fileContents = stream_get_contents($fileHandle);
        fclose($fileHandle);

        $requestData = '';
        $boundary = '---------------------------6549703717952841723022740979';

        $requestData = '--' . $boundary . "\r\n";
        $requestData .= self::HEADER_CONTENT_DISPOSITION . ': form-data; name="owningCollection"' . "\r\n\r\n";
        $requestData .= $collectionId . "\r\n";

        $requestData .= '--' . $boundary . "\r\n";
        $requestData .= self::HEADER_CONTENT_DISPOSITION . ': form-data; name="file"; filename="' . basename($documentUrl) . '"' . "\r\n";
        $requestData .= self::HEADER_CONTENT_TYPE . ': application/pdf' . "\r\n\r\n";
        $requestData .= self::HEADER_CONTENT_TRANSFER_ENCODING . ': binary' . "\r\n\r\n";
        $requestData .= $fileContents . "\r\n\r\n";
        $requestData .= '--' . $boundary . '--' . "\r\n";

        $headers = [self::HEADER_CONTENT_TYPE => 'multipart/form-data; boundary=' . $boundary,
                    self::HEADER_CONTENT_LENGTH => strlen($requestData),
                    self::HEADER_AUTHORIZATION => 'Bearer ' . $this->bearerToken,
        ];

        $result = $this->call($endpointUrl, self::METHOD_POST, $headers, $requestData);
        return $result->_embedded->workspaceitems[0];
    }

    /**
     * Update metadata for an existing workspace item in DSpace 8.
     *
     * @param string $id            The DSpace ID of the existing workspace item
     * @param array  $metadata      The metadata, as produced by TueFind\MetadataVocabulary\DSpace
     * @param string $targetSection Target form section name (e.g. 'publicationStep' or 'traditionalpageone')
     * @param bool   $grantLicense  Whether to grant the deposit license (/sections/license/granted)
     */
    public function updateWorkspaceItem(
        string $id,
        array $metadata,
        string $targetSection = 'publicationStep',
        bool $grantLicense = false
    ) {
        $requestData = [];

        foreach ($metadata as $metaKey => $metaValue) {
            if ($metaValue === null || $metaValue === '' || $metaValue === []) {
                continue;
            }

            // Normalize section prefix if metadata vocabulary still outputs traditionalpageone
            $normalizedKey = preg_replace(
                '#^/sections/[^/]+/#',
                '/sections/' . $targetSection . '/',
                (string) $metaKey
            );

            // Extract plain field name (e.g. 'dc.contributor.author') for switch matching
            $fieldName = basename($normalizedKey);

            if ($fieldName === 'dc.language.iso') {
                $dsValueArray = [];
                $languages = is_array($metaValue) ? $metaValue : explode(',', (string) $metaValue);

                foreach ($languages as $lang) {
                    $lang = trim((string) $lang);
                    if ($lang !== '') {
                        $dsValueArray[] = [
                            'value' => $lang,
                            'language' => null,
                        ];
                    }
                }

                if ($dsValueArray !== []) {
                    $requestData[] = [
                        'op' => 'add',
                        'path' => $normalizedKey,
                        'value' => $dsValueArray,
                    ];
                }
                continue;
            }

            $rawValues = is_array($metaValue) ? $metaValue : [$metaValue];
            $dsValueArray = [];

            foreach ($rawValues as $singleValue) {
                $singleValue = trim((string) $singleValue);
                if ($singleValue === '') {
                    continue;
                }

                $valueObj = [
                    'value' => $singleValue,
                    'display' => $singleValue,
                    'language' => null,
                ];

                if ($fieldName === 'dc.contributor.author') {
                    $parts = explode(';', $singleValue, 2);
                    $authorName = trim($parts[0]);
                    $valueObj['value'] = $authorName;
                    $valueObj['display'] = $authorName;
                    $valueObj['confidence'] = 600;

                    if (!empty($parts[1])) {
                        $valueObj['authority'] = trim($parts[1]);
                    }
                }

                $dsValueArray[] = $valueObj;
            }

            if ($dsValueArray !== []) {
                $requestData[] = [
                    'op' => 'add',
                    'path' => $normalizedKey,
                    'value' => $dsValueArray,
                ];
            }
        }

        if ($grantLicense) {
            $requestData[] = [
                'op' => 'add',
                'path' => '/sections/license/granted',
                'value' => true,
            ];
        }

        $requestDataJson = json_encode($requestData, JSON_THROW_ON_ERROR);

        $headers = [
            self::HEADER_CONTENT_TYPE => 'application/json',
            self::HEADER_AUTHORIZATION => 'Bearer ' . $this->bearerToken,
        ];

        return $this->call(
            self::ENDPOINT_WORKSPACE_ITEM . '/' . urlencode($id),
            self::METHOD_PATCH,
            $headers,
            $requestDataJson
        );
    }

}