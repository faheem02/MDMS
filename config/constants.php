<?php
/**
 * constants.php — Application-wide constants
 */

declare(strict_types=1);

define('APP_NAME',   'Banam Khata');
define('APP_VERSION', '0.1.0');

// Adjust BASE_URL if you deploy in a sub-folder other than /MDMS/
define('BASE_URL',  'http://localhost/MDMS');

// Absolute filesystem root of the project
define('ROOT_PATH', dirname(__DIR__));

// Auth paths
define('LOGIN_URL',     BASE_URL . '/auth/login.php');
define('DASHBOARD_URL', BASE_URL . '/modules/dashboard/index.php');

// Date / timezone
define('APP_TIMEZONE', 'Asia/Karachi');
date_default_timezone_set(APP_TIMEZONE);
