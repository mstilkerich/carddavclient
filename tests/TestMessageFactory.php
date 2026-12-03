<?php

/*
 * CardDAV client library for PHP ("PHP-CardDavClient").
 * Licensed under the MIT license. See COPYING file in the project root for details.
 */

declare(strict_types=1);

namespace MStilkerich\Tests\CardDavClient;

use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Stream;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;

final class TestMessageFactory implements RequestFactoryInterface, StreamFactoryInterface
{
    /** @param string|UriInterface $uri */
    public function createRequest(string $method, $uri): RequestInterface
    {
        return new Request($method, $uri);
    }

    public function createStream(string $content = ''): StreamInterface
    {
        $resource = fopen('php://temp', 'w+');
        if ($resource === false) {
            throw new \RuntimeException('Could not create test stream');
        }
        fwrite($resource, $content);
        rewind($resource);

        return new Stream($resource);
    }

    public function createStreamFromFile(string $filename, string $mode = 'r'): StreamInterface
    {
        $resource = fopen($filename, $mode);
        if ($resource === false) {
            throw new \RuntimeException('Could not open test stream');
        }

        return new Stream($resource);
    }

    /** @param resource $resource */
    public function createStreamFromResource($resource): StreamInterface
    {
        return new Stream($resource);
    }
}
