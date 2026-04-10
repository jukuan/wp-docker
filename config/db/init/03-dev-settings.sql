-- config/db/init/03-dev-settings.sql
-- Development-specific settings
UPDATE wp_options SET option_value = 'http://localhost:8000' WHERE option_name = 'siteurl';
UPDATE wp_options SET option_value = 'http://localhost:8000' WHERE option_name = 'home';

-- Create development user (if needed)
CREATE USER 'devuser'@'%' IDENTIFIED BY 'devpass';
GRANT ALL PRIVILEGES ON wordpress.* TO 'devuser'@'%';
FLUSH PRIVILEGES;