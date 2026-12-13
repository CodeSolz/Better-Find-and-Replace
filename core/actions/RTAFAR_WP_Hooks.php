<?php namespace RealTimeAutoFindReplace\actions;

/**
 * Class: Register custom menu
 *
 * @package Action
 * @since 1.0.0
 * @author M.Tuhin <info@codesolz.net>
 */

if ( ! defined( 'CS_RTAFAR_VERSION' ) ) {
	die();
}

use RealTimeAutoFindReplace\lib\Util;
use RealTimeAutoFindReplace\install\Activate;
use RealTimeAutoFindReplace\admin\functions\Masking;
use RealTimeAutoFindReplace\admin\functions\ProActions;
use RealTimeAutoFindReplace\actions\RTAFAR_RegisterMenu;
use RealTimeAutoFindReplace\admin\options\pages\AdvScreenOptions\ScreenOptions;

class RTAFAR_WP_Hooks {

	private $WP_Ins;

	function __construct() {

		/*** add settings link */
		add_filter( 'plugin_action_links_' . CS_RTAFAR_PLUGIN_IDENTIFIER, array( __CLASS__, 'rtafarSettingsLink' ) );

		/*** add docs link */
		add_filter( 'plugin_row_meta', array( $this, 'rtafar_plugin_row_meta' ), 10, 2 );

		add_action( 'template_redirect', array( $this, 'rtafar_filter_contents' ) );

		/*** add function after upgrade process complete */
		add_action( 'upgrader_process_complete', array( __CLASS__, 'rtafarAfterUpgrade' ), 10, 2 );

		/*** screen options */
		add_action( 'admin_menu', array( $this, 'rtafar_current_screen_options' ), 25 );
		add_filter( 'set-screen-option', array( $this, 'rtafar_set_amr_per_page' ), 15, 3 );

		/*** Capability options */
		add_action( 'init', array( $this, 'rtafar_role_caps' ), 11 );
		add_filter( 'ure_capabilities_groups_tree', array( $this, 'rtafar_ure_capabilities' ), 15 );
		add_filter( 'ure_custom_capability_groups', array( $this, 'rtafar_ure_custom_capability_groups' ), 15, 2 );

		/*** Media Replacer */
	}


	/**
	 * Filter content
	 *
	 * @return void
	 */
	public function rtafar_filter_contents() {
		// A page builder's own editor/preview iframe is rendering this request —
		// don't wrap it. Buffering + rewriting that output breaks the builder's
		// own detection of the_content() having run (e.g. Elementor's
		// "You must call the_content()" error).
		if ( $this->should_skip_realtime_filter() ) {
			return;
		}

		$replace_rules = Masking::get_rules( 'all' );
		$has_pro       = ProActions::hasPro();

		// Nothing to replace: don't buffer the page at all.
		if ( empty( $replace_rules ) ) {
			return;
		}

		return ob_start(
			function ( $buffer ) use ( $replace_rules, $has_pro ) {
				return $this->get_filtered_content( $buffer, $replace_rules, $has_pro );
			}
		);
	}

	/**
	 * True when a page builder's editor or live-preview canvas is rendering
	 * the current request, rather than a normal front-end visitor view.
	 *
	 * @return bool
	 */
	private function should_skip_realtime_filter() {
		// Elementor editor / preview.
		if ( class_exists( '\Elementor\Plugin' ) ) {
			$elementor = \Elementor\Plugin::$instance;
			if ( isset( $elementor->editor ) && method_exists( $elementor->editor, 'is_edit_mode' ) && $elementor->editor->is_edit_mode() ) {
				return true;
			}
			if ( isset( $elementor->preview ) && method_exists( $elementor->preview, 'is_preview_mode' ) && $elementor->preview->is_preview_mode() ) {
				return true;
			}
		}
		// Elementor's preview query var — covers the AJAX canvas refresh, which
		// can run before Plugin::$instance's editor/preview state is set.
		if ( isset( $_GET['elementor-preview'] ) ) {
			return true;
		}

		// Divi Visual Builder.
		if ( isset( $_GET['et_fb'] ) && '1' === $_GET['et_fb'] ) {
			return true;
		}

		// Beaver Builder.
		if ( class_exists( '\FLBuilderModel' ) && method_exists( '\FLBuilderModel', 'is_builder_active' ) && \FLBuilderModel::is_builder_active() ) {
			return true;
		}

		// WPBakery frontend editor.
		if ( isset( $_GET['vc_editable'] ) || isset( $_GET['vc_action'] ) ) {
			return true;
		}

		return (bool) apply_filters( 'bfrp_skip_realtime_content_filter', false );
	}

	/**
	 * Filter content
	 *
	 * @param [type] $buffer
	 * @return void
	 */
	private function get_filtered_content( $buffer, $replace_rules, $has_pro ) {
		if ( ! is_string( $buffer ) || '' === $buffer || empty( $replace_rules ) ) {
			return $buffer;
		}

		foreach ( $replace_rules as $item ) {
			$buffer = $this->apply_rule_safely( $item, $buffer, $has_pro );
		}
		return $buffer;
	}

	/**
	 * Apply one rule, and keep the page if the rule fails.
	 *
	 * This runs inside an output-buffer callback, where an uncaught exception
	 * is a fatal error with the page already half-sent, and a null/false
	 * return empties the page for every rule after it. One broken rule (a
	 * mistyped charset, a regex that hits the backtrack limit, an invalid tag
	 * name) must cost that rule, not the site.
	 *
	 * @param object $item    Rule row.
	 * @param string $buffer  Page HTML so far.
	 * @param bool   $has_pro Whether Pro renders the rule.
	 * @return string
	 */
	private function apply_rule_safely( $item, $buffer, $has_pro ) {
		try {
			$out = $has_pro
				? apply_filters( 'bfrp_render_real_time_rules', $item, $buffer )
				: $this->replace( $item, $buffer );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log(
					sprintf(
						'rtafar: real-time rule %d skipped: %s',
						isset( $item->id ) ? (int) $item->id : 0,
						$e->getMessage()
					)
				);
			}
			return $buffer;
		}

		return ( is_string( $out ) && ( '' !== $out || '' === $buffer ) ) ? $out : $buffer;
	}


	/**
	 * Replace
	 *
	 * @param [type]  $item
	 * @param [type]  $buffer
	 * @param boolean $find
	 * @return void
	 */
	private function replace( $item, $buffer, $find = false ) {
		$find = false !== $find ? $find : $item->find;

		// Empty find with preg_replace inserts at every position — skip.
		if ( ! is_string( $find ) || $find === '' ) {
			return $buffer;
		}

		$flags = isset( $item->flags ) ? (string) $item->flags : '';

		$rule_id = isset( $item->id ) ? (int) $item->id : 0;

		if ( $item->type == 'regex' ) {
			$pattern = Masking::build_managed_pattern( $find, $flags );
			return self::safe_preg_replace( $pattern, $item->replace, $buffer, $rule_id );
		} elseif ( $item->type == 'regexCustom' ) {
			return self::safe_preg_replace( $find, $item->replace, $buffer, $rule_id );
		} elseif ( $item->type == 'multiByte' ) {
			return Masking::mb_replace( $find, $item->replace, $buffer, isset( $item->html_charset ) ? $item->html_charset : '' );
		} else {
			return \str_replace( $find, $item->replace, $buffer );
		}
	}

	/** Returns the original buffer if the regex returns null, so a bad rule can't blank the page. */
	private static function safe_preg_replace( $pattern, $replace, $buffer, $rule_id = 0 ) {
		$result = @\preg_replace( $pattern, $replace, $buffer );
		if ( null === $result ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log(
					sprintf(
						'rtafar: preg_replace failed (rule_id=%d, preg_last_error=%d)',
						(int) $rule_id,
						preg_last_error()
					)
				);
			}
			return $buffer;
		}
		return $result;
	}

	/**
	 * Add settings links
	 *
	 * @param [type] $links
	 * @return void
	 */
	public static function rtafarSettingsLink( $links ) {
		$custom_links = array(
			'add_new_rules' => '<a href="' . Util::cs_generate_admin_url( 'cs-add-replacement-rule' ) . '">' . __( 'Add New Rule', 'real-time-auto-find-and-replace' ) . '</a>',
			'all_rules'     => '<a href="' . Util::cs_generate_admin_url( 'cs-all-masking-rules' ) . '" aria-label="' . esc_attr__( 'All Replacement Rules', 'real-time-auto-find-and-replace' ) . '">' . __( 'All Rules', 'real-time-auto-find-and-replace' ) . '</a>',
		);

		$pro_links = array(
			'cs-bfar-go-pro-action-link' => '<a target="_blank" href="' . esc_url( Util::cs_pro_link() . '?utm_campaign=gopro&utm_source=pl-actions-links&utm_medium=wp-dash' ) . '" aria-label="' . esc_attr__( 'Upgrade To Premium', 'real-time-auto-find-and-replace' ) . '"> ' . esc_html__( 'Upgrade To Premium', 'real-time-auto-find-and-replace' ) . '</a>',
		);

		if ( ProActions::hasPro() ) {
			$pro_links = array();
		}

		return array_merge( $pro_links, $custom_links, $links );
	}

	/**
	 * Plugins Row
	 *
	 * @param [type] $links
	 * @param [type] $file
	 * @return void
	 */
	public function rtafar_plugin_row_meta( $links, $file ) {
		if ( plugin_basename( CS_RTAFAR_PLUGIN_IDENTIFIER ) !== $file ) {
			return $links;
		}

		$row_meta = apply_filters(
			'rtafar_row_meta',
			array(
				'docs'    => '<a target="_blank" href="' . esc_url( 'https://docs.codesolz.net/better-find-and-replace/' ) . '" aria-label="' . esc_attr__( 'documentation', 'real-time-auto-find-and-replace' ) . '">' . esc_html__( 'Docs', 'real-time-auto-find-and-replace' ) . '</a>',
				'videos'  => '<a target="_blank" href="' . esc_url( 'https://www.youtube.com/watch?v=nDv6T72sRfc&list=PLxLVEan0phTv5OfCX-FPu6n3RgpHS4kn6' ) . '" aria-label="' . esc_attr__( 'Video Tutorials', 'real-time-auto-find-and-replace' ) . '">' . esc_html__( 'Video Tutorials', 'real-time-auto-find-and-replace' ) . '</a>',
				'support' => '<a target="_blank" href="' . esc_url( 'https://codesolz.net/forum' ) . '" aria-label="' . esc_attr__( 'Community support', 'real-time-auto-find-and-replace' ) . '">' . esc_html__( 'Community support', 'real-time-auto-find-and-replace' ) . '</a>',
			)
		);

		return array_merge( $links, $row_meta );
	}

	/**
	 * Add function after
	 * plugin upgrade
	 *
	 * @return void
	 */
	public static function rtafarAfterUpgrade( $upgrader_object, $options ) {
		if ( isset( $options['action'] ) && $options['action'] == 'update' &&
			isset( $options['type'] ) && $options['type'] == 'plugin' &&
			isset( $options['plugins'] )
			) {

			foreach ( $options['plugins'] as $eachPlugin ) {
				if ( $eachPlugin == CS_RTAFAR_PLUGIN_IDENTIFIER ) {
					Activate::onUpgrade();
					break;
				}
			}
		}
	}

	/**
	 * Screen options
	 *
	 * @since 1.3.8
	 * @return void
	 */
	public function rtafar_current_screen_options() {
		global $rtafr_menu;

		$ScreenOptions = new ScreenOptions();

		if ( isset( $rtafr_menu['add_masking_rule'] ) && ! empty( $rtafr_menu['add_masking_rule'] ) ) {
			add_action( 'load-' . $rtafr_menu['add_masking_rule'], array( $ScreenOptions, 'rtafar_arr_screen_options' ) );
		}

		if ( isset( $rtafr_menu['all_masking_rules'] ) && ! empty( $rtafr_menu['all_masking_rules'] ) ) {
			add_action( 'load-' . $rtafr_menu['all_masking_rules'], array( $ScreenOptions, 'rtafar_all_rules_screen_options' ) );
		}

		if ( isset( $rtafr_menu['replace_in_db'] ) && ! empty( $rtafr_menu['replace_in_db'] ) ) {
			add_action( 'load-' . $rtafr_menu['replace_in_db'], array( $ScreenOptions, 'rtafar_arr_screen_options' ) );
		}
	}


	/**
	 * Save Screen option
	 *
	 * @return void
	 */
	public function rtafar_set_amr_per_page( $status, $option, $value ) {
		return ScreenOptions::rtafar_set_amr_per_page( $status, $option, $value );
	}


	/**
	 * Add user capabilities
	 *
	 * @return void
	 */
	public function rtafar_role_caps() {
		$role = \get_role( 'administrator' );
		// Sites can delete or rename the administrator role; then there is no
		// role to grant to, rather than a fatal error on every request.
		if ( ! $role instanceof \WP_Role ) {
			return;
		}
		$caps = Util::bfar_nav_cap();
		if ( $caps && is_array( $caps ) ) {
			foreach ( $caps as $cap ) {
				// add_cap() rewrites the roles option; skip caps already granted.
				if ( is_string( $cap ) && '' !== $cap && ! $role->has_cap( $cap ) ) {
					$role->add_cap( $cap, true );
				}
			}
		}
	}

	/**
	 * URE Capabilities
	 *
	 * @param [type] $groups
	 * @return void
	 */
	public function rtafar_ure_capabilities( $groups ) {
		$groups['better_find_and_replace'] = array(
			'caption' => esc_html__( 'Better find and replace', 'real-time-auto-find-and-replace' ),
			'parent'  => 'custom',
			'level'   => 2,
		);

		return $groups;
	}

	/**
	 * Add Capabilities in "USER ROLE EDITOR" plugin
	 *
	 * @param [type] $groups
	 * @param [type] $cap_id
	 * @return void
	 */
	public function rtafar_ure_custom_capability_groups( $groups, $cap_id ) {
		// $caps = RTAFAR_RegisterMenu::$nav_cap;
		$caps = Util::bfar_nav_cap();
		if ( $caps && \is_array( $caps ) && \in_array( $cap_id, $caps ) ) {
			$groups = array( 'custom', 'better_find_and_replace', 'better_find_and_replace_core' );
		}
		return $groups;
	}
}
