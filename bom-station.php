<?php
	// Actual readings from one of BoM's own weather stations, out of its public download feed, for a
	// location with 'bom_station' => 'IDN60920/066214' (the state's product and the station's number).
	//
	// The feed only has the present, so what each run sees is kept in data/bom-stations.json until the day is over:
	//   max   6am to 9pm;  min  6pm the evening before to 9am;  no UV
	//   rain  comes as 9am to 9am, and since 9am. The since-9am figure at midnight splits it into calendar days.

	const BOM_STATION_FILE = __DIR__ . "/data/bom-stations.json";

	// The station's elements by type: value, and start, end and time (of the reading itself) as timestamps.
	function bomStationRead($station)
	{
		static $got = array();

		if(!preg_match('#^(ID[A-Z]\d{5})/(\d{6})$#', $station, $m))
			throw new Exception("'bom_station' should look like 'IDN60920/066214'");

		if(!isset($got[$m[1]]))
		{
			$ctx = stream_context_create(array("ftp" => array("timeout" => 30)));
			$xml = @file_get_contents("ftp://ftp.bom.gov.au/anon/gen/fwo/" . $m[1] . ".xml", false, $ctx);
			$got[$m[1]] = $xml === false ? false : @simplexml_load_string($xml);
		}
		if(!$got[$m[1]])
			throw new Exception("could not read BoM's station feed " . $m[1]);

		$found = $got[$m[1]]->xpath("//station[@bom-id='" . $m[2] . "']");
		if(!$found)
			throw new Exception("station " . $m[2] . " is not in BoM's feed " . $m[1]);

		$out = array();
		foreach($found[0]->period as $p)
			foreach($p->xpath(".//element") as $e)
			{
				$type = (string)$e["type"];
				if(isset($out[$type]) || !isset($e["end-time-utc"]) || !is_numeric((string)$e))
					continue;
				$out[$type] = array("value" => (float)$e, "start" => strtotime($e["start-time-utc"]), "end" => strtotime($e["end-time-utc"]),
					"time" => isset($e["time-utc"]) ? strtotime($e["time-utc"]) : null, "seen" => strtotime($p["time-utc"]));
			}
		return $out;
	}

	// Add what the feed says now to a location's days: date => max, max_time, min, min_time, rain24 (to 9am
	// that day) and evening (rain from 9am to midnight). Works in the location's timezone.
	function bomStationKeep($days, $now)
	{
		// Only once the reading is late enough to stand for the day; a later one replaces it.
		$e = $now["maximum_air_temperature"] ?? null;
		if($e && $e["seen"] >= $e["end"] - 3 * 3600)
		{
			$d = date("Y-m-d", $e["end"]);
			$days[$d]["max"] = $e["value"];
			$days[$d]["max_time"] = $e["time"];
		}

		$e = $now["minimum_air_temperature"] ?? null;
		if($e && $e["seen"] >= $e["end"] - 3600)
		{
			$d = date("Y-m-d", $e["end"]);
			$days[$d]["min"] = $e["value"];
			$days[$d]["min_time"] = $e["time"];
		}

		$e = $now["rainfall_24hr"] ?? null;
		if($e)
			$days[date("Y-m-d", $e["end"])]["rain24"] = $e["value"];

		$e = $now["rainfall"] ?? null;
		if($e)
		{
			$d = date("Y-m-d", $e["start"]);
			$midnight = strtotime($d . " +1 day");
			if(abs($e["end"] - $midnight) <= 45 * 60)
				$days[$d]["evening"] = $e["value"];
		}

		ksort($days);
		return array_slice($days, -10, null, true);
	}

	// Rain from midnight to midnight, or null if a piece is missing.
	function bomStationRain($days, $date)
	{
		$before = date("Y-m-d", strtotime($date . " -1 day"));
		if(!isset($days[$before]["evening"], $days[$date]["rain24"], $days[$date]["evening"]))
			return null;
		return round(max(0, $days[$date]["rain24"] - $days[$before]["evening"]) + $days[$date]["evening"], 1);
	}

	// Read the feed, then fill in finished days that have a forecast but no actuals yet.
	function bomStationActuals($db, $key, $station, $wantRain)
	{
		$all = is_file(BOM_STATION_FILE) ? json_decode(file_get_contents(BOM_STATION_FILE), true) : null;
		$all = is_array($all) ? $all : array();
		$days = $all[$key][$station] ?? array();

		$error = null;
		try
		{
			$days = bomStationKeep($days, bomStationRead($station));
			$all[$key] = array($station => $days);
			if(!is_dir(dirname(BOM_STATION_FILE)))
				mkdir(dirname(BOM_STATION_FILE), 0755);
			if(file_put_contents(BOM_STATION_FILE . ".new", json_encode($all, JSON_PRETTY_PRINT)) === false
					|| !rename(BOM_STATION_FILE . ".new", BOM_STATION_FILE))
				$error = new Exception("could not save " . BOM_STATION_FILE);
		}
		catch(Exception $e)
		{
			$error = $e;	// still use what earlier runs kept
		}

		$temp = $db->prepare("UPDATE daily_forecast SET actual_min = ?, actual_min_time = ?, actual_max = ?, actual_max_time = ?,
				actual_logged_at = ? WHERE location = ? AND forecast_date = ? AND actual_logged_at IS NULL AND forecast_logged_at IS NOT NULL");
		$rain = $db->prepare("UPDATE daily_forecast SET actual_rain = ?, actual_rain_logged_at = ?
				WHERE location = ? AND forecast_date = ? AND actual_rain_logged_at IS NULL AND forecast_logged_at IS NOT NULL");
		$when = function($t) { return $t ? date("Y-m-d H:i:s", $t) : null; };
		$now = date("Y-m-d H:i:s");
		foreach($days as $date => $d)
		{
			if($date >= date("Y-m-d"))
				continue;
			if(isset($d["max"]) || isset($d["min"]))
				$temp->execute(array($d["min"] ?? null, $when($d["min_time"] ?? null), $d["max"] ?? null, $when($d["max_time"] ?? null), $now, $key, $date));
			$mm = $wantRain ? bomStationRain($days, $date) : null;
			if($mm !== null)
				$rain->execute(array($mm, $now, $key, $date));
		}

		if($error)
			throw $error;
	}
