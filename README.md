# BomForecastTracking

A way of keeping tabs on how accurate the BoM forecasts for your locale are.

It logs the Bureau of Meteorology's daily forecast for your town, then compares it with what your own
[WeeWX](https://weewx.com) weather station measured: maximum, minimum, UV and rain, for forecasts made on the day and up to
6 days ahead. A web page shows the average miss, any lean (too warm, too wet) and graphs.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="screenshots/dark.png">
  <img src="screenshots/light.png" alt="The page: tiles with the average miss for maximum, minimum, UV and rain, a table by how far ahead the forecast was made, and graphs of forecast and actual">
</picture>

*Made-up data, not a real town's weather or a measure of BoM's accuracy.*

## What you need

- PHP 8 with `mysqli`
- MariaDB or MySQL
- WeeWX storing to a database on the same server, in °C and mm

## Setting up

Create the database and an account for it (choose your own password):

    CREATE DATABASE bom;
    CREATE USER 'bom'@'localhost' IDENTIFIED BY 'CHANGE_ME';
    GRANT SELECT, INSERT, UPDATE ON bom.* TO 'bom'@'localhost';
    GRANT SELECT ON weewx.* TO 'bom'@'localhost';

Then:

    mariadb bom < schema.sql
    cp config.php.sample config.php
    chown root:www-data config.php && chmod 640 config.php

Edit `config.php`. `grid` is the square BoM uses for your town, written `x/y`. This unofficial
[description of the API](https://github.com/bremor/bureau_of_meteorology/blob/main/api%20doc/NewAPI.md) shows where it is given.
Your grid shows roughly where you live, so keep it to yourself. `config.php` is ignored by git.

Run `./bom-forecast.php` once to check it, then add it to cron as a user that can read `config.php`, for example in
`/etc/crontab`:

    10 */3 * * * root /path/to/BomForecastTracking/bom-forecast.php --from-cron

`--from-cron` waits up to 5 minutes first. The 6am run is the one that counts: it replaces what was logged for the day at
midnight. Finished days are filled in from WeeWX.

Point your web server at the folder to see `index.php`. The first comparison appears the day after the first forecast.
The page has no login, so keep it on your own network.

## MQTT

To publish the forecast as well, list the files that provide `mqttpublish($topic, $payload, $retain)` in `mqtt_includes`,
such as `MQTThelper.php` from [MQTTv5Client](https://github.com/evilbunny2008/MQTTv5Client) and the file with its login.
It sends `website/forecast/day` and `website/forecast/days`. The icons they name are not included here.

## About the data

The forecasts belong to the Bureau of Meteorology and fall under its [copyright terms](http://www.bom.gov.au/other/copyright.shtml).
The interface this uses is undocumented. The Bureau says it doesn't support automated access to its website and may block
it, so this can stop working at any time. Don't run it more often than you need.

## Licence

Public domain, see [LICENSE](LICENSE).
