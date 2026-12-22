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

namespace Seat\Tests\Checker;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use org\bovigo\vfs\vfsStream;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Seat\Eseye\Cache\FileCache;
use Seat\Eseye\Checker\EsiTokenValidator;
use Seat\Eseye\Configuration;
use Seat\Eseye\Exceptions\DiscoverServiceNotAvailableException;
use Seat\Eseye\Exceptions\InvalidAuthenticationException;

class EsiTokenValidatorTest extends TestCase
{
    private const HEADERS = ['Cache-Control' => 'public, max-age=14400', 'Age' => '8402'];
    private const DISCOVERY = '{"jwks_uri":"https://login.eveonline.com/oauth/jwks"}';

    private Configuration $previous;
    private MockHandler $http;
    private static \OpenSSLAsymmetricKey $key;

    public static function setUpBeforeClass(): void
    {
        self::$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    }

    protected function setUp(): void
    {
        $this->previous = Configuration::getInstance();
        (new ReflectionProperty(Configuration::class, 'instance'))->setValue(null, null);

        $this->http = new MockHandler();
        $config = Configuration::getInstance();
        $config->http_client = new Client(['handler' => $this->http]);
        $config->file_cache_location = vfsStream::setup('cache')->url() . '/';
        $config->getCache();
        $config->cache = FileCache::class;
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(Configuration::class, 'instance'))->setValue(null, $this->previous);
    }

    public function testFreshDocumentsAreSharedButSignaturesAreAlwaysChecked(): void
    {
        $this->http->append(new Response(200, self::HEADERS, self::DISCOVERY), $this->keys('first'));
        $token = $this->token('first');
        (new EsiTokenValidator())->validateToken('client', $token);
        (new EsiTokenValidator())->validateToken('client', $this->token(null));
        $this->assertCount(0, $this->http);

        $this->expectException(InvalidAuthenticationException::class);
        (new EsiTokenValidator())->validateToken('client', $token . 'AAAA');
    }

    public function testUnknownKeyRefreshesOnlyTheCachedKeySetOnce(): void
    {
        $this->http->append(new Response(200, self::HEADERS, self::DISCOVERY), $this->keys('first'), $this->keys('second'));
        $validator = new EsiTokenValidator();
        $validator->validateToken('client', $this->token('first'));
        $validator->validateToken('client', $this->token('second'));
        $request = $this->http->getLastRequest();
        $this->assertSame('/oauth/jwks', $request->getUri()->getPath());
        $this->assertSame('no-cache', $request->getHeaderLine('Cache-Control'));

        $this->expectException(InvalidAuthenticationException::class);
        $validator->validateToken('client', $this->token('another'));
    }

    public function testDiscoveryCanExpireIndependently(): void
    {
        $discovery = new Response(200, ['Cache-Control' => 'max-age=60', 'Age' => '61'], self::DISCOVERY);
        $this->http->append($discovery, $this->keys('first'), new Response(200, self::HEADERS, self::DISCOVERY));
        $validator = new EsiTokenValidator();
        $validator->validateToken('client', $this->token('first'));
        $validator->validateToken('client', $this->token('first'));
        $this->assertSame('/.well-known/oauth-authorization-server', $this->http->getLastRequest()->getUri()->getPath());
    }

    public function testUncacheableKeysAreFetchedAgainWithoutRepeatingDiscovery(): void
    {
        $this->http->append(new Response(200, self::HEADERS, self::DISCOVERY),
            $this->keys('first')->withHeader('Cache-Control', 'public, max-age=60, no-store'), $this->keys('first'));
        $validator = new EsiTokenValidator();
        $validator->validateToken('client', $this->token('first'));
        $validator->validateToken('client', $this->token('first'));
        $this->assertCount(0, $this->http);
        $this->assertSame('/oauth/jwks', $this->http->getLastRequest()->getUri()->getPath());
    }

    public function testColdKeyMissDoesNotFetchTwice(): void
    {
        $this->http->append(new Response(200, self::HEADERS, self::DISCOVERY), $this->keys('first'));
        $this->expectException(InvalidAuthenticationException::class);
        (new EsiTokenValidator())->validateToken('client', $this->token('missing'));
    }

    public function testErrorsAndInvalidDocumentsAreNeverCached(): void
    {
        $this->http->append(new Response(200, self::HEADERS, self::DISCOVERY),
            new Response(429, self::HEADERS), new Response(200, self::HEADERS, '{"keys":[]}'), $this->keys('first'));
        $validator = new EsiTokenValidator();
        $token = $this->token('first');
        foreach ([429, 0] as $code) {
            try {
                $validator->validateToken('client', $token);
                $this->fail('Expected metadata failure');
            } catch (DiscoverServiceNotAvailableException $e) {
                $this->assertSame($code, $e->getCode());
            }
        }

        $validator->validateToken('client', $token);
        $this->assertCount(0, $this->http);
    }

    private function keys(string $kid): Response
    {
        $rsa = openssl_pkey_get_details(self::$key)['rsa'];
        $key = ['kty' => 'RSA', 'kid' => $kid, 'n' => $this->encode($rsa['n']), 'e' => $this->encode($rsa['e'])];

        return new Response(200, self::HEADERS, json_encode(['keys' => [$key]]));
    }

    private function token(?string $kid): string
    {
        $header = array_filter(['alg' => 'RS256', 'kid' => $kid]);
        $claims = ['iss' => 'https://login.eveonline.com', 'aud' => 'EVE Online', 'exp' => time() + 1200, 'azp' => 'client'];
        $input = $this->encode(json_encode($header)) . '.' . $this->encode(json_encode($claims));
        openssl_sign($input, $signature, self::$key, OPENSSL_ALGO_SHA256);

        return $input . '.' . $this->encode($signature);
    }

    private function encode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
