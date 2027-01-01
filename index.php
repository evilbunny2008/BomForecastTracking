<?php
	$cfg = require(__DIR__ . "/config.php");
	require_once(__DIR__ . "/locations.php");
	$locations = locations($cfg);
	$key = (isset($_GET["loc"]) && is_string($_GET["loc"]) && isset($locations[$_GET["loc"]])) ? $_GET["loc"] : (string)array_key_first($locations);
	$loc = $locations[$key];
	date_default_timezone_set($loc["timezone"]);

	$ranges = array(30 => "30 days", 90 => "90 days", 365 => "1 year", 0 => "All");
	$days = isset($_GET["days"]) ? (int)$_GET["days"] : 30;
	if(!isset($ranges[$days]))
		$days = 30;

	// Lead time: how many days before the day the forecast was issued. 0 comes from
	// daily_forecast, 1-6 from forecast_lead (BOM gives UV out to about 4 days).
	$leads = array(0 => "Same day", 1 => "1 day before", 2 => "2 days before", 3 => "3 days before",
		4 => "4 days before", 5 => "5 days before", 6 => "6 days before");
	$lead = isset($_GET["lead"]) ? (int)$_GET["lead"] : 0;
	if(!isset($leads[$lead]))
		$lead = 0;

	function numRow($r)
	{
		foreach(array("forecast_min", "forecast_max", "forecast_uv", "actual_min", "actual_max", "actual_uv",
				"forecast_rain_chance", "forecast_rain_75", "forecast_rain_50", "forecast_rain_25", "forecast_rain_10",
				"forecast_rain_10mm_chance", "forecast_rain_25mm_chance", "actual_rain") as $k)
			if(array_key_exists($k, $r))
				$r[$k] = ($r[$k] === null) ? null : (float)$r[$k];
		if(array_key_exists("actual_count", $r))
			$r["actual_count"] = ($r["actual_count"] === null) ? null : (int)$r["actual_count"];
		return $r;
	}

	$rows = array();
	$leadRows = array();	// lead => rows, for the accuracy-by-lead table
	$leadSince = null;	// first day longer-range forecasts were logged
	$error = "";
	try
	{
		mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
		$db = new mysqli($cfg["db"]["host"], $cfg["db"]["user"], $cfg["db"]["pass"], $cfg["db"]["name"]);
		// The key is one from config.php, never the visitor's text. Dates are the location's own.
		$here = "'" . $db->real_escape_string($key) . "'";
		$today = "'" . date("Y-m-d") . "'";
		$range = " AND d.location = " . $here . " AND d.forecast_date <= " . $today;
		if($days > 0)
			$range .= " AND d.forecast_date > " . $today . " - INTERVAL " . $days . " DAY";
		$actuals = "d.actual_min, d.actual_min_time, d.actual_max, d.actual_max_time, d.actual_count,
				d.actual_uv, d.actual_uv_time, d.actual_rain";
		$rain = "forecast_rain_chance, forecast_rain_75, forecast_rain_50, forecast_rain_25, forecast_rain_10,
				forecast_rain_10mm_chance, forecast_rain_25mm_chance";
		$rainOf = function($t) use ($rain) { return $t . "." . str_replace(", ", ", " . $t . ".", preg_replace("/\s+/", " ", $rain)); };

		if($lead == 0)
			$sql = "SELECT d.forecast_date, d.forecast_min, d.forecast_max, d.forecast_uv, d.uv_protect_start, d.uv_protect_end,
					" . $rainOf("d") . ", d.description, d.forecast_logged_at, " . $actuals . "
				FROM daily_forecast d WHERE 1" . $range;
		else
			$sql = "SELECT l.forecast_date, l.forecast_min, l.forecast_max, l.forecast_uv, NULL AS uv_protect_start,
					NULL AS uv_protect_end, " . $rainOf("l") . ", l.description, l.logged_at AS forecast_logged_at, " . $actuals . "
				FROM forecast_lead l
				LEFT JOIN daily_forecast d ON d.location = l.location AND d.forecast_date = l.forecast_date
				WHERE l.lead_days = " . $lead . str_replace(array("d.location", "d.forecast_date"), array("l.location", "l.forecast_date"), $range);
		$res = $db->query($sql . " ORDER BY forecast_date");
		while($r = $res->fetch_assoc())
			$rows[] = numRow($r);

		// Every lead time over the same range, only days with actuals.
		$res = $db->query("SELECT 0 AS lead_days, d.forecast_min, d.forecast_max, d.forecast_uv, " . $rainOf("d") . ",
					d.actual_min, d.actual_max, d.actual_uv, d.actual_rain
				FROM daily_forecast d WHERE d.actual_logged_at IS NOT NULL" . $range . "
			UNION ALL
			SELECT l.lead_days, l.forecast_min, l.forecast_max, l.forecast_uv, " . $rainOf("l") . ",
					d.actual_min, d.actual_max, d.actual_uv, d.actual_rain
				FROM forecast_lead l JOIN daily_forecast d ON d.location = l.location AND d.forecast_date = l.forecast_date
				WHERE d.actual_logged_at IS NOT NULL" . $range);
		while($r = $res->fetch_assoc())
			$leadRows[(int)$r["lead_days"]][] = numRow($r);

		$leadSince = $db->query("SELECT DATE(MIN(logged_at)) FROM forecast_lead WHERE location = " . $here)->fetch_row()[0];
	}
	catch(mysqli_sql_exception $e)
	{
		$error = "Database error: " . $e->getMessage();
	}

	// Error stats over days that have both a forecast and an actual value.
	function errStats($rows, $f, $a)
	{
		$n = 0; $abs = 0; $bias = 0; $within = 0;
		foreach($rows as $r)
		{
			if($r[$f] === null || $r[$a] === null)
				continue;
			$d = $r[$f] - $r[$a];
			$n++;
			$abs += abs($d);
			$bias += $d;
			if(abs($d) <= 2)
				$within++;
		}
		if($n == 0)
			return null;
		return array("n" => $n, "mae" => $abs / $n, "bias" => $bias / $n, "within" => 100 * $within / $n);
	}

	// Rain: a rain day is 0.2mm or more (one bucket tip, and BOM's "any rain"). A forecast chance
	// of 50% or more counts as calling rain. The amount compared is BOM's 50% figure (the median).
	function rainStats($rows)
	{
		$n = 0; $rained = 0; $chance = 0; $right = 0; $abs = 0; $bias = 0;
		foreach($rows as $r)
		{
			if($r["forecast_rain_chance"] === null || $r["actual_rain"] === null)
				continue;
			$wet = $r["actual_rain"] >= 0.2;
			$n++;
			$rained += $wet ? 1 : 0;
			$chance += $r["forecast_rain_chance"];
			$right += (($r["forecast_rain_chance"] >= 50) == $wet) ? 1 : 0;
			$d = ($r["forecast_rain_50"] ?? 0) - $r["actual_rain"];
			$abs += abs($d);
			$bias += $d;
		}
		if($n == 0)
			return null;
		return array("n" => $n, "rained" => 100 * $rained / $n, "chance" => $chance / $n,
			"right" => 100 * $right / $n, "mae" => $abs / $n, "bias" => $bias / $n);
	}

	$maxStats = errStats($rows, "forecast_max", "actual_max");
	$rainStats = rainStats($rows);
	$minStats = errStats($rows, "forecast_min", "actual_min");
	$uvStats = errStats($rows, "forecast_uv", "actual_uv");

	$byLead = array();
	foreach($leads as $l => $label)
		if(isset($leadRows[$l]))
			$byLead[$l] = array(
				"Max" => errStats($leadRows[$l], "forecast_max", "actual_max"),
				"Min" => errStats($leadRows[$l], "forecast_min", "actual_min"),
				"UV" => errStats($leadRows[$l], "forecast_uv", "actual_uv"),
				"Rain" => rainStats($leadRows[$l]),
			);

	// Query string for links, keeping the other filters. The first location is the default, so it isn't named.
	function qs($days, $lead, $to = null)
	{
		global $key, $locations;
		$to = (string)($to ?? $key);
		return "?days=" . $days . ($lead ? "&amp;lead=" . $lead : "")
			. ($to !== (string)array_key_first($locations) ? "&amp;loc=" . rawurlencode($to) : "");
	}

	// Tile groups: name => stats, unit, words for a positive / negative bias.
	$tileGroups = array(
		"Max" => array($maxStats, "&deg;C", "forecast runs warm", "forecast runs cool"),
		"Min" => array($minStats, "&deg;C", "forecast runs warm", "forecast runs cool"),
		"UV" => array($uvStats, "", "forecast runs high", "forecast runs low"),
	);

	function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, "UTF-8"); }
	function t($v) { return ($v === null) ? "&ndash;" : number_format($v, 1) . "&deg;"; }
	function uv($v) { return ($v === null) ? "&ndash;" : number_format($v, 1); }
	function signed($v, $unit = "&deg;") { $v = round($v, 1); return ($v > 0 ? "+" : ($v < 0 ? "&minus;" : "")) . number_format(abs($v), 1) . $unit; }
	function diffCell($f, $a, $unit = "&deg;")
	{
		if($f === null || $a === null)
			return "<td class=\"num muted\">&ndash;</td>";
		return "<td class=\"num\">" . signed(round($f - $a, 1), $unit) . "</td>";
	}
	function mm($v) { return ($v === null) ? "&ndash;" : number_format($v, 1) . "mm"; }
	// Forecast rain as BOM shows it: the 50%-25% range and the chance, e.g. "5–13mm 88%".
	function rainText($r)
	{
		if($r["forecast_rain_chance"] === null)
			return '<span class="muted">&ndash;</span>';
		$lo = round($r["forecast_rain_50"] ?? 0); $hi = round($r["forecast_rain_25"] ?? 0);
		$amt = $hi > 0 ? ($lo != $hi ? $lo . "&ndash;" . $hi . "mm" : $hi . "mm") : "";
		return trim($amt . " " . round($r["forecast_rain_chance"]) . "%");
	}
	function rainTitle($r)
	{
		if($r["forecast_rain_chance"] === null)
			return "";
		$out = array();
		foreach(array(75, 50, 25, 10) as $p)
			if($r["forecast_rain_" . $p] !== null && $r["forecast_rain_" . $p] > 0)
				$out[] = $p . "% chance of " . number_format($r["forecast_rain_" . $p], 1) . "mm+";
		if($r["forecast_rain_10mm_chance"] !== null)
			$out[] = round($r["forecast_rain_10mm_chance"]) . "% chance of 10mm+";
		if($r["forecast_rain_25mm_chance"] !== null)
			$out[] = round($r["forecast_rain_25mm_chance"]) . "% chance of 25mm+";
		return implode("; ", $out);
	}
	function hm($t) { return $t ? date("g:ia", strtotime($t)) : ""; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Forecast vs actual<?= count($locations) > 1 ? " - " . h($loc["name"]) : "" ?></title>
<link rel="icon" href="favicon.svg" type="image/svg+xml">
<style>
	.viz-root {
		color-scheme: light;
		--surface-1: #ffffff;
		--surface-2: #f6f6f6;
		--grid: #e6e6e6;
		--text-primary: #191919;
		--text-secondary: #666666;
		--series-actual: #257de0;
		--series-forecast: #f47230;
	}
	@media (prefers-color-scheme: dark) {
		.viz-root {
			color-scheme: dark;
			--surface-1: #191919;
			--surface-2: #222222;
			--grid: #333333;
			--text-primary: #efefef;
			--text-secondary: #9c9c9c;
			--series-actual: #338ced;
			--series-forecast: #e76624;
		}
	}
	* { box-sizing: border-box; }
	body { margin: 0; }
	.viz-root {
		min-height: 100vh; padding: 24px; background: var(--surface-1); color: var(--text-primary);
		font: 14px/1.4 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
		max-width: 1100px; margin: 0 auto;
	}
	h1 { font-size: 20px; font-weight: 600; margin: 0 0 4px; }
	h2 { font-size: 15px; font-weight: 600; margin: 0 0 8px; }
	.sub, .muted { color: var(--text-secondary); }
	.sub { margin: 0 0 20px; }
	.filters { display: flex; gap: 4px; margin-bottom: 20px; flex-wrap: wrap; align-items: center; }
	.filters + .filters { margin-top: -12px; }
	.filters .flabel { color: var(--text-secondary); margin-right: 6px; min-width: 110px; }
	.filters a {
		padding: 5px 12px; border-radius: 6px; text-decoration: none; color: var(--text-secondary);
		background: var(--surface-2);
	}
	.filters a.on { color: var(--text-primary); font-weight: 600; outline: 1px solid var(--text-secondary); }
	.tiles { display: grid; grid-template-columns: repeat(3, 1fr); gap: 12px; margin-bottom: 28px; }
	@media (max-width: 560px) { .tiles { grid-template-columns: 1fr 1fr; } }
	.tile { background: var(--surface-2); border-radius: 8px; padding: 12px 14px; }
	.tile .label { color: var(--text-secondary); font-size: 13px; }
	.tile .value { font-size: 24px; font-weight: 600; margin: 2px 0; }
	.tile .note { color: var(--text-secondary); font-size: 12px; }
	.charts { display: grid; grid-template-columns: repeat(auto-fit, minmax(420px, 1fr)); gap: 24px; margin-bottom: 28px; }
	.chart { position: relative; }
	.chart svg { display: block; width: 100%; height: 260px; overflow: visible; }
	.legend { display: flex; gap: 16px; color: var(--text-secondary); font-size: 13px; margin-bottom: 6px; }
	.legend span::before {
		content: ""; display: inline-block; width: 14px; height: 2px; vertical-align: middle; margin-right: 6px;
		background: var(--c);
	}
	.legend span.bar::before { height: 10px; width: 10px; border-radius: 2px; }
	.tip {
		position: absolute; pointer-events: none; background: var(--surface-1); color: var(--text-primary);
		border: 1px solid var(--grid); border-radius: 6px; padding: 6px 9px; font-size: 12px;
		box-shadow: 0 2px 8px rgba(0,0,0,.15); white-space: nowrap; display: none; z-index: 2;
	}
	.tip i { display: inline-block; width: 8px; height: 8px; border-radius: 50%; margin-right: 5px; background: var(--c); }
	.empty { padding: 40px; text-align: center; color: var(--text-secondary); background: var(--surface-2); border-radius: 8px; }
	.error { padding: 12px; border-radius: 8px; background: var(--surface-2); margin-bottom: 20px; }
	table { width: 100%; border-collapse: collapse; font-size: 13px; }
	th, td { padding: 6px 8px; border-bottom: 1px solid var(--grid); text-align: left; }
	th { color: var(--text-secondary); font-weight: 500; }
	.num { text-align: right; font-variant-numeric: tabular-nums; }
	.table-wrap { overflow-x: auto; }
	.bylead { margin-bottom: 28px; }
	.bylead tr.on td { font-weight: 600; }
	.bylead td a { color: inherit; }
	details summary { cursor: pointer; font-weight: 600; margin-bottom: 8px; }
	.axis text { fill: var(--text-secondary); font-size: 11px; }
	.axis line { stroke: var(--grid); }
</style>
</head>
<body>
<div class="viz-root">
	<h1>Forecast vs actual<?= count($locations) > 1 ? " &middot; " . h($loc["name"]) : "" ?></h1>
	<p class="sub">BOM forecast (latest logged by early morning<?= $lead ? ", " . h(strtolower($leads[$lead])) . " the day" : "" ?>) compared with <?= array("bom" => "readings from BOM's own station there", "wu" => "a private weather station's readings from Weather Underground")[$loc["source"]] ?? "weewx readings" ?><?= $loc["bom_rain_gauge"] != "" ? ", with the rain from a BOM gauge" : "" ?>. Differences are forecast minus actual, so a positive number means the forecast was too warm (or UV too high).
		BOM's UV figure is the clear-sky maximum, so cloud will pull the actual reading below it.
		Rain is midnight to midnight; a rain day is 0.2mm or more.<?php if($loc["source"] == "bom"): ?>

		The station's maximum covers 6am to 9pm and its minimum 6pm the evening before to 9am. It gives no UV.<?php endif; ?></p>

<?php if(count($locations) > 1): ?>
	<div class="filters">
		<span class="flabel">Location</span>
<?php foreach($locations as $k => $l): ?>
		<a href="<?= qs($days, $lead, $k) ?>"<?= (string)$k === $key ? ' class="on"' : '' ?>><?= h($l["name"]) ?></a>
<?php endforeach; ?>
	</div>
<?php endif; ?>
	<div class="filters">
		<span class="flabel">Period</span>
<?php foreach($ranges as $d => $label): ?>
		<a href="<?= qs($d, $lead) ?>"<?= $d == $days ? ' class="on"' : '' ?>><?= h($label) ?></a>
<?php endforeach; ?>
	</div>
	<div class="filters">
		<span class="flabel">Forecast made</span>
<?php foreach($leads as $l => $label): ?>
		<a href="<?= qs($days, $l) ?>"<?= $l == $lead ? ' class="on"' : '' ?>><?= h($label) ?></a>
<?php endforeach; ?>
	</div>

<?php if($error != ""): ?>
	<div class="error"><?= h($error) ?></div>
<?php endif; ?>

<?php if(!$maxStats && !$minStats && !$uvStats && !$rainStats): ?>
	<div class="empty">
<?php if($loc["source"] == ""): ?>
		There is no weather station set for <?= h($loc["name"]) ?>, so its forecasts are logged but not compared.</div>
<?php else: ?>
		No days with both a forecast and an actual reading yet<?= $days ? " in the last " . h($ranges[$days]) : "" ?>.
<?php if($lead == 0): ?>
		<br>The first comparison appears the morning after the first 6am forecast is logged.
<?php else: $start = $leadSince ? strtotime($leadSince) : strtotime("tomorrow"); ?>
		<br>Forecasts made days ahead are logged from <?= h(date("j M Y", $start)) ?>, so the first
		<?= h(strtolower($leads[$lead])) ?> comparison appears on <?= h(date("j M Y", strtotime("+" . ($lead + 1) . " days", $start))) ?>.
<?php endif; ?></div>
<?php endif; ?>
<?php else: ?>
	<div class="tiles">
<?php foreach($tileGroups as $name => list($s, $unit, $warm, $cool)): if(!$s) continue; ?>
		<div class="tile">
			<div class="label"><?= $name ?> &middot; average miss</div>
			<div class="value"><?= number_format($s["mae"], 1) ?><?= $unit ?></div>
			<div class="note">over <?= $s["n"] ?> day<?= $s["n"] == 1 ? "" : "s" ?></div>
		</div>
		<div class="tile">
			<div class="label"><?= $name ?> &middot; bias</div>
			<div class="value"><?= signed($s["bias"], $unit) ?></div>
			<div class="note"><?= abs($s["bias"]) < 0.05 ? "no lean" : ($s["bias"] > 0 ? $warm : $cool) ?></div>
		</div>
		<div class="tile">
			<div class="label"><?= $name ?> &middot; within 2<?= $unit ?></div>
			<div class="value"><?= round($s["within"]) ?>%</div>
			<div class="note">of days</div>
		</div>
<?php endforeach; ?>
<?php if($rainStats): $rs = $rainStats; ?>
		<div class="tile">
			<div class="label">Rain &middot; rained on</div>
			<div class="value"><?= round($rs["rained"]) ?>%</div>
			<div class="note">of <?= $rs["n"] ?> day<?= $rs["n"] == 1 ? "" : "s" ?>; forecast chance averaged <?= round($rs["chance"]) ?>%</div>
		</div>
		<div class="tile">
			<div class="label">Rain &middot; right call</div>
			<div class="value"><?= round($rs["right"]) ?>%</div>
			<div class="note">rain or not, calling 50%+ chance as rain</div>
		</div>
		<div class="tile">
			<div class="label">Rain &middot; average miss</div>
			<div class="value"><?= number_format($rs["mae"], 1) ?>mm</div>
			<div class="note"><?= abs($rs["bias"]) < 0.05 ? "no lean" : signed($rs["bias"], "mm") . ", forecast runs " . ($rs["bias"] > 0 ? "wet" : "dry") ?> (50% amount)</div>
		</div>
<?php endif; ?>
	</div>
<?php endif; ?>

<?php if(count($byLead) > 1 || (count($byLead) == 1 && !isset($byLead[0]))): ?>
	<div class="bylead">
		<h2>Accuracy by how far ahead the forecast was made</h2>
		<p class="muted" style="margin: 0 0 8px">Average miss, with bias in brackets; rain call is the share of days where rain or no rain was called right. Lead times can cover different days until each has a full period of data.</p>
		<div class="table-wrap"><table>
			<thead><tr><th>Forecast made</th>
				<th class="num">Max</th><th class="num">Min</th><th class="num">UV</th>
				<th class="num">Rain call</th><th class="num">Rain amount</th><th class="num">Days</th></tr></thead>
			<tbody>
<?php foreach($byLead as $l => $st): $n = max(array_map(function($x) { return $x ? $x["n"] : 0; }, $st)); ?>
				<tr<?= $l == $lead ? ' class="on"' : '' ?>>
					<td><a href="<?= qs($days, $l) ?>"><?= h($leads[$l]) ?></a></td>
<?php foreach(array("Max" => "&deg;", "Min" => "&deg;", "UV" => "") as $k => $unit): $x = $st[$k]; ?>
					<td class="num"><?= $x ? number_format($x["mae"], 1) . $unit . ' <span class="muted">(' . signed($x["bias"], $unit) . ')</span>' : '<span class="muted">&ndash;</span>' ?></td>
<?php endforeach; $x = $st["Rain"]; ?>
					<td class="num"><?= $x ? round($x["right"]) . "%" : '<span class="muted">&ndash;</span>' ?></td>
					<td class="num"><?= $x ? number_format($x["mae"], 1) . 'mm <span class="muted">(' . signed($x["bias"], "mm") . ')</span>' : '<span class="muted">&ndash;</span>' ?></td>
					<td class="num"><?= $n ?></td>
				</tr>
<?php endforeach; ?>
			</tbody>
		</table></div>
	</div>
<?php endif; ?>

<?php if(count($rows)): ?>
	<div class="charts">
		<div class="chart" id="chart-max">
			<h2>Daily maximum</h2>
			<div class="legend"><span style="--c: var(--series-actual)">Actual</span><span style="--c: var(--series-forecast)">Forecast</span></div>
			<svg role="img" aria-label="Daily maximum: forecast and actual"></svg>
			<div class="tip"></div>
		</div>
		<div class="chart" id="chart-min">
			<h2>Daily minimum</h2>
			<div class="legend"><span style="--c: var(--series-actual)">Actual</span><span style="--c: var(--series-forecast)">Forecast</span></div>
			<svg role="img" aria-label="Daily minimum: forecast and actual"></svg>
			<div class="tip"></div>
		</div>
		<div class="chart" id="chart-uv">
			<h2>Daily maximum UV index</h2>
			<div class="legend"><span style="--c: var(--series-actual)">Actual</span><span style="--c: var(--series-forecast)">Forecast (clear sky)</span></div>
			<svg role="img" aria-label="Daily maximum UV index: forecast and actual"></svg>
			<div class="tip"></div>
		</div>
		<div class="chart" id="chart-rain">
			<h2>Daily rain</h2>
			<div class="legend"><span class="bar" style="--c: var(--series-actual)">Actual</span><span style="--c: var(--series-forecast)">Forecast (50% amount, bar to 75&ndash;25% range)</span></div>
			<svg role="img" aria-label="Daily rain: forecast and actual"></svg>
			<div class="tip"></div>
		</div>
	</div>

	<details open>
		<summary>Daily figures</summary>
		<div class="table-wrap"><table>
			<thead><tr>
				<th>Date</th><th>Forecast</th>
				<th class="num">Fcst max</th><th class="num">Actual max</th><th class="num">Diff</th>
				<th class="num">Fcst min</th><th class="num">Actual min</th><th class="num">Diff</th>
				<th class="num">Fcst UV</th><th class="num">Actual UV</th><th class="num">Diff</th>
				<th class="num">Fcst rain</th><th class="num">Actual rain</th>
				<th class="num">Readings</th>
			</tr></thead>
			<tbody>
<?php foreach(array_reverse($rows) as $r): ?>
				<tr>
					<td><?= h(date("D j M Y", strtotime($r["forecast_date"]))) ?></td>
					<td><?= $r["description"] !== null ? h($r["description"]) : '<span class="muted">&ndash;</span>' ?></td>
					<td class="num"><?= t($r["forecast_max"]) ?></td>
					<td class="num" title="<?= h(hm($r["actual_max_time"])) ?>"><?= t($r["actual_max"]) ?></td>
					<?= diffCell($r["forecast_max"], $r["actual_max"]) ?>
					<td class="num"><?= t($r["forecast_min"]) ?></td>
					<td class="num" title="<?= h(hm($r["actual_min_time"])) ?>"><?= t($r["actual_min"]) ?></td>
					<?= diffCell($r["forecast_min"], $r["actual_min"]) ?>
					<td class="num" title="<?= $r["uv_protect_start"] ? h("Sun protection " . hm($r["uv_protect_start"]) . "–" . hm($r["uv_protect_end"])) : "" ?>"><?= uv($r["forecast_uv"]) ?></td>
					<td class="num" title="<?= h(hm($r["actual_uv_time"])) ?>"><?= uv($r["actual_uv"]) ?></td>
					<?= diffCell($r["forecast_uv"], $r["actual_uv"], "") ?>
					<td class="num" title="<?= h(rainTitle($r)) ?>"><?= rainText($r) ?></td>
					<td class="num"><?= mm($r["actual_rain"]) ?></td>
					<td class="num<?= ($r["actual_count"] !== null && $r["actual_count"] < 288) ? "" : " muted" ?>"><?= $r["actual_count"] === null ? "&ndash;" : $r["actual_count"] ?></td>
				</tr>
<?php endforeach; ?>
			</tbody>
		</table></div>
	</details>
<?php endif; ?>
</div>

<script>
const rows = <?= json_encode($rows) ?>;
const NS = "http://www.w3.org/2000/svg";

function el(tag, attrs, parent) {
	const e = document.createElementNS(NS, tag);
	for (const k in attrs) e.setAttribute(k, attrs[k]);
	if (parent) parent.appendChild(e);
	return e;
}

function fmtDate(s, long) {
	const d = new Date(s + "T00:00:00");
	return d.toLocaleDateString("en-AU", long ? { weekday: "short", day: "numeric", month: "short" } : { day: "numeric", month: "short" });
}

// opts: step = gridline spacing, unit = suffix on values, zero = axis starts at 0
function draw(box, fKey, aKey, opts) {
	const step0 = opts.step, unit = opts.unit;
	const svg = box.querySelector("svg"), tip = box.querySelector(".tip");
	svg.innerHTML = "";
	const W = svg.clientWidth, H = svg.clientHeight;
	const m = { l: 34, r: 12, t: 10, b: 24 };
	const pw = W - m.l - m.r, ph = H - m.t - m.b;
	const n = rows.length;

	const vals = rows.flatMap(r => [r[fKey], r[aKey]]).filter(v => v !== null);
	if (!vals.length) {
		el("text", { x: W / 2, y: H / 2, "text-anchor": "middle", fill: "var(--text-secondary)" }, svg).textContent = "No data yet";
		return;
	}
	let lo = opts.zero ? 0 : Math.floor(Math.min(...vals) / step0) * step0;
	let hi = Math.ceil(Math.max(...vals) / step0) * step0;
	if (hi - lo < 2 * step0) { hi = lo + 2 * step0; }
	const x = i => m.l + (n === 1 ? pw / 2 : i * pw / (n - 1));
	const y = v => m.t + ph - (v - lo) / (hi - lo) * ph;

	const axis = el("g", { class: "axis" }, svg);
	for (let v = lo; v <= hi; v += step0) {
		el("line", { x1: m.l, x2: W - m.r, y1: y(v), y2: y(v) }, axis);
		el("text", { x: m.l - 6, y: y(v) + 4, "text-anchor": "end" }, axis).textContent = v + unit;
	}
	const ticks = Math.max(1, Math.floor(pw / 70));
	const step = Math.max(1, Math.ceil(n / ticks));
	for (let i = 0; i < n; i += step)
		el("text", { x: x(i), y: H - 6, "text-anchor": "middle" }, axis).textContent = fmtDate(rows[i].forecast_date);

	const series = [
		{ key: aKey, color: "var(--series-actual)", name: "Actual" },
		{ key: fKey, color: "var(--series-forecast)", name: "Forecast" },
	];
	const showDots = n <= 60;
	for (const s of series) {
		// Break the line where a value is missing.
		let d = "", pen = false;
		rows.forEach((r, i) => {
			if (r[s.key] === null) { pen = false; return; }
			d += (pen ? "L" : "M") + x(i).toFixed(1) + "," + y(r[s.key]).toFixed(1);
			pen = true;
		});
		el("path", { d, fill: "none", stroke: s.color, "stroke-width": 2, "stroke-linejoin": "round", "stroke-linecap": "round" }, svg);
		if (showDots || n === 1)
			rows.forEach((r, i) => {
				if (r[s.key] !== null)
					el("circle", { cx: x(i), cy: y(r[s.key]), r: 4, fill: s.color, stroke: "var(--surface-1)", "stroke-width": 2 }, svg);
			});
	}

	const cross = el("line", { y1: m.t, y2: m.t + ph, stroke: "var(--text-secondary)", "stroke-width": 1, visibility: "hidden" }, svg);
	const hit = el("rect", { x: m.l - 10, y: 0, width: pw + 20, height: H, fill: "transparent" }, svg);
	const fmt = v => v === null ? "–" : v.toFixed(1) + unit;
	function move(ev) {
		const rect = svg.getBoundingClientRect();
		const px = ev.clientX - rect.left;
		const i = n === 1 ? 0 : Math.max(0, Math.min(n - 1, Math.round((px - m.l) / pw * (n - 1))));
		const r = rows[i];
		cross.setAttribute("x1", x(i)); cross.setAttribute("x2", x(i)); cross.setAttribute("visibility", "visible");
		const diff = (r[fKey] !== null && r[aKey] !== null) ? (r[fKey] - r[aKey]) : null;
		tip.innerHTML = "<b>" + fmtDate(r.forecast_date, true) + "</b><br>" +
			series.map(s => '<i style="--c:' + s.color + '"></i>' + s.name + " " + fmt(r[s.key])).join("<br>") +
			(diff === null ? "" : "<br>Diff " + (diff > 0 ? "+" : diff < 0 ? "−" : "") + Math.abs(diff).toFixed(1) + unit);
		tip.style.display = "block";
		const tx = svg.offsetLeft + x(i) + 12;
		tip.style.left = (tx + tip.offsetWidth > box.clientWidth ? tx - tip.offsetWidth - 24 : tx) + "px";
		tip.style.top = (svg.offsetTop + m.t) + "px";
	}
	hit.addEventListener("pointermove", move);
	hit.addEventListener("pointerleave", () => { tip.style.display = "none"; cross.setAttribute("visibility", "hidden"); });
}

// Rain: actual as bars, forecast as a dot at the 50% amount with a line from the 75% to the 25% amount.
function drawRain(box) {
	const svg = box.querySelector("svg"), tip = box.querySelector(".tip");
	svg.innerHTML = "";
	const W = svg.clientWidth, H = svg.clientHeight;
	const m = { l: 34, r: 12, t: 10, b: 24 };
	const pw = W - m.l - m.r, ph = H - m.t - m.b;
	const n = rows.length;
	const has = r => r.forecast_rain_chance !== null;
	if (!rows.some(r => has(r) || r.actual_rain !== null)) {
		el("text", { x: W / 2, y: H / 2, "text-anchor": "middle", fill: "var(--text-secondary)" }, svg).textContent = "No data yet";
		return;
	}
	const top = Math.max(1, ...rows.map(r => Math.max(r.actual_rain ?? 0, has(r) ? (r.forecast_rain_25 ?? 0) : 0)));
	const st = top <= 4 ? 1 : top <= 10 ? 2 : top <= 25 ? 5 : top <= 50 ? 10 : 20;
	const hi = Math.max(2 * st, Math.ceil(top / st) * st);
	const slot = pw / n;
	const x = i => m.l + (i + 0.5) * slot;
	const y = v => m.t + ph - v / hi * ph;

	const axis = el("g", { class: "axis" }, svg);
	for (let v = 0; v <= hi; v += st) {
		el("line", { x1: m.l, x2: W - m.r, y1: y(v), y2: y(v) }, axis);
		el("text", { x: m.l - 6, y: y(v) + 4, "text-anchor": "end" }, axis).textContent = v;
	}
	const ticks = Math.max(1, Math.floor(pw / 70));
	const step = Math.max(1, Math.ceil(n / ticks));
	for (let i = 0; i < n; i += step)
		el("text", { x: x(i), y: H - 6, "text-anchor": "middle" }, axis).textContent = fmtDate(rows[i].forecast_date);

	const bw = Math.max(1, Math.min(24, slot * 0.6));
	rows.forEach((r, i) => {
		if (r.actual_rain !== null && r.actual_rain > 0)
			el("rect", { x: x(i) - bw / 2, y: y(r.actual_rain), width: bw, height: y(0) - y(r.actual_rain), rx: Math.min(2, bw / 4),
				fill: "var(--series-actual)" }, svg);
		if (has(r)) {
			const lo = r.forecast_rain_75 ?? 0, hi25 = r.forecast_rain_25 ?? 0, mid = r.forecast_rain_50 ?? 0;
			if (hi25 > lo)
				el("line", { x1: x(i), x2: x(i), y1: y(lo), y2: y(hi25), stroke: "var(--series-forecast)", "stroke-width": 2, "stroke-linecap": "round" }, svg);
			el("circle", { cx: x(i), cy: y(mid), r: n <= 60 ? 4 : 2.5, fill: "var(--series-forecast)", stroke: "var(--surface-1)", "stroke-width": n <= 60 ? 2 : 1 }, svg);
		}
	});

	const cross = el("line", { y1: m.t, y2: m.t + ph, stroke: "var(--text-secondary)", "stroke-width": 1, visibility: "hidden" }, svg);
	const hit = el("rect", { x: m.l, y: 0, width: pw, height: H, fill: "transparent" }, svg);
	const f1 = v => v === null || v === undefined ? "–" : v.toFixed(1) + "mm";
	hit.addEventListener("pointermove", ev => {
		const rect = svg.getBoundingClientRect();
		const i = Math.max(0, Math.min(n - 1, Math.floor((ev.clientX - rect.left - m.l) / slot)));
		const r = rows[i];
		cross.setAttribute("x1", x(i)); cross.setAttribute("x2", x(i)); cross.setAttribute("visibility", "visible");
		tip.innerHTML = "<b>" + fmtDate(r.forecast_date, true) + "</b><br>" +
			'<i style="--c:var(--series-actual)"></i>Actual ' + f1(r.actual_rain) + "<br>" +
			'<i style="--c:var(--series-forecast)"></i>Forecast ' + (has(r)
				? r.forecast_rain_chance + "% chance; " + f1(r.forecast_rain_50) + " (range " + f1(r.forecast_rain_75) + "–" + f1(r.forecast_rain_25) + ")"
				: "–");
		tip.style.display = "block";
		const tx = svg.offsetLeft + x(i) + 12;
		tip.style.left = (tx + tip.offsetWidth > box.clientWidth ? tx - tip.offsetWidth - 24 : tx) + "px";
		tip.style.top = (svg.offsetTop + m.t) + "px";
	});
	hit.addEventListener("pointerleave", () => { tip.style.display = "none"; cross.setAttribute("visibility", "hidden"); });
}

function drawAll() {
	const charts = [
		["chart-max", "forecast_max", "actual_max", { step: 5, unit: "°" }],
		["chart-min", "forecast_min", "actual_min", { step: 5, unit: "°" }],
		["chart-uv", "forecast_uv", "actual_uv", { step: 3, unit: "", zero: true }],
	];
	for (const [id, f, a, opts] of charts) {
		const box = document.getElementById(id);
		if (box) draw(box, f, a, opts);
	}
	const rain = document.getElementById("chart-rain");
	if (rain) drawRain(rain);
}
drawAll();
let rt;
window.addEventListener("resize", () => { clearTimeout(rt); rt = setTimeout(drawAll, 100); });
</script>
</body>
</html>
