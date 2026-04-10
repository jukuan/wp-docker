-- These will be applied after WordPress creates its tables
-- Note: This will only work if WordPress has already created the tables
-- Better to let WordPress handle this, but here for reference

-- Set timezone
SET GLOBAL time_zone = '+00:00';

-- Insert demo data after structure
INSERT INTO `wp_options`
    (`option_name`, `option_value`, `autoload`)
VALUES
     ('siteurl', 'http://localhost:9050', 'yes'),
     ('home', 'http://localhost:9050', 'yes'),
     ('blogname', 'My WordPress Site', 'yes'),
     ('blogdescription', 'Just another WordPress site', 'yes'),
     ('admin_email', 'admin@example.com', 'yes');

-- Add sample posts, pages, etc.
