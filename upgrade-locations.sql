-- For a database made before there were several locations. Run once, as an account that can ALTER the tables:
--   mariadb -u root -p bom < upgrade-locations.sql
-- What is there already becomes the location 'home'.

ALTER TABLE `daily_forecast`
  ADD COLUMN `location` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'home' COMMENT 'key in config.php' FIRST,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (`location`,`forecast_date`);

ALTER TABLE `forecast_lead`
  ADD COLUMN `location` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'home' COMMENT 'key in config.php' FIRST,
  DROP PRIMARY KEY,
  ADD PRIMARY KEY (`location`,`forecast_date`,`lead_days`);
