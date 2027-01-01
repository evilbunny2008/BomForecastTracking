<?php
	// The places being tracked, from config.php: key => name, grid, timezone, mqtt_topic and where its actual readings come from.
	// A config.php from before there were several has no 'locations'; its one place becomes 'home'.
	function locations($cfg)
	{
		$list = $cfg["locations"] ?? array("home" => array("name" => "Home", "grid" => $cfg["grid"] ?? "",
			"weewx_db" => $cfg["weewx_db"] ?? ""));

		$out = array();
		foreach($list as $key => $l)
		{
			if(!preg_match('/^[a-z0-9_-]{1,32}$/', (string)$key))
				throw new Exception("location '" . $key . "' in config.php: use only a-z, 0-9, - and _, at most 32");

			$out[(string)$key] = array(
				"name" => $l["name"] ?? (string)$key,
				"grid" => $l["grid"] ?? "",
				"weewx_db" => $l["weewx_db"] ?? "",
				"bom_station" => $l["bom_station"] ?? "",
				"wu_station" => $l["wu_station"] ?? "",
				"wu_uv" => ($l["wu_uv"] ?? true) && ($l["wu_uv_station"] ?? "") == "",
				"wu_uv_station" => $l["wu_uv_station"] ?? "",	// used for UV, unless that comes from WeeWX
				"wu_uv_factor" => (float)($l["wu_uv_factor"] ?? 1),
				"bom_rain_gauge" => $l["bom_rain_gauge"] ?? "",	// used for rain whatever the source
				// The first of these that is set is the one used.
				"source" => ($l["weewx_db"] ?? "") != "" ? "weewx" : (($l["bom_station"] ?? "") != "" ? "bom"
					: (($l["wu_station"] ?? "") != "" ? "wu" : "")),
				"timezone" => $l["timezone"] ?? $cfg["timezone"],
				// Only the first place uses the main topic by default, so the others can't overwrite it.
				"mqtt_topic" => $l["mqtt_topic"] ?? (count($out) == 0 ? ($cfg["mqtt_topic"] ?? "") : ""),
			);
		}

		if(count($out) == 0)
			throw new Exception("no locations in config.php");

		return $out;
	}
