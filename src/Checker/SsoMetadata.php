<?php

/*
 * This file is part of SeAT
 *
 * Copyright (C) 2015 to present Leon Jacobs
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 */

namespace Seat\Eseye\Checker;

use Exception;
use Jose\Component\Core\JWKSet;
use Seat\Eseye\Cache\HttpFreshness;
use Seat\Eseye\Configuration;
use Seat\Eseye\Containers\EsiResponse;
use Seat\Eseye\Exceptions\DiscoverServiceNotAvailableException;

final class SsoMetadata
{
    private const REFRESH_COOLDOWN = 60;

    public function __construct(private Configuration $config)
    {
    }

    public function keys(?string $kid): JWKSet
    {
        $issuer = sprintf('%s://%s:%d', $this->config->sso_scheme, $this->config->sso_host, $this->config->sso_port);
        $discovery = $issuer . '/.well-known/oauth-authorization-server';
        $uri = $this->document($discovery, hash('sha256', 'sso.discovery.' . $issuer), $this->jwksUri(...));

        // Native cache drivers discard the host when given a URL as a key.
        $key = hash('sha256', 'sso.jwks.' . $issuer . '|' . $uri);

        return $this->document($uri, $key, $this->keySet(...), $kid);
    }

    private function document(string $uri, string $key, callable $parse, ?string $kid = null): string|JWKSet
    {
        $cached = $this->read($key);
        if ($cached) {
            $document = $parse($cached->raw);
            if ($kid === null || $document->has($kid))
                return $document;

            // Share the retry budget across all unknown key IDs, including failed requests.
            $cooldown = hash('sha256', 'sso.refresh.' . $key);
            if ($this->read($cooldown))
                return $document;

            $this->store($cooldown, '{}', self::REFRESH_COOLDOWN);
        }

        $request = $this->config->getHttpRequestFactory()->createRequest('GET', $uri);
        if ($cached)
            $request = $request->withHeader('Cache-Control', 'no-cache');

        $requested = time();
        $response = $this->config->getHttpClient()->sendRequest($request);
        $received = time();
        if ($response->getStatusCode() !== 200)
            throw new DiscoverServiceNotAvailableException('SSO metadata request failed.', $response->getStatusCode());

        $body = (string) $response->getBody();
        $document = $parse($body);
        $ttl = HttpFreshness::remaining($response, $requested, $received) - (time() - $received);
        if ($ttl > 0 || $cached)
            $this->store($key, $body, $ttl);

        return $document;
    }

    private function read(string $key): ?EsiResponse
    {
        try {
            $entry = $this->config->getCache()->get($key);

            return $entry instanceof EsiResponse && ! $entry->expired() ? $entry : null;
        } catch (Exception $e) {
            $this->config->getLogger()->warning('Could not read the SSO metadata cache.');

            return null;
        }
    }

    private function store(string $key, string $body, int $ttl): void
    {
        try {
            if ($ttl <= 0) {
                $this->config->getCache()->delete($key);

                return;
            }

            // File and Memcached drivers use the embedded expiry instead of the PSR-16 TTL.
            $entry = new EsiResponse($body, [], gmdate(DATE_RFC7231, time() + $ttl), 200);
            $this->config->getCache()->set($key, $entry, $ttl);
        } catch (Exception $e) {
            $this->config->getLogger()->warning('Could not write the SSO metadata cache.');
        }
    }

    private function jwksUri(string $body): string
    {
        $metadata = json_decode($body, true);
        $issuer = sprintf('%s://%s', $this->config->sso_scheme, $this->config->sso_host);
        if (isset($metadata['issuer']) && ! in_array($metadata['issuer'], [$issuer, $issuer . ':' . $this->config->sso_port], true))
            throw new DiscoverServiceNotAvailableException('Unexpected SSO issuer.');

        $uri = $metadata['jwks_uri'] ?? null;
        if (! is_string($uri) || ! filter_var($uri, FILTER_VALIDATE_URL) || parse_url($uri, PHP_URL_SCHEME) !== 'https')
            throw new DiscoverServiceNotAvailableException('Invalid SSO discovery document.');

        return $uri;
    }

    private function keySet(string $body): JWKSet
    {
        $data = json_decode($body, true);
        $keys = $data['keys'] ?? null;
        if (! is_array($keys) || ! array_is_list($keys))
            throw new DiscoverServiceNotAvailableException('Invalid SSO key set.');

        $signing = [];
        foreach ($keys as $key) {
            if (($key['kty'] ?? null) !== 'RSA' || ($key['alg'] ?? 'RS256') !== 'RS256' || ($key['use'] ?? 'sig') !== 'sig')
                continue;

            if (! is_string($key['n'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]+$/D', $key['n']) ||
                ! is_string($key['e'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]+$/D', $key['e']) ||
                (array_key_exists('kid', $key) && ! is_string($key['kid'])))
                throw new DiscoverServiceNotAvailableException('Invalid SSO signing key.');

            $signing[] = $key;
        }

        if (empty($signing))
            throw new DiscoverServiceNotAvailableException('Missing SSO signing key.');

        return JWKSet::createFromKeyData(['keys' => $signing]);
    }
}
