#!/usr/bin/php -q
<?php
	// Logs BOM's daily forecasts and, once each day is over, what a weather station there measured.
	// Does each location in config.php in turn; trouble with one doesn't stop the others.
	// --log-today  log today's forecast even if it already is
	// --from-cron  wait 30 seconds to 5 minutes first, so not everyone asks BOM at the same moment
	if(PHP_SAPI !== "cli")	// it sits next to index.php, so a web server could be asked to run it
		exit;

	$cfg = require(__DIR__ . "/config.php");
	require_once(__DIR__ . "/locations.php");
	require_once(__DIR__ . "/bom-station.php");
	require_once(__DIR__ . "/bom-rain.php");
	require_once(__DIR__ . "/wu-station.php");
	date_default_timezone_set($cfg["timezone"]);
	foreach($cfg["mqtt_includes"] as $f)
		require_once($f);

	try
	{
		$locations = locations($cfg);
	}
	catch(Exception $e)
	{
		fwrite(STDERR, "bom-forecast: " . $e->getMessage() . "\n");
		exit(1);
	}

	$key = "";		// the location being done
	$loc = array();		// and its settings

	function complain($msg)
	{
		global $key;
		fwrite(STDERR, "bom-forecast (" . $key . "): " . $msg . "\n");
	}

	if(in_array("--from-cron", $argv))
		sleep(random_int(30, 300));

	// Table in the location's WeeWX database, quoted.
	function weewx($table)
	{
		global $loc;
		return "`" . str_replace("`", "", $loc["weewx_db"]) . "`." . $table;
	}

	function publish($topic, $payload)
	{
		global $loc;
		if($loc["mqtt_topic"] != "" && function_exists("mqttpublish"))
			mqttpublish($loc["mqtt_topic"] . "/" . $topic, $payload, true);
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

	// ---- bom database logging (table bom.daily_forecast, one row per location and date) ----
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

	// Copy actual min/max, max UV and rain from weewx onto finished days that have a logged forecast and
	// no actuals yet, or fewer readings than weewx now holds (weewx caught up late). Days without
	// a forecast are skipped. Meant for the 00:10 run, but run on every run so a missed one is
	// caught up later. A day only counts as finished once weewx has a record at or after the
	// following midnight. weewx's daily summaries run local midnight to midnight.
	function logActuals()
	{
		global $cfg, $key, $loc;
		$db = bomDb();
		if($db !== null && ($loc["source"] == "bom" || $loc["source"] == "wu"))
		{
			try
			{
				if($loc["source"] == "bom")
					bomStationActuals($db, $key, $loc["bom_station"], $loc["bom_rain_gauge"] == "");
				else
					wuActuals($db, $key, $loc["wu_station"], $loc["bom_rain_gauge"] == "", $cfg["wu_key"] ?? "", $loc["wu_uv"]);
			}
			catch(Exception $e)
			{
				complain("station readings: " . $e->getMessage());
			}
		}

		if($db !== null && $loc["wu_uv_station"] != "" && $loc["source"] != "weewx")
		{
			try
			{
				wuUvActuals($db, $key, $loc["wu_uv_station"], $loc["wu_uv_factor"], $cfg["wu_key"] ?? "");
			}
			catch(Exception $e)
			{
				complain("UV readings: " . $e->getMessage());
			}
		}

		if($db !== null && $loc["bom_rain_gauge"] != "")
		{
			try
			{
				bomRainActuals($db, $key, $loc["bom_rain_gauge"]);
			}
			catch(Exception $e)
			{
				complain("rain gauge: " . $e->getMessage());
			}
		}

		if($db === null || $loc["source"] != "weewx")
			return;

		try
		{
			$last = (int)$db->query("SELECT MAX(dateTime) FROM " . weewx("archive"))->fetch_row()[0];
			$stmt = $db->prepare("SELECT forecast_date, forecast_logged_at, actual_count, actual_uv_count, actual_rain_count,
					(f.forecast_uv IS NOT NULL OR EXISTS (SELECT 1 FROM forecast_lead l WHERE l.location = f.location
						AND l.forecast_date = f.forecast_date AND l.forecast_uv IS NOT NULL)) AS has_uv
				FROM daily_forecast f WHERE location = ? AND forecast_date < ? ORDER BY forecast_date");
			$today = date("Y-m-d");
			$stmt->bind_param("ss", $key, $today);
			$stmt->execute();
			$days = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
		}
		catch(mysqli_sql_exception $e)
		{
			complain("logging actuals failed: " . $e->getMessage());
			return;
		}

		if(count($days) == 0)
			return;

		// weewx daily summary => the columns it fills in, its reading count's column first
		$types = array(
			"outTemp" => array("actual_count", "actual_min = ?, actual_min_time = ?, actual_max = ?, actual_max_time = ?,
				actual_count = ?, actual_logged_at = ?"),
			"UV" => array("actual_uv_count", "actual_uv = ?, actual_uv_time = ?, actual_uv_count = ?, actual_uv_logged_at = ?"),
			"rain" => array("actual_rain_count", "actual_rain = ?, actual_rain_count = ?, actual_rain_logged_at = ?"),
		);

		if($loc["bom_rain_gauge"] != "")
			unset($types["rain"]);

		foreach($types as $type => list($countCol, $set))
		{
			try
			{
				$sums = array();
				$res = $db->query("SELECT * FROM " . weewx("archive_day_" . $type) . "
					WHERE dateTime >= " . strtotime($days[0]["forecast_date"]));
				while($r = $res->fetch_assoc())
					$sums[(int)$r["dateTime"]] = $r;

				$stmt = $db->prepare("UPDATE daily_forecast SET " . $set . " WHERE location = ? AND forecast_date = ?");
				foreach($days as $day)
				{
					$date = $day["forecast_date"];
					$d = $sums[strtotime($date)] ?? null;
					if($d === null || $d[$type == "rain" ? "sum" : "max"] === null || $last < strtotime($date . " +1 day")
							|| ($type == "UV" ? !$day["has_uv"] : $day["forecast_logged_at"] === null)
							|| ($day[$countCol] !== null && $d["count"] <= $day[$countCol]))
						continue;

					$time = function($k) use ($d) { return $d[$k] === null ? null : date("Y-m-d H:i:s", (int)$d[$k]); };
					$now = date("Y-m-d H:i:s");
					if($type == "outTemp")
						$v = array(round($d["min"], 1), $time("mintime"), round($d["max"], 1), $time("maxtime"), $d["count"], $now);
					else if($type == "UV")
						$v = array(round($d["max"], 1), $time("maxtime"), $d["count"], $now);
					else
						$v = array(round($d["sum"], 1), $d["count"], $now);

					$stmt->execute(array_merge($v, array($key, $date)));
				}
			}
			catch(mysqli_sql_exception $e)
			{
				if($e->getCode() != 1146)	// no such table: this station doesn't record it
					complain("logging actual " . $type . " failed: " . $e->getMessage());
			}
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

	// Does today's forecast need logging? Yes if it hasn't been, and again between 6am and 9am if it was
	// logged before 6am. With a run every 3 hours one always falls in there, whatever the timezone.
	function todayNeedsLogging()
	{
		global $key;
		$db = bomDb();
		if($db === null)
			return false;	// can't log anyway

		try
		{
			$stmt = $db->prepare("SELECT forecast_logged_at FROM daily_forecast
				WHERE location = ? AND forecast_date = ? AND forecast_logged_at IS NOT NULL");
			$stmt->execute(array($key, date("Y-m-d")));
			$row = $stmt->get_result()->fetch_row();
			return !$row || (date("G") >= 6 && date("G") < 9 && $row[0] < date("Y-m-d 06:00:00"));
		}
		catch(mysqli_sql_exception $e)
		{
			complain("database check failed: " . $e->getMessage());
			return false;
		}
	}

	// Record today's forecast min/max. A later log the same day overwrites it, except that a
	// missing min or max (BOM drops today's min during the day) keeps the earlier value.
	function logTodayForecast($dt, $air, $iconCode, $desc)
	{
		global $key;
		if($dt->format('Y-m-d') != date('Y-m-d'))
		{
			// BOM can be slow to roll over to the new day; the next run gets it, so only later is it a problem.
			if(date("G") >= 3)
				complain("day 0 is " . $dt->format('Y-m-d') . ", not today; not logging");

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
			$stmt = $db->prepare("INSERT INTO daily_forecast (location, forecast_date, forecast_min, forecast_max,
					forecast_uv, uv_protect_start, uv_protect_end, " . RAIN_COLS . ", icon_code, description, forecast_logged_at)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE forecast_min = COALESCE(VALUES(forecast_min), forecast_min),
					forecast_max = COALESCE(VALUES(forecast_max), forecast_max),
					forecast_uv = COALESCE(VALUES(forecast_uv), forecast_uv),
					uv_protect_start = COALESCE(VALUES(uv_protect_start), uv_protect_start),
					uv_protect_end = COALESCE(VALUES(uv_protect_end), uv_protect_end), " . rainUpdates() . ",
					icon_code = VALUES(icon_code), description = VALUES(description), forecast_logged_at = VALUES(forecast_logged_at)");
			$date = $dt->format('Y-m-d');
			$rain = rainFields($air);
			$stmt->bind_param("ssdddss" . RAIN_TYPES . "iss", $key, $date, $min, $max, $uv, $uvStart, $uvEnd,
				...array_merge($rain, array($iconCode, $desc, date("Y-m-d H:i:s"))));
			$stmt->execute();
		}
		catch(mysqli_sql_exception $e)
		{
			complain("logging forecast failed: " . $e->getMessage());
		}
	}

	// Record a forecast for a later day (table bom.daily_forecast holds the same-day one), keyed by
	// location, date and lead time in days. Logged on the same runs as today's forecast, so lead 1 is the
	// forecast as it stood at 6am the day before. Missing values keep the earlier log's.
	function logLeadForecast($dt, $air, $iconCode, $desc)
	{
		global $key;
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
			$stmt = $db->prepare("INSERT INTO forecast_lead (location, forecast_date, lead_days, forecast_min, forecast_max,
					forecast_uv, " . RAIN_COLS . ", icon_code, description, logged_at)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
				ON DUPLICATE KEY UPDATE forecast_min = COALESCE(VALUES(forecast_min), forecast_min),
					forecast_max = COALESCE(VALUES(forecast_max), forecast_max),
					forecast_uv = COALESCE(VALUES(forecast_uv), forecast_uv), " . rainUpdates() . ",
					icon_code = VALUES(icon_code), description = VALUES(description), logged_at = VALUES(logged_at)");
			$rain = rainFields($air);
			$stmt->bind_param("ssiddd" . RAIN_TYPES . "iss", $key, $date, $lead, $min, $max, $uv,
				...array_merge($rain, array($iconCode, $desc, date("Y-m-d H:i:s"))));
			$stmt->execute();
		}
		catch(mysqli_sql_exception $e)
		{
			complain("logging " . $lead . "-day forecast failed: " . $e->getMessage());
		}
	}

	// BOM's daily forecast for the location: its list of days. Places in the same grid square share one request.
	function fetchDaily()
	{
		global $loc;
		static $got = array();

		if(!preg_match('#^\d+/\d+$#', $loc["grid"]))
			throw new Exception("set 'grid' in config.php first");

		$url = "https://api.bom.gov.au/apikey/v1/forecasts/daily/" . $loc["grid"] . "?timezone=" . $loc["timezone"];
		if(isset($got[$url]))
			return $got[$url];

		if(count($got) > 0)
			sleep(2);

		// ignore_errors makes file_get_contents return the body on 4xx/5xx so we can show it.
		$ctx = stream_context_create(array("http" => array("ignore_errors" => true, "timeout" => 30)));
		$body = @file_get_contents($url, false, $ctx);
		if($body === false)
		{
			$err = error_get_last();
			throw new Exception("fetch failed: " . ($err ? $err["message"] : "no response"));
		}

		$status = isset($http_response_header[0]) ? $http_response_header[0] : "";
		if(!preg_match('#^HTTP/\S+\s+2\d\d#', $status))
			throw new Exception("HTTP error from " . $url . ": " . ($status != "" ? $status : "no status") . bodyText($body));

		if($body == "")
			throw new Exception("empty response from " . $url);

		$data = json_decode($body, true);
		if($data === null)
			throw new Exception("invalid JSON (" . json_last_error_msg() . ")" . bodyText($body));

		if(!isset($data["fcst"]["daily"]) || !is_array($data["fcst"]["daily"]))
			throw new Exception("unexpected JSON, no fcst.daily. Top-level keys: "
				. (is_array($data) ? implode(", ", array_keys($data)) : gettype($data)) . bodyText($body));

		$data = $data["fcst"]["daily"];
		if(count($data) < 4)
			throw new Exception("only " . count($data) . " days in forecast, expected at least 4");

		return $got[$url] = $data;
	}

	// A server's response for an error message: HTML tags stripped, trimmed.
	function bodyText($body)
	{
		$text = html_entity_decode(strip_tags($body), ENT_QUOTES | ENT_HTML5, "UTF-8");
		$text = trim(preg_replace("/[ \t]*\n\s*/", "\n", $text));
		if(strlen($text) > 2000)
			$text = substr($text, 0, 2000) . "...";
		return $text == "" ? "" : "\n" . $text;
	}

	$failed = false;
	foreach($locations as $key => $loc)
	{
		$key = (string)$key;
		date_default_timezone_set($loc["timezone"]);

		// Actuals first, so a BOM outage doesn't stop them.
		logActuals();

		// Today's forecast is first logged by the 00:10 run (or the first run that day if that was
		// missed), then refreshed by the 6am run. --log-today forces it.
		$logToday = in_array("--log-today", $argv) || todayNeedsLogging();

		try
		{
			$data = fetchDaily();
		}
		catch(Exception $e)
		{
			complain($e->getMessage());
			$failed = true;
			continue;
		}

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
	}

	exit($failed ? 1 : 0);
