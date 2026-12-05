<?php
/**
 * Registers the memory feature with AI With Me, or says why it cannot.
 *
 * @package AIWithMeMemory
 */

namespace AIWithMeMemory;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/** The first feature contract version that lets a feature declare a store (AI With Me 0.2.0). */
	public const MIN_CORE_CONTRACT = 2;

	/** Set on activation, cleared once an administrator has seen the notice. */
	public const NOTICE_OPTION = 'aiwm_memory_activation_notice';

	/** Core's screen with the feature switches, Settings > AI connections. */
	private const SWITCH_SCREEN = 'options-general.php?page=ai-with-me-connections';

	public static function boot(): void {
		add_action( 'plugins_loaded', array( self::class, 'start' ) );
	}

	/** On plugins_loaded. */
	public static function start(): void {
		self::register_updates();
		self::hook( self::core_contract() );
	}

	/**
	 * Joins core's signed update check, when this core has one. Registration does not depend on the feature contract, so it runs before that check.
	 * Core 0.1.x has a Checker without register_for and the wordpress.org build has none, so both are guarded; a refusal needs no message.
	 */
	private static function register_updates(): void {
		if ( class_exists( '\AIWithMe\Updates\Checker' ) && method_exists( '\AIWithMe\Updates\Checker', 'register_for' ) ) {
			\AIWithMe\Updates\Checker::register_for( AIWM_MEMORY_FILE, 'ai-with-me-memory', 'https://ai-with-me.com/updates/ai-with-me-memory.json' );
		}
	}

	/** Hooks the registration when a core of this contract version can take it, else shows a notice and hooks nothing. */
	public static function hook( ?int $core_contract ): void {
		$problem = self::problem( $core_contract );
		if ( null !== $problem ) {
			add_action(
				'admin_notices',
				static function () use ( $problem ) {
					if ( current_user_can( 'activate_plugins' ) ) {
						printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $problem ) );
					}
				}
			);
			return;
		}
		add_action( 'aiwm_register_features', array( self::class, 'register' ) );
		add_action( 'admin_notices', array( self::class, 'activation_notice' ) );
		Privacy::hook();
	}

	/** On activation. */
	public static function activate(): void {
		update_option( self::NOTICE_OPTION, '1', false );
	}

	/** On admin_notices: once after activation, tells an administrator that Memory starts off and where to switch it on. */
	public static function activation_notice(): void {
		if ( ! get_option( self::NOTICE_OPTION ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		delete_option( self::NOTICE_OPTION );
		wp_get_abilities(); // is_on() knows the feature only once the registry has been touched.
		if ( \AIWithMe\Features::is_on( Tools::FEATURE ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info is-dismissible"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'AI With Me Memory is installed. Memory starts off, so no AI app can use it until you switch it on.', 'ai-with-me-memory' ),
			esc_url( admin_url( self::SWITCH_SCREEN ) ),
			esc_html__( 'Switch it on in Settings > AI connections', 'ai-with-me-memory' )
		);
	}

	/** @return int|null The feature contract version of the AI With Me that is loaded, or null when it is not. */
	public static function core_contract(): ?int {
		return defined( 'AIWithMe\Features::CONTRACT' ) ? \AIWithMe\Features::CONTRACT : null;
	}

	/** What is wrong with a core of this contract version (null: not loaded), or null when it is new enough. */
	public static function problem( ?int $core_contract ): ?string {
		if ( null === $core_contract || $core_contract < self::MIN_CORE_CONTRACT ) {
			return __( 'AI With Me Memory needs AI With Me 0.2.0 or newer, and has not added its feature. Install or update AI With Me.', 'ai-with-me-memory' );
		}
		return null;
	}

	/** On aiwm_register_features. */
	public static function register(): void {
		\AIWithMe\Features::register(
			array(
				'id'         => Tools::FEATURE,
				'contract'   => 2,
				'label'      => __( 'Memory', 'ai-with-me-memory' ),
				'consent'    => __( 'Save notes, find them again, and forget them, on this site.', 'ai-with-me-memory' ),
				'tools_file' => dirname( AIWM_MEMORY_FILE ) . '/tools/memory.tools.json',
				'tools'      => Tools::handlers(),
				'store'      => array(
					'topics' => 'list',
					'about'  => 'int',
					'shared' => 'bool',
					'source' => 'string',
				),
			)
		);
	}
}
