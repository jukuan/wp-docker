-- config/db/init/04-custom-functions.sql
DELIMITER $$
CREATE FUNCTION get_site_url() RETURNS VARCHAR(255)
    DETERMINISTIC
BEGIN
    DECLARE site_url VARCHAR(255);
SELECT option_value INTO site_url FROM wp_options WHERE option_name = 'siteurl' LIMIT 1;
RETURN site_url;
END$$
DELIMITER ;