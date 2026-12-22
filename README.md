![SeAT](http://i.imgur.com/aPPOxSK.png)

[![Build Status](https://travis-ci.org/eveseat/eseye.svg?branch=master)](https://travis-ci.org/eveseat/eseye)
[![Code Climate](https://codeclimate.com/github/eveseat/eseye/badges/gpa.svg)](https://codeclimate.com/github/eveseat/eseye)
[![Test Coverage](https://codeclimate.com/github/eveseat/eseye/badges/coverage.svg)](https://codeclimate.com/github/eveseat/eseye/coverage)
[![Latest Stable Version](https://poser.pugx.org/eveseat/eseye/v/stable)](https://packagist.org/packages/eveseat/eseye)
[![Total Downloads](https://poser.pugx.org/eveseat/eseye/downloads)](https://packagist.org/packages/eveseat/eseye)
[![Latest Unstable Version](https://poser.pugx.org/eveseat/eseye/v/unstable)](https://packagist.org/packages/eveseat/eseye)
[![License](https://poser.pugx.org/eveseat/eseye/license)](https://packagist.org/packages/eseye/eveapi)
[![StyleCI](https://styleci.io/repos/78866259/shield?branch=master)](https://styleci.io/repos/78866259)

# eseye
👾 A Standalone, Dynamic ESI (EVE Swagger Interface) Client Library written in PHP

## example usage
Its supposed to be simple!

```php
// initialization stuff
$esi = new Eseye();

// make a call
$character_info = $esi->invoke('get', '/characters/{character_id}/', [
    'character_id' => 1477919642,
]);

// get data!
echo $character_info->name;
```

For a more complete usage example, please refer to [example.php](example.php)

## SSO metadata caching

Eseye uses the configured cache for OAuth discovery and signing keys. Configure a
persistent cache before validating tokens to share these documents across workers.
The standalone default, `NullCache`, disables reuse. SeAT's eveapi client already
configures a cache.

Each document expires independently according to its HTTP freshness headers.
An unknown signing key ID can trigger an early key set refresh, with a 60-second
cooldown per key set. Every token still undergoes signature and claims validation.

## documentation
For up to date documentation, more examples and other goodies, please check out the [project wiki](https://github.com/eveseat/eseye/wiki)!
