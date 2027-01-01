<?php
	// A day's rain from one of BoM's rain gauges, out of its public three hourly rainfall bulletins, for a
	// location with 'bom_rain_gauge' => 'IDN60164/Some Post Office' (the bulletin, and the name in it).
	//
	// A bulletin has the last eight periods, ending at 3AM, 6AM ... 12AM. Each run keeps what it sees in
	// data/bom-rain.json, and a day is done once all eight of its own are known.

	const BOM_RAIN_FILE = __DIR__ . "/data/bom-rain.json";

	// End of each period (Y-m-d H:i, local) => mm
	function bomRainRead($gauge)
	{
		static $got = array();

		list($product, $name) = array_pad(explode("/", $gauge, 2), 2, "");
		if(!preg_match('/^ID[A-Z]\d{5}$/', $product) || $name == "")
			throw new Exception("'bom_rain_gauge' should look like 'IDN60164/Some Post Office'");

		if(!isset($got[$product]))
			$got[$product] = @file_get_contents("ftp://ftp.bom.gov.au/anon/gen/fwo/" . $product . ".html", false,
				stream_context_create(array("ftp" => array("timeout" => 30))));
		if(!$got[$product])
			throw new Exception("could not read BoM's rainfall bulletin " . $product);

		$text = function($s) { return trim(preg_replace('/[\s\x{a0}]+/u', " ", html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, "UTF-8"))); };
		$html = mb_convert_encoding($got[$product], "UTF-8", mb_check_encoding($got[$product], "UTF-8") ? "UTF-8" : "ISO-8859-1");

		if(!preg_match('/Issued at (\d+:\d+ [AP]M) \w+ \w+ (\d+ \w+ \d{4})/', $text($html), $m)
				|| ($issued = strtotime($m[2] . " " . $m[1])) === false || !str_contains($html, "3 hour period"))
			throw new Exception($product . " does not look like a three hourly rainfall bulletin");

		$ends = array();
		$values = null;
		preg_match_all('#<tr\b.*?</tr>#is', $html, $rows);
		foreach($rows[0] as $row)
		{
			preg_match_all('#<t[dh]\b[^>]*>(.*?)</t[dh]>#is', $row, $cells);
			$cells = array_map($text, $cells[1]);
			$hours = array_values(preg_grep('/^\d+[AP]M$/', $cells));
			if(count($ends) == 0 && count($hours) == 8)
				$ends = $hours;
			else if(($cells[0] ?? "") === $name && count($cells) == 9)
				$values = array_slice($cells, 1);
		}
		if(count($ends) == 0)
			throw new Exception($product . ": no period times found");
		if($values === null)
			throw new Exception("'" . $name . "' is not in " . $product);

		// Date the periods by going back from when it was issued.
		$out = array();
		$t = $issued;
		for($i = 7; $i >= 0; $i--)
		{
			$at = strtotime(date("Y-m-d", $t) . " " . $ends[$i]);
			if($at > $t)
				$at = strtotime(date("Y-m-d", $t) . " -1 day " . $ends[$i]);
			if(is_numeric($values[$i]))
				$out[date("Y-m-d H:i", $at)] = (float)$values[$i];
			$t = $at - 1;
		}
		return $out;
	}

	// The day's total, or null until all eight periods are known.
	function bomRainDay($seen, $date)
	{
		$sum = 0;
		foreach(array("03", "06", "09", "12", "15", "18", "21", "24") as $h)
		{
			$at = $h == "24" ? date("Y-m-d", strtotime($date . " +1 day")) . " 00:00" : $date . " " . $h . ":00";
			if(!isset($seen[$at]))
				return null;
			$sum += $seen[$at];
		}
		return round($sum, 1);
	}

	// Read the bulletin, then fill in finished days that have a forecast but no rain yet.
	function bomRainActuals($db, $key, $gauge)
	{
		$all = is_file(BOM_RAIN_FILE) ? json_decode(file_get_contents(BOM_RAIN_FILE), true) : null;
		$all = is_array($all) ? $all : array();
		$seen = $all[$key][$gauge] ?? array();

		$error = null;
		try
		{
			$seen = array_merge($seen, bomRainRead($gauge));
			ksort($seen);
			$seen = array_slice($seen, -80, null, true);
			$all[$key] = array($gauge => $seen);
			if(!is_dir(dirname(BOM_RAIN_FILE)))
				mkdir(dirname(BOM_RAIN_FILE), 0755);
			if(file_put_contents(BOM_RAIN_FILE . ".new", json_encode($all, JSON_PRETTY_PRINT)) === false
					|| !rename(BOM_RAIN_FILE . ".new", BOM_RAIN_FILE))
				$error = new Exception("could not save " . BOM_RAIN_FILE);
		}
		catch(Exception $e)
		{
			$error = $e;	// still use what earlier runs kept
		}

		$stmt = $db->prepare("UPDATE daily_forecast SET actual_rain = ?, actual_rain_logged_at = ?
			WHERE location = ? AND forecast_date = ? AND actual_rain_logged_at IS NULL AND forecast_logged_at IS NOT NULL");
		foreach(array_unique(array_map(function($at) { return substr($at, 0, 10); }, array_keys($seen))) as $date)
			if($date < date("Y-m-d") && ($mm = bomRainDay($seen, $date)) !== null)
				$stmt->execute(array($mm, date("Y-m-d H:i:s"), $key, $date));

		if($error)
			throw $error;
	}
