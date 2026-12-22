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

namespace Seat\Eseye\Cache;

use GuzzleHttp\Psr7\Header;
use Psr\Http\Message\ResponseInterface;

final class HttpFreshness
{
    public static function remaining(ResponseInterface $response, int $requested, int $received): int
    {
        if ($response->hasHeader('Vary'))
            return 0;

        $limits = [];
        foreach (Header::parse($response->getHeader('Cache-Control')) as $group) {
            foreach ($group as $name => $value) {
                $directive = strtolower(is_int($name) ? $value : $name);
                if (in_array($directive, ['private', 'no-cache', 'no-store'], true))
                    return 0;

                if (in_array($directive, ['max-age', 's-maxage'], true)) {
                    if (isset($limits[$directive]) || ! preg_match('/^[0-9]+$/D', $value))
                        return 0;

                    $limits[$directive] = (int) $value;
                }
            }
        }

        $age = $response->hasHeader('Age') ? $response->getHeaderLine('Age') : '0';
        $date = $response->hasHeader('Date') ? strtotime($response->getHeaderLine('Date')) : $received;
        if ($date === false || ! preg_match('/^[0-9]+$/D', $age))
            return 0;

        $lifetime = $limits['s-maxage'] ?? $limits['max-age'] ?? null;
        if ($lifetime === null) {
            $expires = strtotime($response->getHeaderLine('Expires'));
            if ($expires === false)
                return 0;

            $lifetime = $expires - $date;
        }

        // RFC 9111 section 4.2.3 accounts for time already spent in upstream caches.
        $initial_age = max(0, $received - $date, (int) $age + ($received - $requested));

        // Bound delta-seconds as specified in RFC 9111 section 1.2.2.
        return max(0, min($lifetime, 2147483648) - $initial_age);
    }
}
