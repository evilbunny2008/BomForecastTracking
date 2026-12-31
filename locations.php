<?php
	// The places being tracked, from config.php: key => name, grid, weewx_db, bom_station, timezone, mqtt_topic.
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
				"bom_station" => $l["bom_station"] ?? "",	// only used without a weewx_db
				"timezone" => $l["timezone"] ?? $cfg["timezone"],
				// Only the first place uses the main topic by default, so the others can't overwrite it.
				"mqtt_topic" => $l["mqtt_topic"] ?? (count($out) == 0 ? ($cfg["mqtt_topic"] ?? "") : ""),
			);
		}

		if(count($out) == 0)
			throw new Exception("no locations in config.php");

		return $out;
	}
