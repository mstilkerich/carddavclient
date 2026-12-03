<?php

/*
 * CardDAV client library for PHP ("PHP-CardDavClient").
 * Licensed under the MIT license. See COPYING file in the project root for details.
 */

declare(strict_types=1);

namespace MStilkerich\CardDavClient;

use GuzzleHttp\Psr7\Uri;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Bridges CardDAV requests to an application-supplied PSR-18 client.
 * The supplied client must not automatically follow redirects; this adapter validates every hop.
 *
 * @psalm-import-type HttpOptions from Account
 * @psalm-import-type RequestOptions from HttpClientAdapter
 * @package Internal\Communication
 */
class HttpClientAdapterPsr18 extends HttpClientAdapter
{
    /** @var ClientInterface */
    private $client;

    /** @var RequestFactoryInterface */
    private $requests;

    /** @var StreamFactoryInterface */
    private $streams;

    /** @psalm-param HttpOptions $httpOptions */
    public function __construct(
        string $baseUri,
        array $httpOptions,
        ClientInterface $client,
        RequestFactoryInterface $requests,
        StreamFactoryInterface $streams
    ) {
        parent::__construct($baseUri, $httpOptions);
        $this->client = $client;
        $this->requests = $requests;
        $this->streams = $streams;
    }

    /** @psalm-param RequestOptions $options */
    public function sendRequest(string $method, string $uri, array $options = []): ResponseInterface
    {
        $target = \Sabre\Uri\resolve($this->baseUri, $uri);
        $redirects = 0;
        $challengedForBasic = false;

        while (true) {
            $this->assertHostAllowed($target);
            $request = $this->createRequest($method, $target, $options, $challengedForBasic);
            $response = $this->client->sendRequest($request);

            if (
                !$challengedForBasic && $response->getStatusCode() === 401
                && $this->mayAuthenticate($target)
                && !$request->hasHeader('Authorization')
                && isset($this->httpOptions['username'], $this->httpOptions['password'])
                && stripos($response->getHeaderLine('WWW-Authenticate'), 'Basic') !== false
            ) {
                $challengedForBasic = true;
                continue;
            }

            if (
                ($options['allow_redirects'] ?? true) === false
                || !in_array($response->getStatusCode(), [301, 302, 307, 308], true)
                || !$response->hasHeader('Location')
            ) {
                return $response;
            }

            if ($redirects++ >= 5) {
                throw new \RuntimeException('CardDAV server redirected too many times');
            }

            $target = \Sabre\Uri\resolve($target, $response->getHeaderLine('Location'));
            $challengedForBasic = false;
            if (!in_array(strtolower((string) parse_url($target, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                throw new \RuntimeException('CardDAV server redirected to an unsupported scheme');
            }
        }
    }

    /** @psalm-param RequestOptions $options */
    private function createRequest(
        string $method,
        string $uri,
        array $options,
        bool $challengedForBasic
    ): RequestInterface {
        $request = $this->requests->createRequest($method, $uri);
        $query = $this->httpOptions['query'] ?? [];
        if ($query !== []) {
            $existingQuery = $request->getUri()->getQuery();
            $extraQuery = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            $request = $request->withUri($request->getUri()->withQuery(
                ($existingQuery === '' ? '' : $existingQuery . '&') . $extraQuery
            ));
        }

        $headers = ($options['headers'] ?? []) + ($this->httpOptions['headers'] ?? []);
        foreach ($headers as $name => $value) {
            if (strcasecmp($name, 'Authorization') === 0 && !$this->mayAuthenticate($uri)) {
                continue;
            }
            $request = $request->withHeader($name, $value);
        }

        if ($this->mayAuthenticate($uri)) {
            if (isset($this->httpOptions['bearertoken'])) {
                $request = $request->withHeader('Authorization', 'Bearer ' . $this->httpOptions['bearertoken']);
            } elseif (
                (($this->httpOptions['preemptive_basic_auth'] ?? false) || $challengedForBasic)
                && isset($this->httpOptions['username'], $this->httpOptions['password'])
            ) {
                $request = $request->withHeader(
                    'Authorization',
                    'Basic ' . base64_encode($this->httpOptions['username'] . ':' . $this->httpOptions['password'])
                );
            }
        }

        if (isset($options['body'])) {
            $request = $request->withBody($this->streams->createStream($options['body']));
        }

        return $request;
    }

    /**
     * Applies the application's host policy to every hop, like the Guzzle
     * adapter does with its middleware.
     *
     * Note what this does *not* do: the Guzzle middleware also binds cURL to the
     * addresses the callback was given (`CURLOPT_RESOLVE`) so a second lookup
     * cannot return another address. A PSR-18 client resolves the host itself,
     * so that binding is the client's responsibility — `Account::withHttpClient()`
     * refuses to attach a client to an account with a host policy unless the
     * caller confirms the client enforces it.
     */
    private function assertHostAllowed(string $uri): void
    {
        $callback = $this->httpOptions['allow_host_callback'] ?? null;

        if (isset($callback)) {
            (new ConnectionGuard($callback))->checkUri(new Uri($uri));
        }
    }
}
