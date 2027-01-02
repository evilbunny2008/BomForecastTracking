# BomForecastTracking

A way of keeping tabs on how accurate the BoM forecasts for your locale are.

It logs the Bureau of Meteorology's daily forecast for your town, then compares it with what your own
[WeeWX](https://weewx.com) weather station measured: maximum, minimum, UV and rain, for forecasts made on the day and up to
6 days ahead. A web page shows the average miss, any lean (too warm, too wet) and graphs.
It can track several places, each compared with your own station, one of BoM's or one on Weather Underground.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="screenshots/dark.png">
  <img src="screenshots/light.png" alt="The page: tiles with the average miss for maximum, minimum, UV and rain, a table by how far ahead the forecast was made, and graphs of forecast and actual">
</picture>

*Made-up data, not a real town's weather or a measure of BoM's accuracy.*

## What you need

- PHP 8 with `mysqli`
- MariaDB or MySQL
- For each place you want to compare, WeeWX storing to a database on the same server, in °C and mm, or a station nearby that is
  BoM's or on Weather Underground
- PHP's `simplexml`, if you use BoM's stations

## Setting up

### 1. Create the database

Create the database and an account for it (choose your own password):

    CREATE DATABASE bom;
    CREATE USER 'bom'@'localhost' IDENTIFIED BY 'CHANGE_ME';
    GRANT SELECT, INSERT, UPDATE ON bom.* TO 'bom'@'localhost';
    GRANT SELECT ON weewx.* TO 'bom'@'localhost';

Then create the tables:

    mariadb bom < schema.sql

### 2. Configure

    cp config.php.sample config.php
    chown root:www-data config.php && chmod 640 config.php

Edit `config.php`. Each location's `grid` is the square BoM uses for that town, written `x/y`. This unofficial
[description of the API](https://github.com/bremor/bureau_of_meteorology/blob/main/api%20doc/NewAPI.md) shows where it is given.
Your grid shows roughly where you live, so keep it to yourself. `config.php` is ignored by git.

### 3. Collect the forecasts

Run `./bom-forecast.php` once to check it, then add it to cron as a user that can read `config.php`, for example in
`/etc/crontab`:

    10 */3 * * * root /path/to/BomForecastTracking/bom-forecast.php --from-cron

`--from-cron` waits up to 5 minutes first. The 6am run is the one that counts: it replaces what was logged for the day at
midnight. Finished days are filled in from WeeWX.

### 4. Set up the web page

An example for nginx, with the page at the root of its own site:

```nginx
server
{
	listen 443 ssl;
	server_name bom.example.com;
	root /path/to/BomForecastTracking;
	index index.php;

	ssl_certificate     /path/to/fullchain.pem;
	ssl_certificate_key /path/to/privkey.pem;

	location ~* \.php$
	{
		try_files $uri =404;
		fastcgi_pass unix:/run/php/php-fpm.sock;
		fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
		include fastcgi_params;
	}

	location ^~ /.git
	{
		deny all;
	}

	location ^~ /data/
	{
		deny all;
	}

	location /
	{
		try_files $uri $uri/ =404;
	}
}
```

**Keep the two `deny all` blocks**, or their equivalent in another web server. `.git` has the whole repository, including
your local commits and any login saved in a remote's URL, and `data/` can show roughly where you are. Check it by opening
`/.git/config` in a browser. It should be refused.

The page has no login, so keep it on your own network. The first comparison appears the day after the first forecast.

## More than one location

Add each to `locations` in `config.php`, under a short key such as `farm`. The key goes in the database, so don't change it
later. The page shows a button for each, and opens on the first.

    'farm' => ['name' => 'Farm', 'grid' => 'x/y', 'weewx_db' => 'weewx_farm', 'timezone' => 'Australia/Perth'],

- **`weewx_db`**: a WeeWX database on the same server. The account needs `SELECT` on it, as above. Without a station of any kind, the
  forecasts are logged but there is nothing to compare them with.
- **`bom_station`**: instead of `weewx_db`, one of BoM's own stations. See below.
- **`wu_station`**: instead of those, somebody's station on Weather Underground. See below.
- **`bom_rain_gauge`**: optional, to take just the rain from a BoM gauge. See below.
- **`timezone`**: only needed if it differs from the main one. It should match the timezone that station's WeeWX runs in.
- **`mqtt_topic`**: only needed to publish that location too. Use a different topic for each.

Trouble with one location doesn't stop the others. Two stations in the same town can share a `grid`, and BoM is only asked once.

### Using a BoM station

`bom_station` is the state's observations product and the station's number, such as `IDN60920/066214` for Sydney (Observatory Hill). The
products are `IDN60920` (NSW and ACT), `IDV60920`, `IDQ60920`, `IDS60920`, `IDW60920`, `IDT60920` and `IDD60920`, in
`ftp://ftp.bom.gov.au/anon/gen/fwo/`. The number is the `bom-id` in there. Pick one with the type `AWS`: the others are
read by hand and leave out the maximum and minimum.

The feed only gives the present, so the day's figures come from the runs at about 9am, 9pm and midnight, and are kept in
`data/` until the day is over. The cron line above does that. If the computer is off at those times, that day has gaps. Rain
starts with the second midnight, as BoM measures it from 9am to 9am and it has to be split at midnight. There is no UV.

### Using a station on Weather Underground

If your own station sends to Weather Underground, they give you a free
[API key](https://www.wunderground.com/member/api-keys) that also reads other people's. Put it in `wu_key`, and the station's
ID in the location's `wu_station`.

Nobody checks these stations, so compare a few weeks with a station you trust first. Reading far too warm on sunny
afternoons means it sits in the sun; no rain when the neighbours had some means a blocked gauge. Days with under 260 of the 288
readings are left out, and missing days are looked for again for a week.

UV sensors on home stations often read low in strong sun, or fade with age. If a station's UV can't be trusted, add `'wu_uv' => false`
to the location to leave it out and keep the rest.

To take only the UV from a station, such as for a location that uses a BoM station, set `wu_uv_station` instead. `wu_uv_factor` corrects
a faded sensor:

    'bom_station' => 'IDN60920/066214', 'wu_uv_station' => 'IEXAMPLE1', 'wu_uv_factor' => 1.2,

One way to find the factor is to compare the sunniest days of a month when the sensor was new with the same month now. Check it again every year.

### Using a BoM rain gauge

`bom_rain_gauge` takes the rain from one of BoM's gauges instead, whichever kind of station the rest comes from. Many towns
have one, often at the post office. It is a three hourly rainfall bulletin and the gauge's name exactly as it appears there:

    'bom_rain_gauge' => 'IDN60164/Some Post Office',

The bulletins are HTML files in the same FTP folder, one for each region, titled "Three Hourly Rainfall Bulletin". Eight periods
make up a day from midnight to midnight, so nothing has to be estimated.

### Upgrading from a version with one location

Run this once **before** updating the files, as a database account that can alter the tables. What is there already becomes
the location `home`:

    mariadb -u root -p bom < upgrade-locations.sql

An old `config.php` with `grid` and `weewx_db` at the top still works, as a single location called `home`. If you move it to
the new layout, keep `home` as its key.

## MQTT

To publish the forecast as well, list the files that provide `mqttpublish($topic, $payload, $retain)` in `mqtt_includes`,
such as `MQTThelper.php` from [MQTTv5Client](https://github.com/evilbunny2008/MQTTv5Client) and the file with its login.
It sends `website/forecast/day` and `website/forecast/days` for the first location. The icons they name are not included here.

## About the data

The forecasts belong to the Bureau of Meteorology and fall under its [copyright terms](http://www.bom.gov.au/other/copyright.shtml).
The interface this uses is undocumented. The Bureau says it doesn't support automated access to its website and may block
it, so this can stop working at any time. Don't run it more often than you need.

## Licence

Public domain, see [LICENSE](LICENSE).
