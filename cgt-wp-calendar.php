<?php
/**
 * Plugin Name:       CGT Foix Haute-Ariège — Calendrier Militant
 * Plugin URI:        https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar
 * Update URI:        https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar
 * Description:       Calendrier militant rapide et souverain pour l'Union Locale CGT Foix Haute-Ariège : vue en colonnes par mois, vignette détaillée, récurrence & balises d'anniversaire dynamiques, pont natif cgt-wp-sondages, export .ics, API REST mobile et notifications Push.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Tested up to:      6.9
 * Requires PHP:      8.0
 * Author:            Union Locale CGT Foix Haute-Ariège
 * Author URI:        https://cgt-fha.fr/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       cgt-wp-calendar
 * Domain Path:       /languages
 *
 * @package CGT_WP_Calendar
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CGT_CAL_VERSION', '1.1.0' );
define( 'CGT_CAL_DB_VERSION', '1.1.0' );
define( 'CGT_CAL_FILE', __FILE__ );
define( 'CGT_CAL_PATH', plugin_dir_path( __FILE__ ) );
define( 'CGT_CAL_URL', plugin_dir_url( __FILE__ ) );
define( 'CGT_CAL_BASENAME', plugin_basename( __FILE__ ) );

require_once CGT_CAL_PATH . 'includes/class-cgt-cal-activator.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-settings.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-github-updater.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-post-type.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-recurrence.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-event-service.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-ics-service.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-frontend.php';
require_once CGT_CAL_PATH . 'includes/class-cgt-cal-seo.php';
require_once CGT_CAL_PATH . 'includes/push/class-cgt-cal-push-fcm.php';
require_once CGT_CAL_PATH . 'includes/push/class-cgt-cal-push-webhook.php';
require_once CGT_CAL_PATH . 'includes/push/class-cgt-cal-push-service.php';
require_once CGT_CAL_PATH . 'includes/rest/class-cgt-cal-rest-events-controller.php';
require_once CGT_CAL_PATH . 'includes/rest/class-cgt-cal-rest-push-controller.php';

if ( is_admin() ) {
	require_once CGT_CAL_PATH . 'includes/admin/class-cgt-cal-admin-list.php';
	require_once CGT_CAL_PATH . 'includes/admin/class-cgt-cal-admin-metabox.php';
	require_once CGT_CAL_PATH . 'includes/admin/class-cgt-cal-admin-pages.php';
}

register_activation_hook( __FILE__, array( 'CGT_Cal_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CGT_Cal_Activator', 'deactivate' ) );

/**
 * Initialise tous les modules de l'extension après chargement des plugins WordPress.
 */
function cgt_cal_boot_plugin(): void {
	CGT_Cal_Activator::maybe_upgrade();
	CGT_Cal_Settings::init();
	CGT_Cal_GitHub_Updater::init();
	CGT_Cal_Post_Type::init();
	CGT_Cal_ICS_Service::init();
	CGT_Cal_Push_Service::init();
	CGT_Cal_Frontend::init();
	CGT_Cal_SEO::init();

	add_action( 'rest_api_init', 'cgt_cal_register_rest_routes' );

	if ( is_admin() ) {
		CGT_Cal_Admin_List::init();
		CGT_Cal_Admin_Metabox::init();
		CGT_Cal_Admin_Pages::init();
	}
}
add_action( 'plugins_loaded', 'cgt_cal_boot_plugin' );

/**
 * Enregistre les contrôleurs REST dédiés à l'agenda et aux notifications Push mobiles.
 */
function cgt_cal_register_rest_routes(): void {
	$events_controller = new CGT_Cal_REST_Events_Controller();
	$events_controller->register_routes();

	$push_controller = new CGT_Cal_REST_Push_Controller();
	$push_controller->register_routes();
}

/**
 * Charge les fichiers de traduction sur init.
 */
function cgt_cal_load_textdomain(): void {
	load_plugin_textdomain( 'cgt-wp-calendar', false, dirname( CGT_CAL_BASENAME ) . '/languages' );
}
add_action( 'init', 'cgt_cal_load_textdomain', 1 );
