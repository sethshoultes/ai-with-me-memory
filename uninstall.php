<?php
/**
 * Runs when the plugin is deleted: removes every note, through AI With Me's store. With AI With Me inactive (or too old) no store is
 * reachable, so nothing is removed, and the readme says to delete this plugin first.
 *
 * @package AIWithMeMemory
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( class_exists( '\AIWithMe\Store\Stores' ) && method_exists( '\AIWithMe\Store\Stores', 'scope' ) && method_exists( '\AIWithMe\Store\Stores', 'purge' ) ) {
	// This plugin's own files are not loaded during uninstall, so the main file is named from here.
	\AIWithMe\Store\Stores::purge( \AIWithMe\Store\Stores::scope( __DIR__ . '/ai-with-me-memory.php', 'memory' ) );
}

delete_option( 'aiwm_memory_activation_notice' );
