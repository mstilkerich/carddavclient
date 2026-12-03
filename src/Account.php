<?php

/*
 * CardDAV client library for PHP ("PHP-CardDavClient").
 *
 * Copyright (c) 2020-2026 Michael Stilkerich <ms@mike2k.de>
 * Licensed under the MIT license. See COPYING file in the project root for details.
 */

declare(strict_types=1);

namespace MStilkerich\CardDavClient;

use MStilkerich\CardDavClient\XmlElements\ElementNames as XmlEN;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Represents an account on a CardDAV Server.
 *
 * @psalm-type HttpOptions = array{
 *   username?: string,
 *   password?: string,
 *   bearertoken?: string,
 *   verify?: bool|string,
 *   ssl_key?: string | non-empty-list<string>,
 *   cert?: string | non-empty-list<string>,
 *   preemptive_basic_auth?: bool,
 *   query?: array<string, string>,
 *   headers?: array<string, string | list<string>>,
 *   auth_origin_callback?: callable(string, string): bool,
 *   allow_host_callback?: callable(string, int, list<string>): bool,
 * }
 *
 * @psalm-type SerializedAccount = HttpOptions & array{discoveryUri: string, baseUrl?: ?string}
 *
 * @package Public\Entities
 */
class Account implements \JsonSerializable
{
    /**
     * Options for the HTTP communication, including authentication credentials.
     * @var HttpOptions
     */
    private $httpOptions;

    /**
     * Client supplied by the application to send all requests of this account, if any.
     * @var ?ClientInterface
     */
    private $psr18Client;

    /** @var ?RequestFactoryInterface */
    private $psr18RequestFactory;

    /** @var ?StreamFactoryInterface */
    private $psr18StreamFactory;

    /**
     * URI originally used to discover the account.
     * Example: _example.com_
     * @var string
     */
    private $discoveryUri;

    /**
     * URL of the discovered CardDAV server, with empty path. May be null if not discovered yet.
     * Example: _https://carddav.example.com:443_
     * @var ?string
     */
    private $baseUrl;

    /**
     * Construct a new Account object.
     *
     * @param string $discoveryUri
     *  The URI to use for service discovery. This can be a partial URI, in the simplest case just a domain name. Note
     *  that if no protocol is given, https will be used. Unencrypted HTTP will only be done if explicitly given (e.g.
     *  _http://example.com_).
     * @psalm-param string|HttpOptions $httpOptions
     * @param string|array $httpOptions
     *  The options for HTTP communication, including authentication credentials.
     *  An array with any of the keys (if no password is needed, the array may be empty, e.g. GSSAPI/Kerberos):
     *    - username/password: The username and password for mechanisms requiring such credentials (e.g. Basic, Digest)
     *    - bearertoken: The token to use for Bearer authentication (OAUTH2)
     *    - verify: How to verify the server-side HTTPS certificate. True (the default) enables certificate
     *                  verification against the default CA bundle of the OS, false disables certificate verification
     *                  (note that this defeats the purpose of HTTPS and opens the door for man in the middle attacks).
     *                  Set to the path of a PEM file containing a custom CA bundle to perform verification against a
     *                  custom set of certification authorities.
     *    - ssl_key: The path to the private key to use for mututal TLS verification, cannot be used with
     *                  disabled verification, Guzzle will accept an array as well as a string, with the first element
     *                  of the array being the filepath and the second being the password
     *    - cert: The path to the PEM formatted client side certificate (password can be specified analog to ssl_key)
     *    - preemptive_basic_auth: Set to true to always submit an Authorization header for HTTP Basic authentication
     *      (username and password options also required in this case) even if not challenged by the server. This may be
     *      required in rare use cases where the server allows unauthenticated access and will not challenge the client.
     *    - query: Query options to append to every URL queried for this account, as an associative array of query
     *             options and values.
     *    - headers: Headers to add to each request sent for this account, an associative array mapping header name to
     *               header value (string) or header values (list<string>). Note that these headers are sent with all
     *               requests, including requests to other origins than that of the CardDAV server (e.g. after
     *               redirects), with the exception of Authorization and Cookie headers, which the HTTP client library
     *               removes on redirects to other origins. Do not use this option to pass credentials, use the
     *               username/password or bearertoken options instead.
     *    - auth_origin_callback: The credentials are only sent to the origin (scheme, host and port) of the URL of
     *      the resource the request is made for (or the base URL of this Account for requests not related to a
     *      specific resource). A callback function `function (string $targetUri, string $baseUri): bool` can be given
     *      to decide whether the credentials may be sent with a request to a different origin, e.g. after a redirect.
     *      $targetUri is the URI of the request, $baseUri the URI the credentials are bound to. Return true to send
     *      the credentials to $targetUri. The callback is not consulted for redirects that are followed by the HTTP
     *      client library automatically; credentials are never sent to a different origin for those. Credentials are
     *      never sent over plain HTTP if $baseUri uses HTTPS, regardless of the callback. Note that this option is
     *      not included in the serialized form of the Account ({@see Account::jsonSerialize()}) and must be set again
     *      after reconstructing the Account, e.g. using {@see Account::setAuthOriginCallback()}. During discovery, the
     *      callback
     *      is also consulted for servers outside the discovery domain, see
     *      {@see Services\Discovery::discoverAddressbooks()}.
     *    - allow_host_callback: A callback function
     *      `function (string $host, int $port, array $addresses): bool` that decides whether a request may be sent
     *      to a host. It allows the application to restrict the hosts that can be accessed, for example to prevent
     *      users who can choose the server of an account from accessing services in the internal network of the
     *      application (server-side request forgery). The callback is called for every request for this account,
     *      including requests to servers found during discovery and to targets of redirects. $host is the host of the
     *      request URI (a hostname in lowercase without trailing dot, or an IP address), $port the port, $addresses
     *      the IP addresses the connection may be made to: For a hostname, these are the addresses it resolves to, or
     *      an empty list if it cannot be resolved; for an IP address, the list contains this address. IP addresses are
     *      given in their canonical notation without brackets, independent of the notation used in the URI;
     *      IPv4-mapped IPv6 addresses (`::ffff:a.b.c.d`) are given as the IPv4 address, IPv6 addresses with a zone
     *      identifier (`fe80::1%eth0`) without the zone identifier. If the callback
     *      returns false, the request is refused with a {@see Exception\ForbiddenHostException} without connecting
     *      to the host. If it returns true for a hostname, the HTTP client is bound to connect to one of the given
     *      addresses, so that a different result of another name resolution cannot circumvent the decision; this
     *      requires the curl extension. If a proxy is used, the proxy resolves the hostnames and must enforce such
     *      restrictions. Without a callback (the default), requests are not restricted. Like the
     *      auth_origin_callback, this option is not included in the serialized form of the Account and must be set
     *      again after reconstructing the Account, e.g. by adding it to the array passed to
     *      {@see Account::constructFromArray()}.
     *
     *  Deprecated: username as string for authentication mechanisms requiring username / password.
     * @param string $password
     *  Deprecated: The password to use for authentication. This parameter is deprecated, include the password in the
     *  $httpOptions parameter. This parameter is ignored unless $httpOptions is used in its deprecated string form.
     * @param string $baseUrl
     *  The URL of the CardDAV server without the path part (e.g. _https://carddav.example.com:443_). This URL is used
     *  as base URL for the underlying {@see CardDavClient} that can be retrieved using {@see Account::getClient()}.
     *  When relative URIs are passed to the client, they will be relative to this base URL. If this account is used for
     *  discovery with the {@see Services\Discovery} service, this parameter can be omitted.
     * @api
     */
    public function __construct(string $discoveryUri, $httpOptions, string $password = "", ?string $baseUrl = null)
    {
        $this->discoveryUri = $discoveryUri;
        $this->baseUrl = $baseUrl;

        if (is_string($httpOptions)) {
            $this->httpOptions = [
                'username' => $httpOptions,
                'password' => $password
            ];
        } else {
            $this->httpOptions = $httpOptions;
        }
    }

    /**
     * Constructs an Account object from an array representation.
     *
     * This can be used to reconstruct/deserialize an Account from a stored (JSON) representation.
     *
     * @psalm-param SerializedAccount $props
     * @param array<string,?string|bool|array<string>> $props An associative array containing the Account attributes.
     *  Keys with the meaning from {@see Account::__construct()}:
     *  `discoveryUri`, `baseUrl`, `username`, `password`, `bearertoken`, `verify`, `ssl_key`, `cert`,
     *  `preemptive_basic_auth`
     * @see Account::jsonSerialize()
     * @api
     */
    public static function constructFromArray(array $props): Account
    {
        $requiredProps = [ 'discoveryUri' ];
        foreach ($requiredProps as $prop) {
            if (!isset($props[$prop])) {
                throw new \Exception("Array used to reconstruct account does not contain required property $prop");
            }
        }

        $discoveryUri = $props["discoveryUri"];
        $baseUrl = $props["baseUrl"] ?? null;
        unset($props["discoveryUri"], $props["baseUrl"]);

        return new Account($discoveryUri, $props, "", $baseUrl);
    }

    /**
     * Allows to serialize an Account object to JSON.
     *
     * @psalm-return SerializedAccount
     * @return array<string, ?string|bool> Associative array of attributes to serialize.
     * @see Account::constructFromArray()
     */
    public function jsonSerialize(): array
    {
        // a callback cannot be serialized
        $httpOptions = $this->httpOptions;
        unset($httpOptions['auth_origin_callback'], $httpOptions['allow_host_callback']);

        return [
            "discoveryUri" => $this->discoveryUri,
            "baseUrl" => $this->baseUrl
        ] + $httpOptions;
    }

    /**
     * Provides a CardDavClient object to interact with the server for this account.
     *
     * @param string $baseUrl
     *  A base URL to use by the client to resolve relative URIs. If not given, the base url of the Account is used.
     *  This is useful, for example, to override the base path with that of a collection.
     *
     * @return CardDavClient
     *  A CardDavClient object to interact with the server for this account.
     */
    public function getClient(?string $baseUrl = null): CardDavClient
    {
        $clientUri = $baseUrl ?? $this->getUrl();

        // The client consults the auth_origin_callback currently set for this account, so that a callback set later
        // using setAuthOriginCallback() also applies to clients created earlier (e.g. by WebDavResource objects)
        $httpOptions = $this->httpOptions;
        $httpOptions['auth_origin_callback'] = function (string $targetUri, string $baseUri): bool {
            $callback = $this->getAuthOriginCallback();
            return isset($callback) && $callback($targetUri, $baseUri);
        };

        if (isset($this->psr18Client, $this->psr18RequestFactory, $this->psr18StreamFactory)) {
            return new CardDavClient(
                $clientUri,
                $httpOptions,
                new HttpClientAdapterPsr18(
                    $clientUri,
                    $httpOptions,
                    $this->psr18Client,
                    $this->psr18RequestFactory,
                    $this->psr18StreamFactory
                )
            );
        }

        return new CardDavClient($clientUri, $httpOptions);
    }

    /**
     * Returns an account that sends all HTTP requests through the supplied PSR-18 client.
     *
     * This is for applications that already own an HTTP stack (retries, proxy,
     * observability, a shared connection pool) and do not want a second Guzzle
     * instance underneath. Credentials, redirect handling and the account's
     * origin policy stay under the library's control, exactly as with the
     * default transport.
     *
     * Configure the supplied client to not follow redirects: the library
     * validates every hop, and a client that follows them silently would bypass
     * both the redirect limit and the credential policy.
     *
     * Digest and NTLM authentication are not provided by this transport; the
     * supplied client must implement them if the server requires it.
     *
     * The client is not part of the serialized form of the account; reattach it
     * after {@see Account::constructFromArray()}.
     *
     * ## Host policy
     *
     * `allow_host_callback` protects against server-side request forgery, and part
     * of its contract is that the HTTP client is *bound* to the addresses that
     * were checked, so a second DNS lookup cannot return something else (DNS
     * rebinding). The library can do that with cURL (`CURLOPT_RESOLVE`), but it
     * cannot do it through an arbitrary PSR-18 client, which resolves the host
     * itself.
     *
     * Therefore this method refuses to attach a client to an account that has an
     * `allow_host_callback`, because it would silently weaken an SSRF guard. If
     * the supplied client — or the proxy it uses — enforces the same restriction
     * on its own, pass `$clientEnforcesHostPolicy` to acknowledge that, and the
     * library still calls the callback for every hop.
     *
     * @api
     */
    public function withHttpClient(
        ClientInterface $client,
        RequestFactoryInterface $requests,
        StreamFactoryInterface $streams,
        bool $clientEnforcesHostPolicy = false
    ): Account {
        if (isset($this->httpOptions['allow_host_callback']) && !$clientEnforcesHostPolicy) {
            throw new \InvalidArgumentException(
                'This account has an allow_host_callback, which requires binding the connection to the checked '
                . 'addresses to prevent DNS rebinding. A PSR-18 client resolves hosts by itself, so the library '
                . 'cannot enforce that binding here. Use the default transport, or pass true for '
                . '$clientEnforcesHostPolicy if the supplied client (or the proxy it uses) enforces the restriction.'
            );
        }

        $account = clone $this;
        $account->psr18Client = $client;
        $account->psr18RequestFactory = $requests;
        $account->psr18StreamFactory = $streams;

        return $account;
    }

    /**
     * Returns the callback that decides whether the credentials may be sent to a different origin, if any.
     *
     * @psalm-return null|callable(string, string): bool
     * @see Account::setAuthOriginCallback()
     * @api
     */
    public function getAuthOriginCallback(): ?callable
    {
        return $this->httpOptions['auth_origin_callback'] ?? null;
    }

    /**
     * Sets the callback that decides whether the credentials may be sent to a different origin.
     *
     * This is equivalent to the auth_origin_callback HTTP option (see {@see Account::__construct()}). As the callback
     * is not included in the serialized form of the Account, this method can be used to set it again after
     * reconstructing an Account using {@see Account::constructFromArray()}. The callback applies to all requests
     * made for this account, including those for resources created before setting the callback.
     *
     * @psalm-param null|callable(string, string): bool $callback
     * @param ?callable $callback The callback, or null to remove the callback.
     * @api
     */
    public function setAuthOriginCallback(?callable $callback): void
    {
        if (isset($callback)) {
            $this->httpOptions['auth_origin_callback'] = $callback;
        } else {
            unset($this->httpOptions['auth_origin_callback']);
        }
    }

    /**
     * Returns the discovery URI for this Account.
     * @api
     */
    public function getDiscoveryUri(): string
    {
        return $this->discoveryUri;
    }

    /**
     * Set the base URL of this account once the service URL has been discovered.
     */
    public function setUrl(string $url): void
    {
        $this->baseUrl = $url;
    }

    /**
     * Returns the base URL of the CardDAV service.
     * @api
     */
    public function getUrl(): string
    {
        if (is_null($this->baseUrl)) {
            throw new \Exception("The base URI of the account has not been discovered yet");
        }

        return $this->baseUrl;
    }

    /**
     * Provides a readable form of the core properties of the Account.
     *
     * This is meant for printing to a human, not for parsing, and therefore may change without considering this a
     * backwards incompatible change.
     */
    public function __toString(): string
    {
        $str = $this->discoveryUri;
        $str .= ", user: " . ($this->httpOptions['username'] ?? "");
        $str .= ", CardDAV URI: ";
        $str .= $this->baseUrl ?? "not discovered yet";
        return $str;
    }

    /**
     * Queries the given URI for the current-user-principal property.
     *
     * Property description by RFC5397: The DAV:current-user-principal property contains either a DAV:href or
     * DAV:unauthenticated XML element. The DAV:href element contains a URL to a principal resource corresponding to the
     * currently authenticated user. That URL MUST be one of the URLs in the DAV:principal-URL or DAV:alternate-URI-set
     * properties defined on the principal resource and MUST be an http(s) scheme URL. When authentication has not been
     * done or has failed, this property MUST contain the DAV:unauthenticated pseudo-principal.
     * In some cases, there may be multiple principal resources corresponding to the same authenticated principal. In
     * that case, the server is free to choose any one of the principal resource URIs for the value of the
     * DAV:current-user-principal property. However, servers SHOULD be consistent and use the same principal resource
     * URI for each authenticated principal.
     *
     * @param string $contextPathUri
     *  The given URI should typically be a context path per the terminology of RFC6764.
     *
     * @return ?string
     *  The principal URI (string), or NULL if the server did not provide one. The returned URI is suited to be used for
     *  queries with this client (i.e. either a full URI, or meaningful as relative URI to the base URI of this client).
     *
     * @throws \Exception If the property could not be queried, e.g. because of a network error or an error response.
     */
    public function findCurrentUserPrincipal(string $contextPathUri): ?string
    {
        $princUrl = null;

        $client = $this->getClient();
        $result = $client->findProperties($contextPathUri, [XmlEN::CURUSRPRINC]);

        if (isset($result[0]["props"][XmlEN::CURUSRPRINC])) {
            $princUrl = $result[0]["props"][XmlEN::CURUSRPRINC];
            $princUrl = CardDavClient::concatUrl($result[0]["uri"], $princUrl);
            Config::$logger->info("principal URL: $princUrl");
        }

        return $princUrl;
    }

    /**
     * Queries the given URI for the CARDDAV:addressbook-home-set property.
     *
     * Property description by RFC6352: The CARDDAV:addressbook-home-set property is meant to allow users to easily find
     * the address book collections owned by the principal. Typically, users will group all the address book collections
     * that they own under a common collection. This property specifies the URL of collections that are either address
     * book collections or ordinary collections that have child or descendant address book collections owned by the
     * principal.
     *
     * @param string $principalUri
     *  The given URI should be (one of) the authenticated user's principal URI(s).
     *
     * @return list<string>
     *  The user's addressbook home URIs, empty if the server did not provide any. The returned URIs are suited to be
     *  used for queries with this client (i.e. either a full URI, or meaningful as relative URI to the base URI of this
     *  client).
     *
     * @throws \Exception If the property could not be queried, e.g. because of a network error or an error response.
     */
    public function findAddressbookHomes(string $principalUri): array
    {
        $addressbookHomeUris = [];

        $client = $this->getClient();
        $result = $client->findProperties($principalUri, [XmlEN::ABOOK_HOME]);

        if (isset($result[0]["props"][XmlEN::ABOOK_HOME])) {
            $hrefs = $result[0]["props"][XmlEN::ABOOK_HOME];

            foreach ($hrefs as $href) {
                $addressbookHomeUri = CardDavClient::concatUrl($result[0]["uri"], $href);
                $addressbookHomeUris[] = $addressbookHomeUri;
                Config::$logger->info("addressbook home: $addressbookHomeUri");
            }
        }

        return $addressbookHomeUris;
    }
}

// vim: ts=4:sw=4:expandtab:fenc=utf8:ff=unix:tw=120
