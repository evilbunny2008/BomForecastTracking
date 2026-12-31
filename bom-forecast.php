#!/usr/bin/php -q
<?php
	// Logs BOM's daily forecasts and, once each day is over, what the weather station measured.
	// --log-today  log today's forecast even if it already is
	// --from-cron  wait 30 seconds to 5 minutes first, so not everyone asks BOM at the same moment
	if(PHP_SAPI !== "cli")	// it sits next to index.php, so a web server could be asked to run it
		exit;

	$cfg = require(__DIR__ . "/config.php");
	date_default_timezone_set($cfg["timezone"]);
	foreach($cfg["mqtt_includes"] as $f)
		require_once($f);

	if(!preg_match('#^\d+/\d+$#', $cfg["grid"]))
	{
		fwrite(STDERR, "bom-forecast: set 'grid' in config.php first\n");
		exit(1);
	}

	if(in_array("--from-cron", $argv))
		sleep(random_int(30, 300));

	// Table in WeeWX's database, quoted.
	function weewx($table)
	{
		global $cfg;
		return "`" . str_replace("`", "", $cfg["weewx_db"]) . "`." . $table;
	}

	function publish($topic, $payload)
	{
		global $cfg;
		if(function_exists("mqttpublish"))
			mqttpublish($cfg["mqtt_topic"] . "/" . $topic, $payload, true);
	}

	// New BOM API returns a numeric icon_code instead of a descriptor string.
	// Map it to the icon filename and a readable description.
	function bomIconCode($code)
	{
		global $cfg;
		$codes = array(
			1 => array("sunny", "Sunny"),
			2 => array("clear", "Clear"),
			3 => array("partly_cloudy", "Partly Cloudy"),
			4 => array("cloudy", "Cloudy"),
			6 => array("haze", "Hazy"),
			8 => array("light_rain", "Light Rain"),
			9 => array("wind", "Windy"),
			10 => array("fog", "Fog"),
			11 => array("showers", "Shower"),
			12 => array("rain", "Rain"),
			13 => array("dust", "Dusty"),
			14 => array("frost", "Frost"),
			15 => array("snow", "Snow"),
			16 => array("storms", "Storm"),
			17 => array("light_showers", "Light Shower"),
			18 => array("heavy_showers", "Heavy Shower"),
			19 => array("cyclone", "Cyclone"),
		);

		$code = (int)$code;
		if(!isset($codes[$code]))
			return array($cfg["icon_path"] . "cloudy.svg", "Unknown (" . $code . ")");

		return array($cfg["icon_path"] . $codes[$code][0] . ".svg", $codes[$code][1]);
	}

	// Round to whole degrees; the new API returns values like 30.800001. Keeps "" for null.
	function fmtTemp($v)
	{
		return ($v === null) ? "" : round($v);
	}

	// ---- bom database logging (table bom.daily_forecast, one row per date) ----
	// Database problems are reported on stderr but never stop the MQTT updates.
	function bomDb()
	{
		global $cfg;
		static $db = null, $failed = false;

		if($db !== null || $failed)
			return $db;

		try
		{
			mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
			$db = new mysqli($cfg["db"]["host"], $cfg["db"]["user"], $cfg["db"]["pass"], $cfg["db"]["name"]);
		}
		catch(mysqli_sql_exception $e)
		{
			fwrite(STDERR, "bom-forecast: database connect failed: " . $e->getMessage() . "\n");
			$failed = true;
		}

		return $db;
	}

	// Copy actual min/max (and max UV) from weewx onto finished days that have a logged forecast and no
	// actuals yet, or fewer readings than weewx now holds (weewx caught up late). Days without
	// a forecast are skipped. Meant for the 00:10 run, but run on every run so a missed one is
	// caught up later. A day only counts as finished once weewx has a record at or after the
	// following midnight.
	function logActuals()
	{
		$db = bomDb();
		if($db === null)
			return;

		try
		{
			$db->query("UPDATE daily_forecast f
				JOIN " . weewx("archive_day_outTemp") . " d ON d.dateTime = UNIX_TIMESTAMP(f.forecast_date)
				SET f.actual_min = ROUND(d.min, 1), f.actual_min_time = FROM_UNIXTIME(d.mintime),
					f.actual_max = ROUND(d.max, 1), f.actual_max_time = FROM_UNIXTIME(d.maxtime),
					f.actual_count = d.count, f.actual_logged_at = NOW()
				WHERE f.forecast_logged_at IS NOT NULL
					AND f.forecast_date < CURDATE()
					AND d.max IS NOT NULL
					AND (f.actual_count IS NULL OR d.count > f.actual_count)
					AND (SELECT MAX(dateTime) FROM " . weewx("archive") . ")
						>= UNIX_TIMESTAMP(f.forecast_date + INTERVAL 1 DAY)");

			// Same again for the daily UV maximum, on days that have a UV forecast.
			$db->query("UPDATE daily_forecast f
				JOIN " . weewx("archive_day_UV") . " d ON d.dateTime = UNIX_TIMESTAMP(f.forecast_date)
				SET f.actual_uv = ROUND(d.max, 1), f.actual_uv_time = FROM_UNIXTIME(d.maxtime),
					f.actual_uv_count = d.count, f.actual_uv_logged_at = NOW()
				WHERE (f.forecast_uv IS NOT NULL OR EXISTS (SELECT 1 FROM forecast_lead l
						WHERE l.forecast_date = f.forecast_date AND l.forecast_uv IS NOT NULL))
					AND f.forecast_date < CURDATE()
					AND d.max IS NOT NULL
					AND (f.actual_uv_count IS NULL OR d.count > f.actual_uv_count)
					AND (SELECT MAX(dateTime) FROM " . weewx("archive") . ")
						>= UNIX_TIMESTAMP(f.forecast_date + INTERVAL 1 DAY)");

			// And the day's rain total (weewx daily summaries run local midnight to midnight, mm).
			$db->query("UPDATE daily_forecast f
				JOIN " . weewx("archive_day_rain") . " d ON d.dateTime = UNIX_TIMESTAMP(f.forecast_date)
				SET f.actual_rain = ROUND(d.sum, 1), f.actual_rain_count = d.count, f.actual_rain_logged_at = NOW()
				WHERE f.forecast_logged_at IS NOT NULL
					AND f.forecast_date < CURDATE()
					AND d.sum IS NOT NULL
					AND (f.actual_rain_count IS NULL OR d.count > f.actual_rain_count)
					AND (SELECT MAX(dateTime) FROM " . weewx("archive") . ")
						>= UNIX_TIMESTAMP(f.forecast_date + INTERVAL 1 DAY)");
		}
		catch(mysqli_sql_exception $e)
		{
			fwrite(STDERR, "bom-forecast: logging actuals failed: " . $e->getMessage() . "\n");
		}
	}

	// Rain forecast for the whole day: chance of any rain, the amounts with a 75/50/25/10% chance
	// of being exceeded, and the chances of 10mm and 25mm. Nulls where BOM leaves them out.
	function rainFields($air)
	{
		$p = isset($air["precip"]) ? $air["precip"] : array();
		$pct = function($k) use ($p) { return isset($p[$k]) ? (int)round($p[$k]) : null; };
		$mm = function($k) use ($p) { return isset($p[$k]) ? round($p[$k], 1) : null; };
		return array($pct("any_probability_percent"),
			$mm("exceeding_75percentchance_total_mm"), $mm("exceeding_50percentchance_total_mm"),
			$mm("exceeding_25percentchance_total_mm"), $mm("exceeding_10percentchance_total_mm"),
			$pct("10mm_probability_percent"), $pct("25mm_probability_percent"));
	}

	// Insert columns and ON DUPLICATE KEY updates for the rain fields, in rainFields() order.
	define("RAIN_COLS", "forecast_rain_chance, forecast_rain_75, forecast_rain_50, forecast_rain_25,
		forecast_rain_10, forecast_rain_10mm_chance, forecast_rain_25mm_chance");
	define("RAIN_TYPES", "iddddii");
	function rainUpdates()
	{
		$out = array();
		foreach(array_map("trim", explode(",", RAIN_COLS)) as $c)
			$out[] = $c . " = COALESCE(VALUES(" . $c . "), " . $c . ")";
		return implode(", ", $out);
	}

	// Has today's forecast already been logged?
	function todayForecastLogged()
	{
		$db = bomDb();
		if($db === null)
			return true;	// can't log anyway

		try
		{
			$res = $db->query("SELECT 1 FROM daily_forecast WHERE forecast_date = CURDATE() AND forecast_logged_at IS NOT NULL");
			return $res->num_rows > 0;
		}
		catch(mysqli_sql_exception $e)
		{
			fwrite(STDERR, "bom-forecast: database check failed: " . $e->getMessage() . "\n");
			return true;
		}
	}

	// Record today's forecast min/max. A later log the same day overwrites it, except that a
	// missing min or max (BOM drops today's min during the day) keeps the earlier value.
	function logTodayForecast($dt, $air, $iconCode, $desc)
	{
		if($dt->format('Y-m-d') != date('Y-m-d'))
		{
			fwrite(STDERR, "bom-forecast: day 0 is " . $dt->format('Y-m-d') . ", not today; not logging\n");
			return;
		}

		$db = bomDb();
		if($db === null)
			return;

		$min = isset($air["temp_min_cel"]) ? round($air["temp_min_cel"], 1) : null;
		$max = isset($air["temp_max_cel"]) ? round($air["temp_max_cel"], 1) : null;

		// UV: clear-sky daily maximum and the sun protection period (UTC times -> local).
		$rad = isset($air["radiation"]) ? $air["radiation"] : array();
		$uv = isset($rad["uv_clear_sky_max_code"]) ? round($rad["uv_clear_sky_max_code"], 1) : null;
		$localTime = function($k) use ($rad)
		{
			if(empty($rad[$k]))
				return null;
			$t = new DateTimeImmutable($rad[$k], new DateTimeZone('UTC'));
			return $t->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('H:i:s');
		};
		$uvStart = $localTime("uv_period_start");
		$uvEnd = $localTime("uv_period_end");

		try
		{
			$stmt = $db->prepare("INSERT INTO daily_forecast (forecast_date, forecast_min, forecast_max,
					forecast_uv, uv_protect_start, uv_protect_end, " . RAIN_COLS . ", icon_code, description, forecast_logged_at)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
				ON DUPLICATE KEY UPDATE forecast_min = COALESCE(VALUES(forecast_min), forecast_min),
					forecast_max = COALESCE(VALUES(forecast_max), forecast_max),
					forecast_uv = COALESCE(VALUES(forecast_uv), forecast_uv),
					uv_protect_start = COALESCE(VALUES(uv_protect_start), uv_protect_start),
					uv_protect_end = COALESCE(VALUES(uv_protect_end), uv_protect_end), " . rainUpdates() . ",
					icon_code = VALUES(icon_code), description = VALUES(description), forecast_logged_at = NOW()");
			$date = $dt->format('Y-m-d');
			$rain = rainFields($air);
			$stmt->bind_param("sdddss" . RAIN_TYPES . "is", $date, $min, $max, $uv, $uvStart, $uvEnd, ...array_merge($rain, array($iconCode, $desc)));
			$stmt->execute();
		}
		catch(mysqli_sql_exception $e)
		{
			fwrite(STDERR, "bom-forecast: logging forecast failed: " . $e->getMessage() . "\n");
		}
	}

	// Record a forecast for a later day (table bom.daily_forecast holds the same-day one), keyed by
	// date and lead time in days. Logged on the same runs as today's forecast, so lead 1 is the
	// forecast as it stood at 6am the day before. Missing values keep the earlier log's.
	function logLeadForecast($dt, $air, $iconCode, $desc)
	{
		$date = $dt->format('Y-m-d');
		$lead = (int)round((strtotime($date . " UTC") - strtotime(date('Y-m-d') . " UTC")) / 86400);
		if($lead < 1)
			return;

		$db = bomDb();
		if($db === null)
			return;

		$min = isset($air["temp_min_cel"]) ? round($air["temp_min_cel"], 1) : null;
		$max = isset($air["temp_max_cel"]) ? round($air["temp_max_cel"], 1) : null;
		$uv = isset($air["radiation"]["uv_clear_sky_max_code"]) ? round($air["radiation"]["uv_clear_sky_max_code"], 1) : null;

		try
		{
			$stmt = $db->prepare("INSERT INTO forecast_lead (forecast_date, lead_days, forecast_min, forecast_max,
					forecast_uv, " . RAIN_COLS . ", icon_code, description, logged_at)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
				ON DUPLICATE KEY UPDATE forecast_min = COALESCE(VALUES(forecast_min), forecast_min),
					forecast_max = COALESCE(VALUES(forecast_max), forecast_max),
					forecast_uv = COALESCE(VALUES(forecast_uv), forecast_uv), " . rainUpdates() . ",
					icon_code = VALUES(icon_code), description = VALUES(description), logged_at = NOW()");
			$rain = rainFields($air);
			$stmt->bind_param("siddd" . RAIN_TYPES . "is", $date, $lead, $min, $max, $uv, ...array_merge($rain, array($iconCode, $desc)));
			$stmt->execute();
		}
		catch(mysqli_sql_exception $e)
		{
			fwrite(STDERR, "bom-forecast: logging " . $lead . "-day forecast failed: " . $e->getMessage() . "\n");
		}
	}

	// Actuals first, so a BOM outage doesn't stop them.
	logActuals();

	// Today's forecast is first logged by the 00:10 run (or the first run that day if that was
	// missed), then refreshed by the 6am run. --log-today forces it.
	$logToday = in_array("--log-today", $argv) || date('G') == 6 || !todayForecastLogged();

	$url = "https://api.bom.gov.au/apikey/v1/forecasts/daily/" . $cfg["grid"] . "?timezone=" . $cfg["timezone"];
	// Print an error with the server's response body (HTML tags stripped, trimmed) and exit.
	function bomFail($msg, $body = "")
	{
		fwrite(STDERR, "bom-forecast: " . $msg . "\n");
		if($body != "")
		{
			$text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, "UTF-8");
			$text = trim(preg_replace("/[ \t]*\n\s*/", "\n", $text));
			if(strlen($text) > 2000)
				$text = substr($text, 0, 2000) . "...";
			fwrite(STDERR, $text . "\n");
		}
		exit(1);
	}

	// ignore_errors makes file_get_contents return the body on 4xx/5xx so we can show it.
	$ctx = stream_context_create(array("http" => array("ignore_errors" => true, "timeout" => 30)));
	$body = @file_get_contents($url, false, $ctx);
	if($body === false)
	{
		$err = error_get_last();
		bomFail("fetch failed: " . ($err ? $err["message"] : "no response"));
	}

	$status = isset($http_response_header[0]) ? $http_response_header[0] : "";
	if(!preg_match('#^HTTP/\S+\s+2\d\d#', $status))
		bomFail("HTTP error from " . $url . ": " . ($status != "" ? $status : "no status"), $body);

	if($body == "")
		bomFail("empty response from " . $url);

	$data = json_decode($body, true);
	if($data === null)
		bomFail("invalid JSON (" . json_last_error_msg() . ")", $body);

	if(!isset($data["fcst"]["daily"]) || !is_array($data["fcst"]["daily"]))
		bomFail("unexpected JSON, no fcst.daily. Top-level keys: " . (is_array($data) ? implode(", ", array_keys($data)) : gettype($data)), $body);

	$data = $data["fcst"]["daily"];

	if(count($data) < 4)
		bomFail("only " . count($data) . " days in forecast, expected at least 4");

	$forecast = array();
	foreach($data as $daynum => $daydata)
	{
		if($daynum >= 7)
			break;

		$air = $daydata["atm"]["surf_air"];

		$dt = new DateTimeImmutable($daydata["date_utc"], new DateTimeZone('UTC'));
		$dt = $dt->setTimezone(new DateTimeZone(date_default_timezone_get()));
		$iconCode = isset($air["weather"]["icon_code"]) ? (int)$air["weather"]["icon_code"] : null;
		list($icon, $desc) = bomIconCode($iconCode ?? 0);
		$min = fmtTemp(isset($air["temp_min_cel"]) ? $air["temp_min_cel"] : null);
		$max = fmtTemp(isset($air["temp_max_cel"]) ? $air["temp_max_cel"] : null);

		// Rainfall estimate, e.g. "1-5mm (60%)". The old API gave min/max amounts; the new one gives
		// the amount with a 50% chance of being exceeded, and possibly a 25% one too.
		// An &nbsp; rather than "" so a previous day's value gets cleared on the page.
		$rain = "&nbsp;";
		$precip = isset($air["precip"]) ? $air["precip"] : array();
		$r50 = isset($precip["exceeding_50percentchance_total_mm"]) ? $precip["exceeding_50percentchance_total_mm"] : null;
		$r25 = isset($precip["exceeding_25percentchance_total_mm"]) ? $precip["exceeding_25percentchance_total_mm"] : null;
		$chance = isset($precip["any_probability_percent"]) ? $precip["any_probability_percent"] : null;

		if($r25 !== null && $r25 > 0)
			$rain = round($r50 ?? 0) . "&ndash;" . round($r25) . "mm";
		else if($r50 !== null && $r50 > 0)
			$rain = round($r50) . "mm";

		if($rain != "&nbsp;" && $chance !== null)
			$rain .= " (" . round($chance) . "%)";

		$forecast["day_name_" . $daynum] = $dt->format('l');
		$forecast["day_icon_" . $daynum] = $icon;
		$forecast["day_min_" . $daynum] = $min;
		$forecast["day_max_" . $daynum] = $max;
		$forecast["day_desc_" . $daynum] = $desc;

		$forecast["day_rain_" . $daynum] = $rain;

		if($daynum == 0)
		{
			$tempRange = $desc . "; " . $min . "&deg;C - " . $max . "&deg;C";
			if($min == "" && $max != "")
				$tempRange = $desc . "; " . $max . "&deg;C";

			if($min != "" && $max == "")
				$tempRange = $desc . "; " . $min . "&deg;C";

			$str = array();
			$str["forecast_text"] = $tempRange;
			publish("day", $str);

			if($logToday)
				logTodayForecast($dt, $air, $iconCode, $desc);
		}
		else if($logToday)
			logLeadForecast($dt, $air, $iconCode, $desc);
	}

	publish("days", array("forecast_array" => $forecast));
