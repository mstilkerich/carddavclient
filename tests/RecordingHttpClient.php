<?php

/*
 * CardDAV client library for PHP ("PHP-CardDavClient").
 * Licensed under the MIT license. See COPYING file in the project root for details.
 */

declare(strict_types=1);

namespace MStilkerich\Tests\CardDavClient;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class RecordingHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface> */
    private $responses;

    /** @var list<RequestInterface> */
    public $requests = [];

    /** @param list<ResponseInterface> $responses */
    public function __construct(array $responses)
    {
        $this->responses = $responses;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $response = array_shift($this->responses);
        if ($response === null) {
            throw new \RuntimeException('No response queued for test request');
        }

        return $response;
    }
}
