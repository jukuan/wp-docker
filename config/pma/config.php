<?php
/**
 * phpMyAdmin Custom Configuration
 * This file is loaded after the main config.inc.php
 */

// Force display of server selection
$cfg['DisplayServersList'] = true;

// Server connection settings (overrides environment)
$cfg['Servers'][1]['host'] = 'db';
$cfg['Servers'][1]['port'] = '3306';
$cfg['Servers'][1]['compress'] = false;
$cfg['Servers'][1]['AllowNoPassword'] = false;
$cfg['Servers'][1]['connect_type'] = 'tcp';
$cfg['Servers'][1]['auth_type'] = 'cookie';

// Disable SSL for local development (if needed)
$cfg['Servers'][1]['ssl'] = false;

// Set default database (optional)
$cfg['Servers'][1]['hide_db'] = '^(information_schema|performance_schema|mysql|sys)$';
$cfg['Servers'][1]['only_db'] = ''; // Leave empty to show all user databases

// Interface customization
$cfg['ThemeDefault'] = 'pmahomme';
$cfg['ThemeManager'] = true;
$cfg['NavigationWidth'] = 300;
$cfg['NavigationTreeEnableGrouping'] = true;
$cfg['FirstLevelNavigationItems'] = 100;
$cfg['MaxNavigationItems'] = 50;
$cfg['NavigationTreeDisplayItemFilterMinimum'] = 30;

// Table settings
$cfg['ShowDbComments'] = true;
$cfg['ShowFunctionFields'] = true;
$cfg['CharEditing'] = 'textarea';
$cfg['MinSizeForInputField'] = 4;
$cfg['MaxSizeForInputField'] = 60;
$cfg['InsertRows'] = 2;
$cfg['ProtectBinary'] = 'blob';
$cfg['ShowAll'] = true;
$cfg['MaxRows'] = 25;
$cfg['Order'] = 'DESC';

// Export settings
$cfg['Export']['method'] = 'quick';
$cfg['Export']['compression'] = 'gzip';
$cfg['Export']['charset'] = 'utf-8';
$cfg['Export']['remove_definer'] = true; // Remove DEFINER from exports for compatibility
$cfg['Export']['quick_export_onserver'] = false;
$cfg['Export']['quick_export_onserver_overwrite'] = false;
$cfg['Export']['remember_file_template'] = true;

// Import settings
$cfg['UploadDir'] = '';
$cfg['SaveDir'] = '';
$cfg['AllowUserDropDatabase'] = false; // Disable DROP DATABASE for safety
$cfg['ExecTimeLimit'] = 600; // 10 minutes execution time
$cfg['MemoryLimit'] = '512M'; // Memory limit for imports

// Query window settings
$cfg['QueryWindowWidth'] = 550;
$cfg['QueryWindowHeight'] = 310;
$cfg['QueryWindowDefTab'] = 'sql';
$cfg['ShowSQL'] = true;
$cfg['Confirm'] = true; // Show confirmation for DROP queries

// Advanced features
$cfg['VersionCheck'] = false; // Disable version check for privacy
$cfg['SendErrorReports'] = 'never'; // Don't send error reports
$cfg['PmaNoRelation_DisableWarning'] = true; // Disable relation warning

// Login cookie settings
$cfg['LoginCookieValidity'] = 1440; // 24 minutes (minimum recommended)
$cfg['LoginCookieStore'] = 0;
$cfg['LoginCookieRecall'] = true;

// Grid editing features
$cfg['GridEditing'] = 'double-click';
$cfg['RelationalDisplay'] = 'K';

// Database structure settings
$cfg['ActionLinksMode'] = 'both'; // Show icons and text
$cfg['RowActionType'] = 'both';
$cfg['DefaultTabServer'] = 'welcome';
$cfg['DefaultTabDatabase'] = 'structure';
$cfg['DefaultTabTable'] = 'browse';

// Enable/disable features
$cfg['AllowArbitraryServer'] = false; // Don't allow arbitrary server connections
$cfg['AllowThirdPartyFraming'] = false; // Security: prevent framing
$cfg['CaptchaLoginPrivateKey'] = ''; // Disable captcha
$cfg['CaptchaLoginPublicKey'] = '';

// Custom CSS (optional)
$cfg['CustomFooter'] = '<div style="text-align: center; padding: 10px;">phpMyAdmin for WordPress</div>';
$cfg['CustomHeader'] = '<div style="padding: 10px; background: #f0f0f0; margin-bottom: 10px; border-radius: 4px;">🔐 Secure Database Manager</div>';

// Hide some databases from listing (for cleaner interface)
$cfg['Servers'][1]['hide_db'] = '^(information_schema|performance_schema|mysql|sys|phpmyadmin)$';

// Export defaults
$cfg['Export']['format'] = 'sql';
$cfg['Export']['sql_compatibility'] = 'NONE';
$cfg['Export']['sql_disable_fk'] = true;
$cfg['Export']['sql_use_transaction'] = true;

// Limit navigation tree display
$cfg['FirstLevelNavigationItems'] = 50;
$cfg['MaxNavigationItems'] = 30;
$cfg['NavigationTreeEnableExpansion'] = true;

// Remember last database/table
$cfg['RememberSorting'] = true;
$cfg['RepeatCells'] = 100;

// Disable automatic login if needed
$cfg['Servers'][1]['LogoutURL'] = '';

// Custom messages
$cfg['TitleServer'] = 'MySQL Server: @VSERVER@';
$cfg['TitleDatabase'] = 'Database: @DATABASE@';
$cfg['TitleTable'] = 'Table: @TABLE@';
$cfg['TitleDefault'] = 'phpMyAdmin @VERSION@';

// Add custom CSS (optional)
$cfg['ThemeColor'] = 'auto'; // Let theme handle colors

// Default language
$cfg['DefaultLang'] = 'en';
$cfg['Lang'] = 'en';

/**
 * Security: Disable some features in production
 * Uncomment these for additional security
 */
// $cfg['AllowUserDropDatabase'] = false;
// $cfg['Servers'][1]['AllowRoot'] = false;
// $cfg['Servers'][1]['AllowNoPassword'] = false;
// $cfg['Servers'][1]['only_db'] = 'wordpress'; // Restrict to only WordPress database