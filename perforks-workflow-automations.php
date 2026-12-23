<?php
/**
 * Plugin Name:       Perforks Workflow Automations
 * Description:       Build "when → if → do" workflows with schedules for updates, backups, scans, content, forms and actions of any installed plugin.
 * Version:           1.0.0
 * Requires at least: 6.8
 * Requires PHP:      7.4
 * Author:            Perforks
 * Author URI:        https://perforks.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       perforks-workflow-automations
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

define( 'AUTOANY_VERSION', '1.0.0' );
define( 'AUTOANY_FILE', __FILE__ );
define( 'AUTOANY_DIR', plugin_dir_path( __FILE__ ) );
define( 'AUTOANY_URL', plugin_dir_url( __FILE__ ) );
define( 'AUTOANY_GROUP', 'perforks-workflow-automations' );

// Action Scheduler must be loaded while plugins are being included; it picks the newest bundled copy itself.
require_once AUTOANY_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';

require_once AUTOANY_DIR . 'includes/class-autoany-db.php';
require_once AUTOANY_DIR . 'includes/class-autoany-settings.php';
require_once AUTOANY_DIR . 'includes/class-autoany-registry.php';
require_once AUTOANY_DIR . 'includes/class-autoany-tokens.php';
require_once AUTOANY_DIR . 'includes/class-autoany-schedule.php';
require_once AUTOANY_DIR . 'includes/class-autoany-recipes.php';
require_once AUTOANY_DIR . 'includes/class-autoany-log.php';
require_once AUTOANY_DIR . 'includes/class-autoany-runner.php';
require_once AUTOANY_DIR . 'includes/class-autoany-notifier.php';
require_once AUTOANY_DIR . 'includes/class-autoany-discovery.php';
require_once AUTOANY_DIR . 'includes/class-autoany-hooks.php';
require_once AUTOANY_DIR . 'includes/class-autoany-templates.php';
require_once AUTOANY_DIR . 'includes/class-autoany-rollback.php';
require_once AUTOANY_DIR . 'includes/class-autoany-plugin.php';

register_activation_hook( __FILE__, array( 'AutoAny_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'AutoAny_Plugin', 'deactivate' ) );

AutoAny_Plugin::boot();
