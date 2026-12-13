<?php namespace RealTimeAutoFindReplace\admin\functions;

/**
 * Masking Class
 *
 * @package Function
 * @since 1.0.0
 * @author M.Tuhin <info@codesolz.net>
 */

if ( ! defined( 'CS_RTAFAR_VERSION' ) ) {
	exit;
}

use RealTimeAutoFindReplace\lib\Util;


class Masking {

	private static $bypassID = '$buffer = ';

	/**
	 * Rules already read in this request, by final SQL. Front-end page views
	 * only: Pro filters the_content and comment_text with get_rules(), which
	 * was one query per post on an archive and one per comment on a thread.
	 *
	 * @var array<string, array|false>
	 */
	private static $rules_memo = array();

	/** Forget rules read earlier in this request (call after any rule write). */
	public static function flush_rules_cache() {
		self::$rules_memo = array();
	}

	/** Is this a plain front-end page view, where the rules cannot change mid-request? */
	private static function rules_cacheable() {
		return ! is_admin()
			&& ! ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Add Masking Rules
	 *
	 * @param [type] $user_query
	 * @return void
	 */
	public function add_masking_rule( $user_query ) {

		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( Util::bfar_nav_cap( 'add_masking_rule' ) ) ) {
			return wp_send_json(
				array(
					'status' => false,
					'title'  => __( 'Access Denied', 'real-time-auto-find-and-replace' ),
					'text'   => __( 'You do not have permission to perform this action.', 'real-time-auto-find-and-replace' ),
				)
			);
		}

		$res_type      = isset( $user_query['res_no_json'] ) ? $user_query['res_no_json'] : '';
		$user_query    = $user_query['cs_masking_rule'];
		$find          = isset( $user_query['find'] ) ? $user_query['find'] : '';
		$replace       = isset( $user_query['replace'] ) ? $user_query['replace'] : '';
		$type          = isset( $user_query['type'] ) ? $user_query['type'] : '';
		$replace_where = isset( $user_query['where_to_replace'] ) ? $user_query['where_to_replace'] : '';
		$delay_time    = isset( $user_query['delay'] ) ? (float) $user_query['delay'] : '';

		if ( 'multiByte' === $type ) {
			$charset = self::normalize_charset( isset( $user_query['html_charset'] ) ? $user_query['html_charset'] : '' );
			if ( '' === $charset ) {
				return wp_send_json(
					array(
						'status' => false,
						'title'  => __( 'Invalid rule', 'real-time-auto-find-and-replace' ),
						/* translators: %s: the charset the user typed */
						'text'   => sprintf( __( 'The website charset "%s" is not supported. Use the charset your site is set to, e.g. UTF-8.', 'real-time-auto-find-and-replace' ), esc_html( (string) ( isset( $user_query['html_charset'] ) ? $user_query['html_charset'] : '' ) ) ),
					)
				);
			}
			$user_query['html_charset'] = $charset;
		}

		$validation = self::validate_rule( $find, $type );
		if ( true !== $validation ) {
			return wp_send_json(
				array(
					'status' => false,
					'title'  => __( 'Invalid rule', 'real-time-auto-find-and-replace' ),
					'text'   => $validation,
				)
			);
		}

		$id  = isset( $user_query['id'] ) ? $user_query['id'] : '';
		$msg = $this->insert_masking_rules( $find, $replace, $type, $replace_where, $id, $delay_time, $user_query );

		if ( true === $res_type ) {
			return array(
				'status'      => true,
				'action_type' => trim( $msg ),
			);
		}

		return wp_send_json(
			array(
				'status'       => true,
				'title'        => __( 'Success!', 'real-time-auto-find-and-replace' ),
				/* translators: %s: action type */
				'text'         => sprintf( __( 'Thank you! replacement rule %s successfully.', 'real-time-auto-find-and-replace' ), $msg ),
				'redirect_url' => admin_url( 'admin.php?page=cs-all-masking-rules' ),
			)
		);
	}

	/**
	 * Add Masking Rules
	 *
	 * @return void
	 */
	public function insert_masking_rules( $find, $replace, $type, $replace_where, $id, $delay_time, $user_query ) {
		global $wpdb;

		// wpdb expects raw values — wp_slash here would store literal backslashes.
		if ( $type == 'regex' || $type == 'advance_regex' || $type == 'regexCustom' ) {
			$find    = is_string( $find ) ? trim( $find ) : $find;
			$replace = is_string( $replace ) ? trim( $replace ) : $replace;
		} else {
			$find    = Util::check_evil_script( $find );
			$replace = Util::check_evil_script( $replace );
		}

		$userData = array(
			'find'             => $find,
			'replace'          => $replace,
			'type'             => Util::check_evil_script( $type ),
			'where_to_replace' => Util::check_evil_script( $replace_where ),
			'delay'            => $delay_time,
			'html_charset'     => isset( $user_query['html_charset'] ) ? Util::check_evil_script( $user_query['html_charset'] ) : '',
			'flags'            => self::build_flags( $user_query ),
		);

		if ( has_filter( 'bfrp_before_insert_new_rule' ) &&
			isset( $user_query['where_to_replace'] ) && $user_query['where_to_replace'] != 'all'
		) {
			$isExists = apply_filters( 'bfrp_before_insert_new_rule', $user_query );
		} else {
			$isExists = $wpdb->get_var(
				$wpdb->prepare(
					"select id from {$wpdb->prefix}rtafar_rules where find = %s and type = %s",
					$find,
					$type
				)
			);
		}

		$msg = ' added ';
		if ( $isExists || ! empty( $id ) ) {
			$isExists = ! empty( $id ) ? $id : $isExists;
			$msg      = ' updated ';
			$wpdb->update( "{$wpdb->prefix}rtafar_rules", $userData, array( 'id' => $isExists ) );
		} else {
			$wpdb->insert( "{$wpdb->prefix}rtafar_rules", $userData );
			$isExists = $wpdb->insert_id;
		}

		self::flush_rules_cache();

		// add action
		do_action( 'bfrp_save_masking_rule', $isExists, $user_query );

		return $msg;
	}

	/**
	 * The encoding name mb_regex_encoding() accepts for this charset, or ''.
	 *
	 * An empty value means "the site's charset" (blog_charset, normally UTF-8),
	 * which is what the field asks for. Anything mb_regex_encoding() rejects
	 * returns '' - on PHP 8 it throws a ValueError, which inside the front-end
	 * output buffer was a fatal error on every page.
	 *
	 * @param mixed $charset
	 * @return string
	 */
	public static function normalize_charset( $charset ) {
		if ( ! function_exists( 'mb_regex_encoding' ) ) {
			return '';
		}
		$charset = is_string( $charset ) ? trim( $charset ) : '';
		if ( '' === $charset ) {
			$charset = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'charset' ) : '';
			$charset = '' === $charset ? 'UTF-8' : $charset;
		}

		$previous = mb_regex_encoding();
		try {
			$ok = @mb_regex_encoding( $charset );
		} catch ( \Throwable $e ) {
			$ok = false;
		}
		mb_regex_encoding( $previous );

		return $ok ? $charset : '';
	}

	/**
	 * Multibyte (mbregex) replace that cannot take the page down.
	 *
	 * Returns $buffer unchanged when the charset is unusable or the pattern
	 * fails, and restores the process-wide regex encoding afterwards so other
	 * plugins' mb_ereg_* calls are not affected.
	 *
	 * @param string $find    mbregex pattern.
	 * @param string $replace Replacement.
	 * @param string $buffer  Subject.
	 * @param string $charset Encoding saved with the rule.
	 * @return string
	 */
	public static function mb_replace( $find, $replace, $buffer, $charset ) {
		if ( ! is_string( $buffer ) || ! is_string( $find ) || '' === $find || ! function_exists( 'mb_ereg_replace' ) ) {
			return $buffer;
		}
		$charset = self::normalize_charset( $charset );
		if ( '' === $charset ) {
			return $buffer;
		}

		$previous = mb_regex_encoding();
		try {
			mb_regex_encoding( $charset );
			$out = @\mb_ereg_replace( $find, (string) $replace, $buffer );
		} catch ( \Throwable $e ) {
			$out = false;
		}
		mb_regex_encoding( $previous );

		return is_string( $out ) ? $out : $buffer;
	}

	/** Returns true on success or an error message string. */
	public static function validate_rule( $find, $type ) {
		$is_regex = in_array( $type, array( 'regex', 'regexCustom', 'advance_regex' ), true );

		if ( ! $is_regex ) {
			return true;
		}

		if ( ! is_string( $find ) || trim( $find ) === '' ) {
			return __( 'A regex rule needs a non-empty find pattern.', 'real-time-auto-find-and-replace' );
		}

		$pattern = ( 'regex' === $type )
			? self::build_managed_pattern( $find, '' )
			: $find;

		set_error_handler( function () {} );
		$res = preg_match( $pattern, '' );
		restore_error_handler();

		if ( false === $res ) {
			return __( 'Regex pattern did not compile. Check delimiters and special characters.', 'real-time-auto-find-and-replace' );
		}

		return true;
	}

	/** Concatenates persisted modifier letters: i (case-insensitive), u (unicode), w (whole-word). */
	private static function build_flags( $user_query ) {
		$flags = '';
		if ( ! empty( $user_query['case_insensitive'] ) ) {
			$flags .= 'i';
		}
		if ( ! empty( $user_query['unicode_modifier'] ) ) {
			$flags .= 'u';
		}
		if ( ! empty( $user_query['whole_word'] ) ) {
			$flags .= 'w';
		}
		return $flags;
	}

	/** SOH-delimited so user `#` is harmless; `w` flag wraps in \b…\b. */
	public static function build_managed_pattern( $find, $flags ) {
		$pcre_flags = preg_replace( '/[^imsux]/', '', (string) $flags );
		$body       = $find;
		if ( false !== strpos( (string) $flags, 'w' ) ) {
			$body = '\b' . $body . '\b';
		}
		return "\x01" . $body . "\x01" . $pcre_flags;
	}

	/**
	 * Get rules
	 *
	 * @return void
	 */
	public static function get_rules( $where_to_replace = 'all', $id = '', $rule_type = false, $adminCall = false ) {
		global $wpdb;

		$where_to_replace_sql = '';
		if ( $where_to_replace && ! is_array( $where_to_replace ) ) {
			$where_to_replace_sql = $wpdb->prepare( ' where_to_replace = %s ', $where_to_replace );
		}

		$where_id = '';

		if ( $id ) {
			$where_id = $wpdb->prepare( ' id = %d', $id );
		}

		// check prev params exists
		if ( ! empty( $where_to_replace_sql ) && ! empty( $where_id ) ) {
			$where_id = ' and ' . $where_id;
		}

		$ruleType = '';

		if ( false === $adminCall ) {
			if ( $rule_type ) {
				$ruleType = $wpdb->prepare( ' and type = %s ', $rule_type );
			} else {
				$ruleType = $wpdb->prepare(
					' and type != %s and type != %s and type != %s and type != %s and type != %s ',
					'ajaxContent',
					'filterShortCodes',
					'filterComment',
					'filterOldComments',
					'filterAutoPost'
				);
			}
		}

		$sql = "SELECT * from `{$wpdb->prefix}rtafar_rules` as r where {$where_to_replace_sql} {$where_id} {$ruleType} order by r.id asc";

		if ( has_filter( 'bfrp_get_rules_sql' ) && ! is_admin() ) {
			$fsql = apply_filters(
				'bfrp_get_rules_sql',
				array(
					'where_to_replace' => $where_to_replace,
					'where_id'         => $where_id,
					'ruleType'         => $ruleType,
				)
			);

			$sql = false === $fsql ? $sql : $fsql;
		}

		$cacheable = self::rules_cacheable() && is_string( $sql );
		if ( $cacheable && array_key_exists( $sql, self::$rules_memo ) ) {
			return self::$rules_memo[ $sql ];
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$get_rules = $wpdb->get_results( $sql );
		$result    = $get_rules ? $get_rules : false;

		if ( $cacheable ) {
			self::$rules_memo[ $sql ] = $result;
		}
		return $result;
	}
}
