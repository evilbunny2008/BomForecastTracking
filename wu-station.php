<?php
	// Actual readings from somebody's weather station on Weather Underground, for a location with
	// 'wu_station' => 'IEXAMPLE1'.
	// Needs 'wu_key', which Weather Underground gives to people whose own station sends to it.

	const WU_DAYS = 7;		// how far back to look for days still missing something
	const WU_ENOUGH = 260;		// of 288 readings; a day with fewer could have missed the top or bottom

	// One day's readings, 5 minutes apart. Never put the address in an error: it holds the key.
	function wuDay($station, $date, $wuKey)
	{
		static $got = array();

		if(!preg_match('/^[A-Z0-9]{3,20}$/', $station))
			throw new Exception("'" . $station . "' does not look like a Weather Underground station");
		if($wuKey == "")
			throw new Exception("set 'wu_key' in config.php to use a Weather Underground station");

		$id = $station . " " . $date;
		if(isset($got[$id]))
			return $got[$id];

		$ctx = stream_context_create(array("http" => array("ignore_errors" => true, "timeout" => 30)));
		$body = @file_get_contents("https://api.weather.com/v2/pws/history/all?stationId=" . $station . "&date="
			. str_replace("-", "", $date) . "&format=json&units=m&numericPrecision=decimal&apiKey=" . rawurlencode($wuKey), false, $ctx);
		$status = $http_response_header[0] ?? "no response";
		if($body === false || !preg_match('#^HTTP/\S+\s+20[04]#', $status))
			throw new Exception("Weather Underground, " . $station . ": " . $status);

		$data = json_decode($body, true);
		return $got[$id] = $data["observations"] ?? array();	// 204, no content: nothing that day
	}

	// Fill in finished days that have a forecast but no actuals yet.
	function wuActuals($db, $key, $station, $wantRain, $wuKey, $wantUv = true)
	{
		$stmt = $db->prepare("SELECT forecast_date, actual_logged_at, actual_rain_logged_at FROM daily_forecast
			WHERE location = ? AND forecast_date < ? AND forecast_date >= ? AND forecast_logged_at IS NOT NULL
				AND (actual_logged_at IS NULL" . ($wantRain ? " OR actual_rain_logged_at IS NULL" : "") . ") ORDER BY forecast_date");
		$stmt->execute(array($key, date("Y-m-d"), date("Y-m-d", strtotime("-" . WU_DAYS . " days"))));

		foreach($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $day)
		{
			$date = $day["forecast_date"];
			$now = date("Y-m-d H:i:s");

			if($day["actual_logged_at"] === null)
			{
				$min = $max = $uv = null;
				$n = $nUv = 0;
				foreach(wuDay($station, $date, $wuKey) as $o)
				{
					$hi = $o["metric"]["tempHigh"] ?? null;
					$lo = $o["metric"]["tempLow"] ?? null;
					if($hi !== null && $lo !== null)
					{
						$n++;
						if($max === null || $hi > $max[0])
							$max = array($hi, $o["obsTimeLocal"]);
						if($min === null || $lo < $min[0])
							$min = array($lo, $o["obsTimeLocal"]);
					}
					if($wantUv && isset($o["uvHigh"]))
					{
						$nUv++;
						if($uv === null || $o["uvHigh"] > $uv[0])
							$uv = array($o["uvHigh"], $o["obsTimeLocal"]);
					}
				}

				if($n >= WU_ENOUGH)
				{
					$hasUv = $nUv >= WU_ENOUGH;
					$db->prepare("UPDATE daily_forecast SET actual_min = ?, actual_min_time = ?, actual_max = ?, actual_max_time = ?,
							actual_count = ?, actual_logged_at = ?, actual_uv = ?, actual_uv_time = ?, actual_uv_count = ?,
							actual_uv_logged_at = ? WHERE location = ? AND forecast_date = ?")->execute(array(
						round($min[0], 1), $min[1], round($max[0], 1), $max[1], $n, $now,
						$hasUv ? round($uv[0], 1) : null, $hasUv ? $uv[1] : null, $hasUv ? $nUv : null, $hasUv ? $now : null,
						$key, $date));
				}
			}

			if($wantRain && $day["actual_rain_logged_at"] === null)
			{
				$rain = array();	// each is the total since midnight, so the day's is the highest
				foreach(wuDay($station, $date, $wuKey) as $o)
					if(isset($o["metric"]["precipTotal"]))
						$rain[] = $o["metric"]["precipTotal"];

				if(count($rain) >= WU_ENOUGH)
					$db->prepare("UPDATE daily_forecast SET actual_rain = ?, actual_rain_count = ?, actual_rain_logged_at = ?
							WHERE location = ? AND forecast_date = ?")->execute(array(round(max($rain), 1), count($rain), $now, $key, $date));
			}
		}
	}

	// Just the UV, for a location whose other readings come from elsewhere ('wu_uv_station'). $factor corrects
	// a sensor that has faded.
	function wuUvActuals($db, $key, $station, $factor, $wuKey)
	{
		if($factor <= 0)
			throw new Exception("'wu_uv_factor' has to be above 0");

		$stmt = $db->prepare("SELECT forecast_date FROM daily_forecast WHERE location = ? AND forecast_date < ? AND forecast_date >= ?
			AND forecast_logged_at IS NOT NULL AND actual_uv_logged_at IS NULL ORDER BY forecast_date");
		$stmt->execute(array($key, date("Y-m-d"), date("Y-m-d", strtotime("-" . WU_DAYS . " days"))));

		foreach($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $day)
		{
			$uv = null;
			$n = 0;
			foreach(wuDay($station, $day["forecast_date"], $wuKey) as $o)
				if(isset($o["uvHigh"]))
				{
					$n++;
					if($uv === null || $o["uvHigh"] > $uv[0])
						$uv = array($o["uvHigh"], $o["obsTimeLocal"]);
				}

			if($n >= WU_ENOUGH)
				$db->prepare("UPDATE daily_forecast SET actual_uv = ?, actual_uv_time = ?, actual_uv_count = ?, actual_uv_logged_at = ?
						WHERE location = ? AND forecast_date = ?")->execute(array(round($uv[0] * $factor, 1), $uv[1], $n,
					date("Y-m-d H:i:s"), $key, $day["forecast_date"]));
		}
	}
