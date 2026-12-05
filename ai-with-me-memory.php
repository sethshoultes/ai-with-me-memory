<?php
/**
 * Plugin Name:       AI With Me Memory
 * Plugin URI:        https://ai-with-me.com
 * Description:       Lets AI clients save, find and forget notes on this site. An add-on for AI With Me.
 * Version:           0.1.0
 * Requires at least: 6.9
 * Requires PHP:      8.1
 * Requires Plugins:  ai-with-me
 * License:           GPL-2.0-or-later
 * Text Domain:       ai-with-me-memory
 * Update URI:        https://ai-with-me.com/
 *
 * @package AIWithMeMemory
 */

defined( 'ABSPATH' ) || exit;

if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html__( 'AI With Me Memory needs PHP 8.1 or newer and has not loaded.', 'ai-with-me-memory' ) . '</p></div>';
			}
		}
	);
	return;
}

define( 'AIWM_MEMORY_FILE', __FILE__ );

require_once __DIR__ . '/src/Note.php';
require_once __DIR__ . '/src/Tools.php';
require_once __DIR__ . '/src/Privacy.php';
require_once __DIR__ . '/src/Plugin.php';

register_activation_hook( __FILE__, array( \AIWithMeMemory\Plugin::class, 'activate' ) );
\AIWithMeMemory\Plugin::boot();
