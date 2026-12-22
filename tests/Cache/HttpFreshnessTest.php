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

namespace Seat\Tests\Cache;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seat\Eseye\Cache\HttpFreshness;

class HttpFreshnessTest extends TestCase
{
    #[DataProvider('responses')]
    public function testRemainingLifetime(array $headers, int $expected): void
    {
        $received = strtotime('Fri, 18 Dec 2026 03:23:19 GMT');

        $this->assertSame($expected, HttpFreshness::remaining(new Response(200, $headers), $received - 1, $received));
    }

    public static function responses(): array
    {
        return [
            'CloudFront' => [['Cache-Control' => 'public, max-age=14400', 'Age' => '8402',
                'Date' => 'Fri, 18 Dec 2026 01:03:17 GMT'], 5997],
            'apparent age' => [['Cache-Control' => 'max-age=60', 'Date' => 'Fri, 18 Dec 2026 03:23:09 GMT'], 50],
            'shared' => [['Cache-Control' => ['max-age=120', 'S-MaxAge="30"']], 29],
            'expires' => [['Expires' => 'Fri, 18 Dec 2026 03:23:39 GMT'], 19],
            'stale' => [['Cache-Control' => 'max-age=60', 'Age' => '60'], 0],
            'no freshness' => [[], 0],
            'invalid age' => [['Cache-Control' => 'max-age=60', 'Age' => 'bad'], 0],
            'ambiguous' => [['Cache-Control' => 'max-age=60, max-age=120'], 0],
            'invalid' => [['Cache-Control' => 'max-age=-1'], 0],
            'private' => [['Cache-Control' => 'max-age=60, private'], 0],
            'no store' => [['Cache-Control' => ['public, max-age=60', 'NO-STORE']], 0],
            'revalidate' => [['Cache-Control' => 'no-cache="field", max-age=60'], 0],
            'vary' => [['Cache-Control' => 'max-age=60', 'Vary' => '*'], 0],
        ];
    }
}
