<?php
/**
 * Family 3.1 UI kit: the shared admin components of every Clearyvo checker (port of the Core 1.1.0 Clearyvo_UI API,
 * reconciled with the family's visual language). Specification: docs/UI-SPEC.md (family edition); API with
 * examples and the migration checklist: docs/FAMILY-UI-API.md.
 *
 * Loaded by the newest family copy (WPSiteChecker_Family::init()), like the family class itself, so only one copy of
 * this class exists and the newest one wins. The stylesheet and script (handle 'wpsitechecker-ui') are enqueued by the
 * family on every family page; checkers never enqueue or restyle them.
 *
 * Every render helper ECHOES escaped HTML: call it directly, no echo, no phpcs:ignore. *_html() variants RETURN the
 * same markup for building strings; print such a string with WPSiteChecker_UI::html( $html ). Text helpers
 * (last_run_text(), score_tone(), csv_*()) return plain values. Every label you pass is plain text and is escaped here.
 *
 * The interface is English only (family rule): numbers and times use the family's English formats.
 *
 * @package Clearyvo\Family
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared UI components of the Clearyvo family.
 */
final class WPSiteChecker_UI {

	/** Global CSV separator setting: auto | comma | semicolon (Site Toolkit → Modules → Settings, or a checker's Settings). */
	const CSV_OPTION = 'wpsitechecker_csv_separator';
	/** Core 1.1.0's option, read once as the default when the family option was never saved. */
	const CSV_OPTION_CORE = 'clearyvo_core_csv_separator';

	/** @var string[] Tones of cards and status badges. */
	private static $tones = array( 'critical', 'warning', 'notice', 'good', 'neutral' );

	/** @var int Counter for unique element ids. */
	private static $uid = 0;

	/** @var string Catalog id of the page opened with page_open() (for page_close()). */
	private static $page_id = '';

	// ---------------------------------------------------------------------------------------------------------------
	// Basics
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Unique element id.
	 *
	 * @param string $base Prefix.
	 * @return string
	 */
	private static function uid( $base ) {
		++self::$uid;
		return 'cvf-' . sanitize_key( $base ) . '-' . self::$uid;
	}

	/**
	 * Plain text from a scalar (non-scalars and booleans become '').
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function text( $value ) {
		return is_scalar( $value ) && ! is_bool( $value ) ? (string) $value : '';
	}

	/**
	 * English number with thousands separators (family format): 1,234 / 1,234.5.
	 *
	 * @param int|float|string $n        Number.
	 * @param int|null         $decimals Decimals (null: 1 for non-integers, else 0).
	 * @return string
	 */
	public static function num( $n, $decimals = null ) {
		$f = (float) $n;
		if ( null === $decimals ) {
			$decimals = floor( $f ) !== $f ? 1 : 0;
		}
		return WPSiteChecker_Family::num( $f, (int) $decimals );
	}

	/**
	 * Allowed HTML of every component (for wp_kses() of *_html() return values and of html()).
	 *
	 * @return array
	 */
	public static function allowed_html() {
		static $out = null;
		if ( null !== $out ) {
			return $out;
		}
		$common = array_fill_keys( array( 'class', 'id', 'title', 'role', 'hidden', 'tabindex', 'lang', 'dir', 'data-*', 'aria-hidden', 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-live', 'aria-current', 'aria-disabled', 'aria-busy', 'aria-expanded', 'aria-controls', 'aria-valuenow', 'aria-valuemin', 'aria-valuemax', 'aria-valuetext', 'aria-sort' ), true );
		$out    = array();
		foreach ( array( 'span', 'div', 'p', 'strong', 'b', 'em', 'i', 'small', 'code', 'ul', 'ol', 'li', 'br', 'nav', 'section', 'details', 'summary', 'h2', 'h3', 'h4', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'caption', 'hr', 'dl', 'dt', 'dd', 'abbr', 'time' ) as $tag ) {
			$out[ $tag ] = $common;
		}
		$out['th']       = $common + array( 'scope' => true, 'colspan' => true, 'rowspan' => true );
		$out['td']       = $common + array( 'colspan' => true, 'rowspan' => true );
		$out['details'] += array( 'open' => true );
		$out['time']    += array( 'datetime' => true );
		$out['a']        = $common + array( 'href' => true, 'target' => true, 'rel' => true, 'download' => true );
		$out['img']      = $common + array( 'src' => true, 'alt' => true, 'width' => true, 'height' => true, 'loading' => true, 'decoding' => true );
		$field           = $common + array( 'type' => true, 'name' => true, 'value' => true, 'disabled' => true, 'form' => true, 'checked' => true, 'selected' => true, 'readonly' => true, 'required' => true, 'min' => true, 'max' => true, 'step' => true, 'size' => true, 'maxlength' => true, 'placeholder' => true, 'autocomplete' => true, 'multiple' => true, 'rows' => true, 'cols' => true, 'inputmode' => true );
		$out['button']   = $field;
		$out['input']    = $field;
		$out['select']   = $field;
		$out['option']   = $field + array( 'label' => true );
		$out['textarea'] = $field;
		$out['label']    = $common + array( 'for' => true );
		$out['datalist'] = $common;
		$out['input']   += array( 'list' => true );
		$out['form']     = $common + array( 'action' => true, 'method' => true );
		// Settings groups and checker-specific visuals (bar widths, small charts): inline styles pass safecss_filter_attr().
		$out['fieldset'] = $common;
		$out['legend']   = $common;
		foreach ( array( 'span', 'div', 'i', 'td', 'th', 'p' ) as $tag ) {
			$out[ $tag ] += array( 'style' => true );
		}
		$svg = $common + array_fill_keys( array( 'viewbox', 'xmlns', 'width', 'height', 'fill', 'fill-opacity', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-opacity', 'opacity', 'transform', 'd', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'points', 'text-anchor', 'focusable', 'preserveaspectratio', 'stroke-dasharray', 'stroke-dashoffset', 'font-size', 'font-weight' ), true );
		foreach ( array( 'svg', 'g', 'path', 'rect', 'line', 'circle', 'polyline', 'polygon', 'text', 'title' ) as $tag ) {
			$out[ $tag ] = $svg;
		}
		return $out;
	}

	/**
	 * Echo markup built from escaped parts (e.g. a *_html() return value), filtered once more by wp_kses().
	 *
	 * @param string $html Markup.
	 * @return void
	 */
	public static function html( $html ) {
		echo wp_kses( (string) $html, self::allowed_html() );
	}

	/**
	 * Attribute string from an array (names validated, values escaped). Allowed names: data-*, aria-* and a short
	 * list of safe attributes.
	 *
	 * @param array $attrs name => value; true = boolean attribute, false/null = skipped.
	 * @return string Leading space included when not empty.
	 */
	private static function attrs( array $attrs ) {
		$safe = array( 'id', 'class', 'title', 'role', 'name', 'value', 'type', 'href', 'target', 'rel', 'form', 'disabled', 'hidden', 'download', 'tabindex', 'method', 'action', 'for', 'scope', 'colspan' );
		$out  = '';
		foreach ( $attrs as $name => $value ) {
			$name = strtolower( (string) $name );
			if ( null === $value || false === $value ) {
				continue;
			}
			if ( ! in_array( $name, $safe, true ) && ! preg_match( '/^(data|aria)-[a-z0-9_-]+$/', $name ) ) {
				continue;
			}
			if ( true === $value ) {
				$out .= ' ' . $name;
				continue;
			}
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$out .= ' ' . $name . '="' . ( in_array( $name, array( 'href', 'action' ), true ) ? esc_url( (string) $value ) : esc_attr( (string) $value ) ) . '"';
		}
		return $out;
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Buttons
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Button or link-button markup.
	 *
	 * Keys: label (required), url (renders <a class="button">), type (button|submit, default button), primary (bool),
	 * small (bool), id, name, value, class, disabled (bool), title, confirm (text of a confirmation dialog),
	 * new_tab (bool, links only), attrs (extra data-* / aria-* / form attributes), job (an AJAX job run by ui.js,
	 * see job_attrs(); inside action_bar() its progress bar and status line are filled in).
	 *
	 * @param array $button Button definition.
	 * @return string
	 */
	public static function button_html( array $button ) {
		$label = self::text( isset( $button['label'] ) ? $button['label'] : '' );
		if ( '' === $label ) {
			return '';
		}
		$classes = array( 'button' );
		if ( ! empty( $button['primary'] ) ) {
			$classes[] = 'button-primary';
		}
		if ( ! empty( $button['small'] ) ) {
			$classes[] = 'button-small';
		}
		if ( ! empty( $button['class'] ) ) {
			$classes[] = self::text( $button['class'] );
		}
		$attrs = array(
			'id'               => isset( $button['id'] ) ? self::text( $button['id'] ) : null,
			'class'            => implode( ' ', $classes ),
			'title'            => isset( $button['title'] ) ? self::text( $button['title'] ) : null,
			'data-cvf-confirm' => ! empty( $button['confirm'] ) ? self::text( $button['confirm'] ) : null,
		);
		$extra = isset( $button['attrs'] ) && is_array( $button['attrs'] ) ? $button['attrs'] : array();
		if ( ! empty( $button['job'] ) && is_array( $button['job'] ) ) {
			$extra = array_merge( self::job_attrs( $button['job'] ), $extra );
			unset( $button['url'] );
		}
		if ( ! empty( $button['url'] ) && empty( $button['disabled'] ) ) {
			$attrs['href'] = self::text( $button['url'] );
			$sr            = '';
			if ( ! empty( $button['new_tab'] ) ) {
				$attrs['target'] = '_blank';
				$attrs['rel']    = 'noopener noreferrer';
				$sr              = '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'clearyvo-media-cleanup' ) . '</span>';
			}
			return '<a' . self::attrs( array_merge( $attrs, $extra ) ) . '>' . esc_html( $label ) . $sr . '</a>';
		}
		$attrs['type']     = isset( $button['type'] ) && 'submit' === $button['type'] ? 'submit' : 'button';
		$attrs['name']     = isset( $button['name'] ) ? self::text( $button['name'] ) : null;
		$attrs['value']    = isset( $button['value'] ) ? self::text( $button['value'] ) : null;
		$attrs['disabled'] = ! empty( $button['disabled'] );
		return '<button' . self::attrs( array_merge( $attrs, $extra ) ) . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * Data attributes of a button that runs an AJAX job through ui.js (family 3.3): one code path for the cursor
	 * protocol of the Site Toolkit modules and any checker with the same answers. The script posts action + nonce
	 * (+ data, + cursor) to admin-ajax.php and reads wp_send_json_success() data: {message?, continue?, cursor?,
	 * progress? (0-100), done?, total?, reload? (false = stay on the page)}. It calls again with the cursor while
	 * continue is true, drives the kit's progress bar and status line, then reloads the page (unless reload is false).
	 *
	 * @param array $job action (wp_ajax_ action, required), nonce (nonce action, default = action), field (nonce field,
	 *                   default "nonce"), data (name => scalar, posted with every request), progress (id of the
	 *                   progress bar), status (id of the status line), start (text while the first request runs,
	 *                   default "Working…"), done (text when finished; default: the answer's message + "Reloading…"),
	 *                   error (template with %s, default "Error: %s"), verb (scan|check|generate: answers with done
	 *                   and total show "Checking… 3 of 10"), reload (bool, default true).
	 * @return array data-* attributes.
	 */
	public static function job_attrs( array $job ) {
		$job    = wp_parse_args( $job, array( 'action' => '', 'nonce' => '', 'field' => 'nonce', 'data' => array(), 'progress' => '', 'status' => '', 'start' => '', 'done' => '', 'error' => '', 'verb' => '', 'reload' => true ) );
		$action = sanitize_key( (string) $job['action'] );
		if ( '' === $action ) {
			return array();
		}
		$data = array();
		foreach ( (array) $job['data'] as $k => $v ) {
			if ( is_scalar( $v ) ) {
				$data[ (string) $k ] = (string) $v;
			}
		}
		return array(
			'data-cvf-job'          => $action,
			'data-cvf-job-nonce'    => wp_create_nonce( '' !== (string) $job['nonce'] ? (string) $job['nonce'] : $action ),
			'data-cvf-job-field'    => 'nonce' !== $job['field'] ? sanitize_key( (string) $job['field'] ) : null,
			'data-cvf-job-data'     => $data ? wp_json_encode( $data ) : null,
			'data-cvf-job-progress' => '' !== (string) $job['progress'] ? sanitize_html_class( (string) $job['progress'] ) : null,
			'data-cvf-job-status'   => '' !== (string) $job['status'] ? sanitize_html_class( (string) $job['status'] ) : null,
			'data-cvf-job-start'    => '' !== self::text( $job['start'] ) ? self::text( $job['start'] ) : null,
			'data-cvf-job-done'     => '' !== self::text( $job['done'] ) ? self::text( $job['done'] ) : null,
			'data-cvf-job-error'    => '' !== self::text( $job['error'] ) ? self::text( $job['error'] ) : null,
			'data-cvf-job-verb'     => in_array( $job['verb'], array( 'scan', 'check', 'generate' ), true ) ? $job['verb'] : null,
			'data-cvf-job-reload'   => $job['reload'] ? null : '0',
		);
	}

	/**
	 * Echoes a button (see button_html()).
	 *
	 * @param array $button Button definition.
	 * @return void
	 */
	public static function button( array $button ) {
		self::html( self::button_html( $button ) );
	}

	/**
	 * A one-button POST form to admin-post.php (an action that changes something: "Change them to https://").
	 *
	 * @param array $args action (admin-post action), nonce (nonce action; default = action), fields (name => value),
	 *                    button (button definition; type submit is forced), class.
	 * @return string
	 */
	public static function post_button_html( array $args ) {
		$args   = wp_parse_args( $args, array( 'action' => '', 'nonce' => '', 'fields' => array(), 'button' => array(), 'class' => '' ) );
		$action = sanitize_key( (string) $args['action'] );
		if ( '' === $action ) {
			return '';
		}
		$nonce = '' !== (string) $args['nonce'] ? (string) $args['nonce'] : $action;
		$html  = '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="cvf-inline-form' . ( '' !== $args['class'] ? ' ' . esc_attr( (string) $args['class'] ) : '' ) . '">';
		$html .= '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( $nonce ) ) . '">';
		foreach ( (array) $args['fields'] as $name => $value ) {
			if ( is_scalar( $value ) ) {
				$html .= '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
			}
		}
		return $html . self::button_html( array_merge( (array) $args['button'], array( 'type' => 'submit' ) ) ) . '</form>';
	}

	/**
	 * Echoes post_button_html().
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function post_button( array $args ) {
		self::html( self::post_button_html( $args ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Page anatomy: page_open() → [notices] → subnav → view → page_close()
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Opens a checker page: <div class="wrap cvf-wrap">, the page header (logo, name, version · edition) and the intro.
	 * The group tabs of the Site Toolkit menu are printed above it by the family. Close with page_close().
	 *
	 * @param string $id   Catalog id (ssl, mediachecker, … ; 'sitechecker' for the Site Toolkit screens).
	 * @param array  $args version (shown only for separate plugins; Site Toolkit shows its version on Site health),
	 *                     edition ('Free'; 'Pro' automatically when Clearyvo Pro covers the checker),
	 *                     title (overrides the catalog name), intro (one sentence), class (extra wrap class),
	 *                     show_version (bool, force the version on/off).
	 * @return void
	 */
	public static function page_open( $id, array $args = array() ) {
		$args          = wp_parse_args( $args, array( 'version' => '', 'edition' => 'Free', 'title' => '', 'intro' => '', 'class' => '', 'show_version' => null ) );
		$cat           = WPSiteChecker_Family::catalog();
		$c             = isset( $cat[ $id ] ) ? $cat[ $id ] : array();
		self::$page_id = (string) $id;
		$title         = '' !== self::text( $args['title'] ) ? self::text( $args['title'] ) : ( isset( $c['name'] ) ? (string) $c['name'] : (string) $id );
		$edition       = self::text( $args['edition'] );
		if ( 'free' === strtolower( $edition ) ) {
			$edition = WPSiteChecker_Family::edition( (string) $id );
		}
		$version = self::text( $args['version'] );
		$show    = null === $args['show_version'] ? ! ( WPSiteChecker_Family::core_active() && ! empty( $c['module'] ) ) : (bool) $args['show_version'];
		if ( ! $show ) {
			$version = '';
		}
		echo '<div class="wrap cvf-wrap' . ( '' !== $args['class'] ? ' ' . esc_attr( self::text( $args['class'] ) ) : '' ) . '" data-cvf-page="' . esc_attr( (string) $id ) . '">';
		echo '<div class="cvf-header">';
		echo '<img class="cvf-header__logo" src="' . esc_url( WPSiteChecker_Family::logo_url( (string) $id ) ) . '" width="40" height="40" alt="">';
		echo '<h1 class="cvf-header__title">' . esc_html( $title );
		if ( '' !== $version || '' !== $edition ) {
			echo ' <span class="cvf-header__meta">';
			if ( '' !== $version ) {
				echo '<span class="cvf-header__version">' . esc_html( $version ) . '</span>';
			}
			if ( 'pro' === strtolower( $edition ) ) {
				echo '<span class="wpsc-pro-tag">Pro</span>';
			} elseif ( '' !== $edition ) {
				echo '<span class="cvf-header__edition">' . esc_html( $edition ) . '</span>';
			}
			echo '</span>';
		}
		echo '</h1></div>';
		self::intro( $args['intro'] );
		echo '<hr class="wp-header-end">';   // WordPress moves admin notices here: under the intro, above the views
		// Family 3.4.4: the WordPress.org review request of this checker, when it is the one that asks (rarely; see
		// WPSiteChecker_Family_Review). Under the header and the notices, above the sub-navigation, on every view.
		if ( class_exists( 'WPSiteChecker_Family_Review', false ) ) {
			WPSiteChecker_Family_Review::card( (string) $id );
		}
	}

	/**
	 * Closes page_open(): "More from Clearyvo" for separate plugins (nothing with Site Toolkit), then </div>.
	 *
	 * @param bool $promo Show the family's "More from Clearyvo" cards (separate plugins only).
	 * @return void
	 */
	public static function page_close( $promo = true ) {
		if ( $promo && '' !== self::$page_id && ! in_array( self::$page_id, array( 'sitechecker', 'storetoolkit' ), true ) ) {
			WPSiteChecker_Family::promo( self::$page_id );
		}
		self::support_line( self::$page_id );
		echo '</div>';
	}

	/**
	 * Family 3.8.6: "Question or problem? Ask in the support forum on WordPress.org." under the page of a free plugin
	 * that is in the directory (its catalog folder is in WPSiteChecker_Family::WPORG_LIVE). Pro add-ons are answered
	 * by email, never in that forum (directory rule).
	 *
	 * @param string $id Catalog id of the page.
	 * @return void
	 */
	public static function support_line( $id ) {
		$cat = class_exists( 'WPSiteChecker_Family', false ) ? WPSiteChecker_Family::catalog() : array();
		$c   = isset( $cat[ $id ] ) ? $cat[ $id ] : array();
		if ( empty( $c['folder'] ) || ! empty( $c['addon'] ) || ! empty( $c['core'] ) ) {
			return;
		}
		$live = (array) apply_filters( 'wpsitechecker_wporg_live', WPSiteChecker_Family::WPORG_LIVE );
		if ( ! in_array( $c['folder'], $live, true ) ) {
			return;
		}
		$url = 'https://wordpress.org/support/plugin/' . rawurlencode( (string) $c['folder'] ) . '/';
		echo '<p class="cvf-support-line" style="margin:24px 0 8px;color:#646970">' . esc_html__( 'Question or problem?', 'clearyvo-media-cleanup' ) . ' <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Ask in the support forum on WordPress.org', 'clearyvo-media-cleanup' ) . '</a></p>';
	}

	/**
	 * One-sentence description of the tool, shown under the page header.
	 *
	 * @param string $text Plain text.
	 * @return void
	 */
	public static function intro( $text ) {
		$text = self::text( $text );
		if ( '' !== $text ) {
			echo '<p class="cvf-intro">' . esc_html( $text ) . '</p>';
		}
	}

	/**
	 * A notice inside the page (after the header): success | warning | error | info.
	 *
	 * @param string   $text        Plain text.
	 * @param string   $type        success|warning|error|info.
	 * @param bool     $dismissible Dismiss button.
	 * @param string[] $list        Optional bullet list under the text.
	 * @return void
	 */
	public static function notice( $text, $type = 'success', $dismissible = true, array $list = array() ) {
		$type = in_array( $type, array( 'success', 'warning', 'error', 'info' ), true ) ? $type : 'info';
		echo '<div class="notice notice-' . esc_attr( $type ) . ( $dismissible ? ' is-dismissible' : '' ) . ' cvf-notice"><p>' . esc_html( self::text( $text ) ) . '</p>';
		if ( $list ) {
			echo '<ul class="cvf-notice__list">';
			foreach ( $list as $line ) {
				echo '<li>' . esc_html( self::text( $line ) ) . '</li>';
			}
			echo '</ul>';
		}
		echo '</div>';
	}

	/**
	 * Admin page slug of the current request.
	 *
	 * @return string
	 */
	public static function current_page_slug() {
		return isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing parameter.
	}

	/**
	 * The current view of a page with several views: the query value if it is one of $items, else the first item.
	 *
	 * @param array  $items   key => label (as passed to subnav()).
	 * @param string $param   Query parameter (default "view").
	 * @return string
	 */
	public static function current_view( array $items, $param = 'view' ) {
		$param = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $param );
		$v     = isset( $_GET[ $param ] ) ? sanitize_key( wp_unslash( $_GET[ $param ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing parameter.
		$keys  = array_map( 'strval', array_keys( $items ) );
		return in_array( $v, $keys, true ) ? $v : (string) reset( $keys );
	}

	/**
	 * URL of a view of the current page (or of another admin page).
	 *
	 * @param string $key   View key ('' = the page without a view).
	 * @param string $param Query parameter (default "view").
	 * @param array  $args  More query args.
	 * @param string $page  Page slug (default: the current page).
	 * @return string Unescaped URL.
	 */
	public static function section_url( $key, $param = 'view', array $args = array(), $page = '' ) {
		$page = '' !== $page ? sanitize_key( $page ) : self::current_page_slug();
		$q    = array( 'page' => $page );
		if ( '' !== (string) $key ) {
			$q[ preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $param ) ] = sanitize_key( (string) $key );
		}
		return add_query_arg( array_merge( $q, $args ), WPSiteChecker_Family::admin_url( 'admin.php' ) );
	}

	/**
	 * Sub-navigation of a checker's views (segmented control, second level under the group tabs). "Settings" is the
	 * last item and is named "Settings". Prints nothing for fewer than 2 items.
	 *
	 * @param array  $items   key => label, or key => array( 'label' => …, 'count' => int|null ).
	 * @param string $current Current key.
	 * @param string $param   Query parameter (default "view"; "tab" for checkers that keep tab=).
	 * @param string $label   Accessible name (default "<page title> views").
	 * @return void
	 */
	public static function subnav( array $items, $current, $param = 'view', $label = '' ) {
		if ( count( $items ) < 2 ) {
			return;
		}
		$label = '' !== self::text( $label ) ? self::text( $label ) : __( 'Views', 'clearyvo-media-cleanup' );
		echo '<nav class="cvf-subnav" aria-label="' . esc_attr( $label ) . '"><ul class="cvf-subnav__list">';
		foreach ( $items as $key => $item ) {
			$text  = is_array( $item ) ? self::text( isset( $item['label'] ) ? $item['label'] : '' ) : self::text( $item );
			$count = is_array( $item ) && isset( $item['count'] ) && is_numeric( $item['count'] ) ? (int) $item['count'] : null;
			$is    = (string) $key === (string) $current;
			echo '<li><a class="cvf-subnav__item' . ( $is ? ' is-current' : '' ) . '" href="' . esc_url( self::section_url( (string) $key, $param ) ) . '"' . ( $is ? ' aria-current="page"' : '' ) . '>' . esc_html( $text );
			if ( null !== $count ) {
				echo ' <span class="cvf-subnav__count">' . esc_html( self::num( $count ) ) . '</span>';
			}
			echo '</a></li>';
		}
		echo '</ul></nav>';
	}

	/**
	 * Heading of a block inside a view (h2).
	 *
	 * @param string $text  Plain text.
	 * @param string $id    Optional element id.
	 * @return void
	 */
	public static function heading( $text, $id = '' ) {
		echo '<h2 class="cvf-heading"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . esc_html( self::text( $text ) ) . '</h2>';
	}

	/**
	 * Opens a panel: the white box of a block that is not a results table (a fix, a set of facts). Close with
	 * panel_close().
	 *
	 * @param array $args title, text (one line under the title), id, tone (''|critical|warning|good: accent line).
	 * @return void
	 */
	public static function panel_open( array $args = array() ) {
		$args = wp_parse_args( $args, array( 'title' => '', 'text' => '', 'id' => '', 'tone' => '' ) );
		$id   = '' !== $args['id'] ? sanitize_html_class( (string) $args['id'] ) : self::uid( 'panel' );
		$tone = in_array( $args['tone'], self::$tones, true ) ? ' cvf-panel--' . $args['tone'] : '';
		$t    = self::text( $args['title'] );
		echo '<section class="cvf-panel' . esc_attr( $tone ) . '" id="' . esc_attr( $id ) . '"' . ( '' !== $t ? ' aria-labelledby="' . esc_attr( $id . '-t' ) . '"' : '' ) . '>';
		if ( '' !== $t ) {
			echo '<h2 class="cvf-panel__title" id="' . esc_attr( $id . '-t' ) . '">' . esc_html( $t ) . '</h2>';
		}
		if ( '' !== self::text( $args['text'] ) ) {
			echo '<p class="cvf-panel__text">' . esc_html( self::text( $args['text'] ) ) . '</p>';
		}
	}

	/**
	 * Closes panel_open().
	 *
	 * @return void
	 */
	public static function panel_close() {
		echo '</section>';
	}

	/**
	 * Key–value list (certificate details, settings in effect): a two-column table, labels as row headers.
	 *
	 * @param array $rows label => value. Value: plain text (line breaks are kept), null ("–"), or
	 *                    array( 'status' => label, 'tone' => tone ) for a status badge, or array( 'lines' => list of
	 *                    plain-text lines; the first one normal, the others as grey detail lines ), or
	 *                    array( 'html' => markup built from escaped parts ).
	 * @param array $args label (accessible name of the table).
	 * @return void
	 */
	public static function facts( array $rows, array $args = array() ) {
		$label = isset( $args['label'] ) ? self::text( $args['label'] ) : '';
		$html  = '<table class="cvf-facts"' . ( '' !== $label ? ' aria-label="' . esc_attr( $label ) . '"' : '' ) . '><tbody>';
		foreach ( $rows as $k => $v ) {
			if ( is_array( $v ) && isset( $v['status'] ) ) {
				$cell = self::status_badge_html( $v['status'], isset( $v['tone'] ) ? $v['tone'] : 'neutral' );
			} elseif ( is_array( $v ) && isset( $v['lines'] ) ) {
				$lines = array_values( array_filter( array_map( array( __CLASS__, 'text' ), (array) $v['lines'] ), 'strlen' ) );
				$cell  = $lines ? esc_html( array_shift( $lines ) ) : self::none_html();
				foreach ( $lines as $line ) {
					$cell .= '<span class="cvf-detail">' . esc_html( $line ) . '</span>';
				}
			} elseif ( is_array( $v ) && isset( $v['html'] ) ) {
				$cell = wp_kses( (string) $v['html'], self::allowed_html() );
			} elseif ( null === $v || '' === self::text( $v ) ) {
				$cell = self::none_html();
			} else {
				$cell = nl2br( esc_html( trim( self::text( $v ) ) ), false );
			}
			$html .= '<tr><th scope="row">' . esc_html( (string) $k ) . '</th><td>' . $cell . '</td></tr>';
		}
		self::html( $html . '</tbody></table>' );
	}

	/**
	 * "–" for no data, with a screen-reader text.
	 *
	 * @param string $sr Screen-reader text (default "No data yet").
	 * @return string
	 */
	public static function none_html( $sr = '' ) {
		$sr = '' !== self::text( $sr ) ? self::text( $sr ) : __( 'No data yet', 'clearyvo-media-cleanup' );
		return '<span class="cvf-none"><span aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html( $sr ) . '</span></span>';
	}

	/**
	 * Preview cell content (family 3.4, media-preview): a lazy-loaded 72×54 thumbnail, linked to the full file in a
	 * new tab. Put it in a column whose th and td carry `cvf-thumb-col` (table_head( array( 'preview' =>
	 * array( 'label' => 'Preview', 'class' => 'cvf-thumb-col' ) ) )). No src: "–" with a screen-reader text.
	 *
	 * @param array $args src (image URL; '' = no preview), href (link target; '' = no link), label (what the
	 *                    picture is, for screen readers, e.g. the file name), none (screen-reader text of "–").
	 * @return string
	 */
	public static function thumb_html( array $args ) {
		$args = wp_parse_args( $args, array( 'src' => '', 'href' => '', 'label' => '', 'none' => __( 'No preview', 'clearyvo-media-cleanup' ) ) );
		$src  = (string) $args['src'];
		if ( '' === $src ) {
			return self::none_html( $args['none'] );
		}
		$label = self::text( $args['label'] );
		if ( '' === (string) $args['href'] ) {
			return '<img class="cvf-thumb" src="' . esc_url( $src ) . '" alt="' . esc_attr( $label ) . '" loading="lazy" decoding="async" width="72" height="54">';
		}
		/* translators: %s: file name or description of the picture. */
		$sr = '' !== $label ? sprintf( __( 'Open %s', 'clearyvo-media-cleanup' ), $label ) : __( 'Open the file', 'clearyvo-media-cleanup' );
		return '<a class="cvf-thumb-link" href="' . esc_url( (string) $args['href'] ) . '" target="_blank" rel="noopener"><img class="cvf-thumb" src="' . esc_url( $src ) . '" alt="" loading="lazy" decoding="async" width="72" height="54"><span class="screen-reader-text">' . esc_html( $sr . ' ' . __( '(opens in a new tab)', 'clearyvo-media-cleanup' ) ) . '</span></a>';
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Cards and score
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Score tone: good (>= 90), fair (>= 60), poor (< 60) or none (null). High = good, everywhere.
	 *
	 * @param int|float|null $score Score 0-100.
	 * @return string good|fair|poor|none
	 */
	public static function score_tone( $score ) {
		if ( null === $score || '' === $score || ! is_numeric( $score ) ) {
			return 'none';
		}
		if ( $score >= 90 ) {
			return 'good';
		}
		return $score >= 60 ? 'fair' : 'poor';
	}

	/**
	 * Colour of a score tone (the accent colours of the kit), for drawings that cannot use the CSS classes.
	 *
	 * @param int|float|null $score Score.
	 * @return string Hex colour.
	 */
	public static function score_color( $score ) {
		$m = array( 'good' => '#00a32a', 'fair' => '#dba617', 'poor' => '#d63638', 'none' => '#a7aaad' );
		return $m[ self::score_tone( $score ) ];
	}

	/**
	 * Word of a score tone: Good / Fair / Poor / Not scored yet.
	 *
	 * @param int|float|null $score Score.
	 * @return string
	 */
	public static function score_word( $score ) {
		$m = array( 'good' => __( 'Good', 'clearyvo-media-cleanup' ), 'fair' => __( 'Fair', 'clearyvo-media-cleanup' ), 'poor' => __( 'Poor', 'clearyvo-media-cleanup' ), 'none' => __( 'Not scored yet', 'clearyvo-media-cleanup' ) );
		return $m[ self::score_tone( $score ) ];
	}

	/**
	 * Score markup: "87/100" coloured by tone (with screen-reader text), or "–".
	 *
	 * @param int|float|null $score Score 0-100 or null (not scored).
	 * @return string
	 */
	public static function score_html( $score ) {
		if ( null === $score || '' === $score || ! is_numeric( $score ) ) {
			return '<span class="cvf-score cvf-score--none">' . self::none_html( __( 'Not scored yet', 'clearyvo-media-cleanup' ) ) . '</span>';
		}
		$score = (int) max( 0, min( 100, round( (float) $score ) ) );
		/* translators: %d: score from 0 to 100. */
		$sr = sprintf( __( 'Score: %d out of 100', 'clearyvo-media-cleanup' ), $score );
		return '<span class="cvf-score cvf-score--' . esc_attr( self::score_tone( $score ) ) . '"><span aria-hidden="true">' . (int) $score . '<small>/100</small></span><span class="screen-reader-text">' . esc_html( $sr ) . '</span></span>';
	}

	/**
	 * Echoes a score.
	 *
	 * @param int|float|null $score Score.
	 * @return void
	 */
	public static function score( $score ) {
		self::html( self::score_html( $score ) );
	}

	/**
	 * Summary cards row (max 6; the Score card first). Echoes.
	 *
	 * Each card: label (required), value (int|float|string|null; null = "–"), tone (score|critical|warning|notice|
	 * good|neutral), url (whole card is a link), hint (small grey line), key (data-cvf-card attribute for scripts).
	 *
	 * @param array $cards Cards.
	 * @return void
	 */
	public static function cards( array $cards ) {
		self::html( self::cards_html( $cards ) );
	}

	/**
	 * Cards markup (see cards()).
	 *
	 * @param array $cards Cards.
	 * @return string
	 */
	public static function cards_html( array $cards ) {
		$html = '';
		foreach ( array_slice( $cards, 0, 6 ) as $card ) {
			if ( ! is_array( $card ) ) {
				continue;
			}
			$label = self::text( isset( $card['label'] ) ? $card['label'] : '' );
			$value = isset( $card['value'] ) ? $card['value'] : null;
			$tone  = isset( $card['tone'] ) ? (string) $card['tone'] : 'neutral';
			if ( 'score' === $tone ) {
				$st         = self::score_tone( $value );
				$tone_class = array( 'good' => 'good', 'fair' => 'warning', 'poor' => 'critical', 'none' => 'neutral' )[ $st ];
				$value_html = self::score_html( is_numeric( $value ) ? $value : null );
			} else {
				$tone_class = in_array( $tone, self::$tones, true ) ? $tone : 'neutral';
				if ( null === $value || '' === $value || is_bool( $value ) ) {
					$tone_class = 'neutral';
					$value_html = self::none_html();
				} elseif ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && is_numeric( $value ) ) ) {
					if ( 0.0 === (float) $value && in_array( $tone_class, array( 'critical', 'warning', 'notice' ), true ) ) {
						$tone_class = 'neutral';   // nothing to report: no alarm colour
					}
					$value_html = esc_html( self::num( $value ) );
				} else {
					$value_html = esc_html( self::text( $value ) );
				}
			}
			$hint  = self::text( isset( $card['hint'] ) ? $card['hint'] : '' );
			$url   = self::text( isset( $card['url'] ) ? $card['url'] : '' );
			$key   = isset( $card['key'] ) ? sanitize_key( self::text( $card['key'] ) ) : '';
			$tag   = '' !== $url ? 'a' : 'div';
			$attrs = array(
				'class'       => 'cvf-card cvf-card--' . $tone_class . ( '' !== $url ? ' cvf-card--link' : '' ),
				'href'        => '' !== $url ? $url : null,
				'data-cvf-card' => '' !== $key ? $key : null,
			);
			$inner = '<span class="cvf-card__value">' . $value_html . '</span><span class="cvf-card__label">' . esc_html( $label ) . '</span>';
			if ( '' !== $hint ) {
				$inner .= '<span class="cvf-card__hint">' . esc_html( $hint ) . '</span>';
			}
			$html .= '<' . $tag . self::attrs( $attrs ) . '>' . $inner . '</' . $tag . '>';
		}
		return '' === $html ? '' : '<div class="cvf-cards">' . $html . '</div>';
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Action bar, status line, progress
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * "Last scanned 3 mins ago" / "Not scanned yet" (verbs: scan | check | generate).
	 *
	 * @param int|null $timestamp Timestamp of the last run (null/0 = never).
	 * @param string   $verb      scan|check|generate.
	 * @return string Plain text.
	 */
	public static function last_run_text( $timestamp, $verb = 'scan' ) {
		$timestamp = is_numeric( $timestamp ) ? (int) $timestamp : 0;
		if ( $timestamp <= 0 ) {
			if ( 'check' === $verb ) {
				return __( 'Not checked yet', 'clearyvo-media-cleanup' );
			}
			return 'generate' === $verb ? __( 'Not generated yet', 'clearyvo-media-cleanup' ) : __( 'Not scanned yet', 'clearyvo-media-cleanup' );
		}
		$ago = WPSiteChecker_Family::ago( $timestamp );
		if ( 'check' === $verb ) {
			/* translators: %s: time span, e.g. "3 mins". */
			return sprintf( __( 'Last checked %s ago', 'clearyvo-media-cleanup' ), $ago );
		}
		if ( 'generate' === $verb ) {
			/* translators: %s: time span, e.g. "3 mins". */
			return sprintf( __( 'Last generated %s ago', 'clearyvo-media-cleanup' ), $ago );
		}
		/* translators: %s: time span, e.g. "3 mins". */
		return sprintf( __( 'Last scanned %s ago', 'clearyvo-media-cleanup' ), $ago );
	}

	/**
	 * "Scanning… 12 of 80" / "Checking… 3 of 10" / "Generating… 1 of 4".
	 *
	 * @param int    $done  Done.
	 * @param int    $total Total.
	 * @param string $verb  scan|check|generate.
	 * @return string Plain text.
	 */
	public static function running_text( $done, $total, $verb = 'scan' ) {
		$a = self::num( max( 0, (int) $done ) );
		$b = self::num( max( 0, (int) $total ) );
		if ( 'check' === $verb ) {
			/* translators: 1: items done, 2: total items. */
			return sprintf( __( 'Checking… %1$s of %2$s', 'clearyvo-media-cleanup' ), $a, $b );
		}
		if ( 'generate' === $verb ) {
			/* translators: 1: items done, 2: total items. */
			return sprintf( __( 'Generating… %1$s of %2$s', 'clearyvo-media-cleanup' ), $a, $b );
		}
		/* translators: 1: items done, 2: total items. */
		return sprintf( __( 'Scanning… %1$s of %2$s', 'clearyvo-media-cleanup' ), $a, $b );
	}

	/**
	 * Action bar: the main button(s), a status line and an optional progress bar.
	 *
	 * Args: buttons (button definitions, ONE primary), status (plain text), status_id, note (second, smaller line),
	 * progress (id of a progress bar rendered below, or ''), busy (text shown with a running progress bar while the
	 * form is submitted, for actions that take a while without AJAX), form (array( action => admin-post action or
	 * URL, method => post|get, nonce => nonce action, hidden => name => value, id => form id: fields elsewhere on the
	 * page join it with form="<id>", e.g. the checkboxes of a table) ): wraps the buttons in a form (submit buttons
	 * need 'type' => 'submit'), extra (callable that echoes more controls), id. Buttons with a 'job' (AJAX job,
	 * see job_attrs()) drive this bar's progress bar and status line.
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function action_bar( array $args ) {
		$args = wp_parse_args( $args, array( 'buttons' => array(), 'status' => '', 'status_id' => '', 'note' => '', 'progress' => '', 'busy' => '', 'form' => null, 'extra' => null, 'id' => '' ) );
		$form = null;
		if ( is_array( $args['form'] ) ) {
			$form = wp_parse_args( $args['form'], array( 'action' => admin_url( 'admin-post.php' ), 'method' => 'post', 'nonce' => '', 'hidden' => array(), 'id' => '' ) );
			if ( ! preg_match( '#^(https?:)?/#', (string) $form['action'] ) && false === strpos( (string) $form['action'], '.php' ) ) {
				// An admin-post action name: post to admin-post.php with action=<name>.
				$form['hidden'] = array_merge( array( 'action' => (string) $form['action'] ), (array) $form['hidden'] );
				$form['action'] = admin_url( 'admin-post.php' );
			}
		}
		$has_job = false;
		foreach ( (array) $args['buttons'] as $b ) {
			$has_job = $has_job || ( is_array( $b ) && ! empty( $b['job'] ) && is_array( $b['job'] ) );
		}
		$progress  = '' !== (string) $args['progress'] ? sanitize_html_class( (string) $args['progress'] ) : ( '' !== self::text( $args['busy'] ) || $has_job ? self::uid( 'progress' ) : '' );
		$status_id = '' !== $args['status_id'] ? sanitize_html_class( (string) $args['status_id'] ) : self::uid( 'status' );
		$buttons   = '';
		foreach ( (array) $args['buttons'] as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			if ( ! empty( $b['job'] ) && is_array( $b['job'] ) ) {
				// A job button drives this bar's progress and status line unless it names others.
				$b['job'] += array( 'progress' => '', 'status' => '' );
				$b['job']['progress'] = '' !== (string) $b['job']['progress'] ? $b['job']['progress'] : $progress;
				$b['job']['status']   = '' !== (string) $b['job']['status'] ? $b['job']['status'] : $status_id;
			}
			$buttons .= self::button_html( $b );
		}
		WPSiteChecker_Family::out( '<div class="cvf-action-bar"' . self::attrs( array( 'id' => '' !== $args['id'] ? $args['id'] : null ) ) . '>' );
		echo '<div class="cvf-action-bar__main">';
		if ( $form ) {
			echo '<form class="cvf-action-bar__form" method="' . esc_attr( 'get' === $form['method'] ? 'get' : 'post' ) . '" action="' . esc_url( $form['action'] ) . '"' . ( '' !== self::text( $form['id'] ) ? ' id="' . esc_attr( self::text( $form['id'] ) ) . '"' : '' ) . ( '' !== self::text( $args['busy'] ) ? ' data-cvf-busy="' . esc_attr( self::text( $args['busy'] ) ) . '" data-cvf-progress="' . esc_attr( $progress ) . '" data-cvf-status="' . esc_attr( $status_id ) . '"' : '' ) . '>';
			foreach ( (array) $form['hidden'] as $name => $value ) {
				if ( is_scalar( $value ) ) {
					echo '<input type="hidden" name="' . esc_attr( (string) $name ) . '" value="' . esc_attr( (string) $value ) . '">';
				}
			}
			if ( '' !== (string) $form['nonce'] ) {
				echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( (string) $form['nonce'] ) ) . '">';
			}
		}
		echo '<span class="cvf-action-bar__buttons">';
		self::html( $buttons );
		echo '</span>';
		if ( $form ) {
			echo '</form>';
		}
		if ( is_callable( $args['extra'] ) ) {
			echo '<div class="cvf-action-bar__extra">';
			call_user_func( $args['extra'] );
			echo '</div>';
		}
		echo '<div class="cvf-action-bar__text"><p class="cvf-action-bar__status" id="' . esc_attr( $status_id ) . '" role="status" aria-live="polite">' . esc_html( self::text( $args['status'] ) ) . '</p>';
		if ( '' !== self::text( $args['note'] ) ) {
			echo '<p class="cvf-action-bar__note">' . esc_html( self::text( $args['note'] ) ) . '</p>';
		}
		echo '</div></div>';
		if ( '' !== $progress ) {
			self::progress( $progress );
		}
		echo '</div>';
	}

	/**
	 * Progress bar placeholder, hidden until a script starts it: WPSiteCheckerUI.progress( id ).update( done, total, text ).
	 *
	 * @param string $id   Element id.
	 * @param array  $args label (accessible name, default "Progress"), visible (bool).
	 * @return void
	 */
	public static function progress( $id, array $args = array() ) {
		$label = isset( $args['label'] ) ? self::text( $args['label'] ) : __( 'Progress', 'clearyvo-media-cleanup' );
		$id    = sanitize_html_class( (string) $id );
		echo '<div class="cvf-progress" id="' . esc_attr( $id ) . '" data-cvf-progress' . ( empty( $args['visible'] ) ? ' hidden' : '' ) . '>';
		echo '<div class="cvf-progress__track" role="progressbar" aria-label="' . esc_attr( $label ) . '" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><div class="cvf-progress__bar"></div></div>';
		echo '<p class="cvf-progress__text" aria-live="polite"></p>';
		echo '</div>';
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Filter bar, tables, pagination
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Query args of the current request worth keeping in links and forms (scalars only).
	 *
	 * @param array $drop Names to drop.
	 * @return array name => value (sanitized text).
	 */
	private static function kept_query_args( array $drop ) {
		$drop = array_merge( $drop, array( 'paged', '_wpnonce', '_wp_http_referer', 'action', 'action2', 'settings-updated' ), wp_removable_query_args() );
		$kept = array();
		// Family 3.7.5: names through sanitize_key() (a name it would change is dropped), values unslashed and sanitised one by one.
		foreach ( array_keys( (array) $_GET ) as $raw ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- re-emits the current view's query args (sanitized) in GET links and forms.
			$name = sanitize_key( (string) $raw );
			if ( '' === $name || (string) $raw !== $name || in_array( $name, $drop, true ) ) {
				continue;
			}
			if ( ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				continue;
			}
			$kept[ $name ] = sanitize_text_field( wp_unslash( $_GET[ $name ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		}
		return $kept;
	}

	/**
	 * URL of the current page without the given filters (and without paged).
	 *
	 * @param array $names Filter parameter names.
	 * @return string Unescaped URL.
	 */
	public static function clear_filters_url( array $names ) {
		return add_query_arg( self::kept_query_args( $names ), WPSiteChecker_Family::admin_url( 'admin.php' ) );
	}

	/**
	 * A filter value from the query string, if it is one of the allowed values ('' otherwise).
	 *
	 * @param string $name    Parameter.
	 * @param array  $allowed Allowed values (empty: any text).
	 * @return string
	 */
	public static function filter_value( $name, array $allowed = array() ) {
		$name = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $name );
		$v    = isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter parameter.
		if ( $allowed ) {
			return in_array( $v, array_map( 'strval', $allowed ), true ) ? $v : '';
		}
		return $v;
	}

	/**
	 * Filter row: selects → search → Export CSV (end). Applied instantly by ui.js (no Filter button).
	 *
	 * Args: filters (list of array( name, label, options => value => label, value )), checks (family 3.3: list of
	 * checkboxes array( name, label, value => '1', checked, id, local ): server mode sends name=value when ticked;
	 * client mode keeps rows whose data-<name> has the value; local => true = only printed in the bar, for the
	 * checker's own script, nothing sent), search (array( name => 's', label, placeholder, value ) or null), export_url (URL; '' = disabled "Export CSV" with title "Run a scan first";
	 * null = no button), export_title, mode (server: GET form submitted on change | client: rows of target filtered
	 * by data-* attributes and text), target (client: CSS selector of the table), id, label.
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function filter_bar( array $args ) {
		$args   = wp_parse_args(
			$args,
			array(
				'filters'      => array(),
				'checks'       => array(),
				'search'       => null,
				'export_url'   => null,
				'export_label' => __( 'Export CSV', 'clearyvo-media-cleanup' ),
				'export_title' => __( 'Run a scan first', 'clearyvo-media-cleanup' ),
				'mode'         => 'server',
				'target'       => '',
				'id'           => '',
				'label'        => __( 'Filter results', 'clearyvo-media-cleanup' ),
			)
		);
		$client = 'client' === $args['mode'];
		$names  = array();
		$active = false;
		$id     = '' !== $args['id'] ? sanitize_html_class( (string) $args['id'] ) : self::uid( 'filter' );
		$form_attrs = self::attrs(
			array(
				'id'              => $id,
				'class'           => 'cvf-filter-bar',
				'method'          => 'get',
				'action'          => $client ? null : WPSiteChecker_Family::admin_url( 'admin.php' ),
				'role'            => 'search',
				'aria-label'      => self::text( $args['label'] ),
				'data-cvf-filter' => $client ? 'client' : 'server',
				'data-target'     => $client ? self::text( $args['target'] ) : null,
			)
		);
		WPSiteChecker_Family::out( '<form' . $form_attrs . '>' );
		foreach ( (array) $args['filters'] as $f ) {
			if ( ! is_array( $f ) || empty( $f['name'] ) ) {
				continue;
			}
			$name    = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $f['name'] );
			$value   = isset( $f['value'] ) ? self::text( $f['value'] ) : '';
			$fid     = $id . '-' . $name;
			$names[] = $name;
			$active  = $active || '' !== $value;
			echo '<div class="cvf-filter-bar__field"><label class="screen-reader-text" for="' . esc_attr( $fid ) . '">' . esc_html( self::text( isset( $f['label'] ) ? $f['label'] : $name ) ) . '</label>';
			echo '<select id="' . esc_attr( $fid ) . '" name="' . esc_attr( $name ) . '" data-filter="' . esc_attr( $name ) . '">';
			foreach ( (array) ( isset( $f['options'] ) ? $f['options'] : array() ) as $ov => $ol ) {
				echo '<option value="' . esc_attr( (string) $ov ) . '"' . selected( $value, (string) $ov, false ) . '>' . esc_html( self::text( $ol ) ) . '</option>';
			}
			echo '</select></div>';
		}
		foreach ( (array) $args['checks'] as $c ) {
			if ( ! is_array( $c ) || ( empty( $c['name'] ) && empty( $c['local'] ) ) ) {
				continue;
			}
			$c     = wp_parse_args( $c, array( 'name' => '', 'label' => '', 'value' => '1', 'checked' => false, 'id' => '', 'local' => false ) );
			$name  = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $c['name'] );
			$cid   = '' !== self::text( $c['id'] ) ? sanitize_html_class( self::text( $c['id'] ) ) : $id . '-' . ( '' !== $name ? $name : self::uid( 'check' ) );
			$on    = ! empty( $c['checked'] );
			$attrs = array(
				'type'              => 'checkbox',
				'id'                => $cid,
				'name'              => $c['local'] ? null : $name,
				'value'             => $c['local'] ? null : self::text( $c['value'] ),
				'data-filter-check' => $c['local'] ? null : $name,
			);
			if ( ! $c['local'] ) {
				$names[] = $name;
				$active  = $active || $on;
			}
			WPSiteChecker_Family::out( '<div class="cvf-filter-bar__field cvf-filter-bar__check"><label for="' . esc_attr( $cid ) . '"><input' . self::attrs( $attrs ) . checked( $on, true, false ) . '> ' . esc_html( self::text( $c['label'] ) ) . '</label></div>' );
		}
		if ( is_array( $args['search'] ) ) {
			$s       = wp_parse_args( $args['search'], array( 'name' => 's', 'label' => __( 'Search', 'clearyvo-media-cleanup' ), 'placeholder' => __( 'Search…', 'clearyvo-media-cleanup' ), 'value' => '' ) );
			$name    = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $s['name'] );
			$names[] = $name;
			$value   = self::text( $s['value'] );
			$active  = $active || '' !== $value;
			echo '<div class="cvf-filter-bar__field cvf-filter-bar__search"><label class="screen-reader-text" for="' . esc_attr( $id . '-' . $name ) . '">' . esc_html( self::text( $s['label'] ) ) . '</label>';
			echo '<input type="search" id="' . esc_attr( $id . '-' . $name ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( self::text( $s['placeholder'] ) ) . '" data-filter-search></div>';
		}
		if ( $client ) {
			echo '<p class="cvf-filter-bar__count" aria-live="polite" data-filter-count></p>';
		} else {
			foreach ( self::kept_query_args( $names ) as $name => $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
			}
			echo '<button type="submit" class="button cvf-sr-submit">' . esc_html__( 'Apply filters', 'clearyvo-media-cleanup' ) . '</button>';
			if ( $active ) {
				echo '<a class="cvf-filter-bar__clear" href="' . esc_url( self::clear_filters_url( $names ) ) . '">' . esc_html__( 'Clear filters', 'clearyvo-media-cleanup' ) . '</a>';
			}
		}
		if ( null !== $args['export_url'] ) {
			echo '<div class="cvf-filter-bar__end">';
			if ( '' === (string) $args['export_url'] ) {
				self::button( array( 'label' => $args['export_label'], 'disabled' => true, 'title' => $args['export_title'], 'class' => 'cvf-export', 'attrs' => array( 'aria-describedby' => $id . '-export-why' ) ) );
				echo '<span class="screen-reader-text" id="' . esc_attr( $id . '-export-why' ) . '">' . esc_html( self::text( $args['export_title'] ) ) . '</span>';
			} else {
				self::button( array( 'label' => $args['export_label'], 'url' => $args['export_url'], 'class' => 'cvf-export' ) );
			}
			echo '</div>';
		}
		echo '</form>';
		if ( $client ) {
			echo '<div class="cvf-filter-nomatch" data-filter-nomatch="' . esc_attr( $id ) . '" hidden>';
			self::empty_filtered( '#' );
			echo '</div>';
		}
	}

	/**
	 * Opens a horizontally scrollable table region (and the <table>, unless 'table' => false).
	 *
	 * Args: id (table id), class (table classes; default "widefat striped"), label (accessible name of the region,
	 * default "Results"), caption (visually hidden caption), table (bool).
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function table_open( array $args = array() ) {
		$args = wp_parse_args( $args, array( 'id' => '', 'class' => 'widefat striped', 'label' => __( 'Results', 'clearyvo-media-cleanup' ), 'caption' => '', 'table' => true ) );
		echo '<div class="cvf-table-scroll" role="region" tabindex="0" aria-label="' . esc_attr( self::text( $args['label'] ) ) . '">';
		if ( $args['table'] ) {
			echo '<table class="' . esc_attr( trim( self::text( $args['class'] ) . ' cvf-table' ) ) . '"' . ( '' !== $args['id'] ? ' id="' . esc_attr( $args['id'] ) . '"' : '' ) . '>';
			if ( '' !== self::text( $args['caption'] ) ) {
				echo '<caption class="screen-reader-text">' . esc_html( self::text( $args['caption'] ) ) . '</caption>';
			}
		}
	}

	/**
	 * Closes table_open().
	 *
	 * @param bool $table Whether table_open() printed a <table>.
	 * @return void
	 */
	public static function table_close( $table = true ) {
		echo $table ? '</table></div>' : '</div>';
	}

	/**
	 * Header row of a results table: label => column class (column-severity, column-status, column-actions…).
	 *
	 * @param array $columns key => label, or key => array( 'label' => …, 'class' => … ). Keys become column-<key>.
	 * @return void
	 */
	public static function table_head( array $columns ) {
		echo '<thead><tr>';
		foreach ( $columns as $key => $c ) {
			$label = is_array( $c ) ? self::text( isset( $c['label'] ) ? $c['label'] : '' ) : self::text( $c );
			$class = 'column-' . sanitize_html_class( (string) $key ) . ( is_array( $c ) && ! empty( $c['class'] ) ? ' ' . self::text( $c['class'] ) : '' );
			echo '<th scope="col" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</th>';
		}
		echo '</tr></thead>';
	}

	/**
	 * Current page number from the query string.
	 *
	 * @param string $param Parameter name (default "paged").
	 * @return int >= 1
	 */
	public static function current_page_num( $param = 'paged' ) {
		$param = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $param );
		return isset( $_GET[ $param ] ) ? max( 1, absint( wp_unslash( $_GET[ $param ] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging parameter.
	}

	/**
	 * Pagination in WordPress tablenav style; prints nothing for a single page. Call it above (which => top) AND below
	 * (which => bottom) the table.
	 *
	 * Args: total (items), per_page, current (default from query), param ('paged'), which (top|bottom), class (extra
	 * classes of the <nav>, e.g. for an add-on that listens to page changes), id. The <nav> carries
	 * data-cvf-pagination="<which>"; the filter wpsitechecker_ui_pagination_class changes its classes.
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function pagination( array $args ) {
		$args  = wp_parse_args( $args, array( 'total' => 0, 'per_page' => 20, 'current' => null, 'param' => 'paged', 'which' => 'top', 'class' => '', 'id' => '' ) );
		$param = preg_replace( '/[^a-zA-Z0-9_-]/', '', (string) $args['param'] );
		$total = max( 0, (int) $args['total'] );
		$pages = (int) ceil( $total / max( 1, (int) $args['per_page'] ) );
		if ( $pages < 2 ) {
			return;
		}
		$current = min( null === $args['current'] ? self::current_page_num( $param ) : max( 1, (int) $args['current'] ), $pages );
		$base    = add_query_arg( self::kept_query_args( array( $param ) ), WPSiteChecker_Family::admin_url( 'admin.php' ) );
		$links   = paginate_links(
			array(
				'base'      => add_query_arg( $param, '%#%', $base ),
				'format'    => '',
				'total'     => $pages,
				'current'   => $current,
				'mid_size'  => 1,
				'end_size'  => 1,
				'prev_text' => '<span class="screen-reader-text">' . esc_html__( 'Previous page', 'clearyvo-media-cleanup' ) . '</span><span aria-hidden="true">‹</span>',
				'next_text' => '<span class="screen-reader-text">' . esc_html__( 'Next page', 'clearyvo-media-cleanup' ) . '</span><span aria-hidden="true">›</span>',
			)
		);
		$which = 'bottom' === $args['which'] ? 'bottom' : 'top';
		/* translators: %s: number of items. */
		$count = sprintf( _n( '%s item', '%s items', $total, 'clearyvo-media-cleanup' ), self::num( $total ) );
		$class = trim( 'cvf-pagination cvf-pagination--' . $which . ' ' . implode( ' ', array_map( 'sanitize_html_class', preg_split( '/\s+/', self::text( $args['class'] ), -1, PREG_SPLIT_NO_EMPTY ) ) ) );
		/**
		 * Classes of a kit pagination <nav> (family 3.3).
		 *
		 * @param string $class Classes.
		 * @param array  $args  pagination() args.
		 */
		$class = (string) apply_filters( 'wpsitechecker_ui_pagination_class', $class, $args );
		echo '<nav class="' . esc_attr( $class ) . '" data-cvf-pagination="' . esc_attr( $which ) . '"' . ( '' !== self::text( $args['id'] ) ? ' id="' . esc_attr( self::text( $args['id'] ) ) . '"' : '' ) . ' aria-label="' . esc_attr( 'bottom' === $which ? __( 'Pages (bottom)', 'clearyvo-media-cleanup' ) : __( 'Pages (top)', 'clearyvo-media-cleanup' ) ) . '">';
		echo '<span class="displaying-num">' . esc_html( $count ) . '</span>';
		echo '<span class="pagination-links">' . wp_kses_post( (string) $links ) . '</span></nav>';
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Badges
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Severity labels: the only four severity words of the family.
	 *
	 * @return array
	 */
	public static function severity_labels() {
		return array(
			'critical' => __( 'Critical', 'clearyvo-media-cleanup' ),
			'warning'  => __( 'Warning', 'clearyvo-media-cleanup' ),
			'notice'   => __( 'Notice', 'clearyvo-media-cleanup' ),
			'ok'       => __( 'OK', 'clearyvo-media-cleanup' ),
		);
	}

	/**
	 * Severity key from the older words of the checkers: bad/problem/error/high → critical, warn/medium → warning,
	 * info/low/tip → notice, good/pass/ok → ok.
	 *
	 * @param string $word Word.
	 * @return string critical|warning|notice|ok
	 */
	public static function severity_of( $word ) {
		$w   = strtolower( self::text( $word ) );
		$map = array( 'bad' => 'critical', 'problem' => 'critical', 'error' => 'critical', 'high' => 'critical', 'fail' => 'critical', 'warn' => 'warning', 'medium' => 'warning', 'info' => 'notice', 'low' => 'notice', 'tip' => 'notice', 'good' => 'ok', 'pass' => 'ok', 'success' => 'ok' );
		$w   = isset( $map[ $w ] ) ? $map[ $w ] : $w;
		return isset( self::severity_labels()[ $w ] ) ? $w : 'notice';
	}

	/**
	 * Severity badge markup (Critical / Warning / Notice / OK; older words are mapped with severity_of()).
	 *
	 * @param string $severity Severity.
	 * @return string
	 */
	public static function severity_badge_html( $severity ) {
		$s = self::severity_of( $severity );
		return '<span class="cvf-badge cvf-badge--' . esc_attr( $s ) . '">' . esc_html( self::severity_labels()[ $s ] ) . '</span>';
	}

	/**
	 * Echoes a severity badge.
	 *
	 * @param string $severity Severity.
	 * @return void
	 */
	public static function severity_badge( $severity ) {
		self::html( self::severity_badge_html( $severity ) );
	}

	/**
	 * Status badge markup: an outlined pill for any other state word (On, Off, Sent, Broken, Redirects, Not reachable…).
	 * It goes into a Status column, never into the Severity column.
	 *
	 * @param string $label Label.
	 * @param string $tone  critical|warning|notice|good|neutral.
	 * @return string
	 */
	public static function status_badge_html( $label, $tone = 'neutral' ) {
		$tone = in_array( $tone, self::$tones, true ) ? $tone : 'neutral';
		return '<span class="cvf-status cvf-status--' . esc_attr( $tone ) . '">' . esc_html( self::text( $label ) ) . '</span>';
	}

	/**
	 * Echoes a status badge.
	 *
	 * @param string $label Label.
	 * @param string $tone  Tone.
	 * @return void
	 */
	public static function status_badge( $label, $tone = 'neutral' ) {
		self::html( self::status_badge_html( $label, $tone ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Empty states
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Empty state box. Args: title, text (plain), action (button definition, list of them, or markup filtered with
	 * allowed_html()), class.
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function empty_state( array $args ) {
		self::html( self::empty_state_html( $args ) );
	}

	/**
	 * Empty state markup (see empty_state()).
	 *
	 * @param array $args Args.
	 * @return string
	 */
	public static function empty_state_html( array $args ) {
		$args   = wp_parse_args( $args, array( 'title' => '', 'text' => '', 'action' => '', 'class' => '' ) );
		$action = '';
		if ( is_array( $args['action'] ) ) {
			$list = isset( $args['action']['label'] ) ? array( $args['action'] ) : $args['action'];
			foreach ( $list as $b ) {
				if ( is_array( $b ) ) {
					$action .= self::button_html( $b );
				}
			}
		} elseif ( is_string( $args['action'] ) ) {
			$action = wp_kses( $args['action'], self::allowed_html() );
		}
		$html = '<div class="cvf-empty' . ( '' !== $args['class'] ? ' ' . esc_attr( self::text( $args['class'] ) ) : '' ) . '">';
		if ( '' !== self::text( $args['title'] ) ) {
			$html .= '<p class="cvf-empty__title">' . esc_html( self::text( $args['title'] ) ) . '</p>';
		}
		if ( '' !== self::text( $args['text'] ) ) {
			$html .= '<p class="cvf-empty__text">' . esc_html( self::text( $args['text'] ) ) . '</p>';
		}
		if ( '' !== $action ) {
			$html .= '<div class="cvf-empty__action">' . $action . '</div>';
		}
		return $html . '</div>';
	}

	/**
	 * Empty state 1 – never run: "Not scanned yet" / "Not checked yet" / "Not generated yet".
	 *
	 * @param string            $tool_name    Tool name.
	 * @param string            $button_label Primary button label, e.g. "Check SSL".
	 * @param string            $verb         scan|check|generate.
	 * @param array|string|null $action       Optional button definition (see empty_state()).
	 * @return void
	 */
	public static function empty_not_run( $tool_name, $button_label, $verb = 'scan', $action = null ) {
		if ( 'check' === $verb ) {
			$title = __( 'Not checked yet', 'clearyvo-media-cleanup' );
			/* translators: 1: tool name, 2: button label. */
			$text = __( '%1$s hasn’t checked this site yet. Click “%2$s” to start.', 'clearyvo-media-cleanup' );
		} elseif ( 'generate' === $verb ) {
			$title = __( 'Not generated yet', 'clearyvo-media-cleanup' );
			/* translators: 1: tool name, 2: button label. */
			$text = __( '%1$s hasn’t generated anything yet. Click “%2$s” to start.', 'clearyvo-media-cleanup' );
		} else {
			$title = __( 'Not scanned yet', 'clearyvo-media-cleanup' );
			/* translators: 1: tool name, 2: button label. */
			$text = __( '%1$s hasn’t scanned this site yet. Click “%2$s” to start.', 'clearyvo-media-cleanup' );
		}
		self::empty_state(
			array(
				'title'  => $title,
				'text'   => sprintf( $text, self::text( $tool_name ), self::text( $button_label ) ),
				'action' => null === $action ? '' : $action,
				'class'  => 'cvf-empty--not-run',
			)
		);
	}

	/**
	 * Empty state 2 – the last run found nothing: "No issues found" (do not show the table).
	 *
	 * @param int|null $timestamp Timestamp of the last run.
	 * @param string   $verb      scan|check.
	 * @return void
	 */
	public static function empty_clean( $timestamp, $verb = 'scan' ) {
		$ago = is_numeric( $timestamp ) && (int) $timestamp > 0 ? WPSiteChecker_Family::ago( (int) $timestamp ) : '';
		if ( 'check' === $verb ) {
			/* translators: %s: time span, e.g. "3 mins". */
			$text = '' !== $ago ? sprintf( __( 'The last check (%s ago) found nothing to fix.', 'clearyvo-media-cleanup' ), $ago ) : __( 'The last check found nothing to fix.', 'clearyvo-media-cleanup' );
		} else {
			/* translators: %s: time span, e.g. "3 mins". */
			$text = '' !== $ago ? sprintf( __( 'The last scan (%s ago) found nothing to fix.', 'clearyvo-media-cleanup' ), $ago ) : __( 'The last scan found nothing to fix.', 'clearyvo-media-cleanup' );
		}
		self::empty_state( array( 'title' => __( 'No issues found', 'clearyvo-media-cleanup' ), 'text' => $text, 'class' => 'cvf-empty--clean' ) );
	}

	/**
	 * Empty state 3 – filters exclude everything: "No matching results" + "Clear filters".
	 *
	 * @param string $clear_url URL without filters ('' = no link; '#' = handled by ui.js in client mode).
	 * @return void
	 */
	public static function empty_filtered( $clear_url = '' ) {
		$action = '' !== (string) $clear_url ? '<a class="cvf-empty__clear" href="' . esc_url( $clear_url ) . '" data-filter-clear>' . esc_html__( 'Clear filters', 'clearyvo-media-cleanup' ) . '</a>' : '';
		self::empty_state( array( 'title' => __( 'No matching results', 'clearyvo-media-cleanup' ), 'text' => __( 'Try a different filter or search.', 'clearyvo-media-cleanup' ), 'action' => $action, 'class' => 'cvf-empty--filtered' ) );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Bottom of the main view: Pro box, then How it works
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * The "What Pro adds" box of a checker (nothing when the checker is free in full). Fixed position: at the end of the
	 * main view, after the results, directly above How it works. Only on the main view.
	 *
	 * @param string $id Catalog id.
	 * @return void
	 */
	public static function pro_box( $id ) {
		WPSiteChecker_Family::out( WPSiteChecker_Family::pro_box( (string) $id ) );
		/*
		 * Family 3.7.0: the checker's Pro panel. A Pro part or add-on that runs for this checker prints its settings
		 * and status here (Clearyvo Site Backup Pro: remote copies; the add-ons' key boxes). Nothing by default.
		 */
		do_action( 'wpsitechecker_pro_panel', (string) $id );
	}

	/**
	 * Collapsible "How it works" card, the last block of the main view. Args: items (3–6 plain bullets: what is
	 * checked, limits, where data is kept, external services or "No external services."), link (array( url, label )),
	 * title, open (bool).
	 *
	 * @param array $args Args.
	 * @return void
	 */
	public static function how_it_works( array $args ) {
		$args = wp_parse_args( $args, array( 'items' => array(), 'link' => null, 'title' => __( 'How it works', 'clearyvo-media-cleanup' ), 'open' => false ) );
		echo '<details class="cvf-howto"' . ( $args['open'] ? ' open' : '' ) . '><summary>' . esc_html( self::text( $args['title'] ) ) . '</summary><div class="cvf-howto__body"><ul>';
		foreach ( (array) $args['items'] as $item ) {
			if ( '' !== self::text( $item ) ) {
				echo '<li>' . esc_html( self::text( $item ) ) . '</li>';
			}
		}
		echo '</ul>';
		if ( is_array( $args['link'] ) && ! empty( $args['link']['url'] ) ) {
			echo '<p><a href="' . esc_url( $args['link']['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( self::text( isset( $args['link']['label'] ) ? $args['link']['label'] : __( 'Learn more', 'clearyvo-media-cleanup' ) ) ) . '<span class="screen-reader-text"> ' . esc_html__( '(opens in a new tab)', 'clearyvo-media-cleanup' ) . '</span></a></p>';
		}
		echo '</div></details>';
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Settings: settings_open() → rows → settings_close() ("Save settings"); notices after the redirect
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Opens a settings form (POST to admin-post.php) and its form-table.
	 *
	 * Settings API forms (family 3.3): 'action' => 'options.php' with 'group' => the register_setting() group posts
	 * to options.php with settings_fields( group ); call remember_corrections() in the sanitize callback.
	 *
	 * @param array $args action (admin-post action, or 'options.php'), group (Settings API option group, with
	 *                    options.php), nonce (nonce action, default = action), hidden (name => value), id.
	 * @return void
	 */
	public static function settings_open( array $args ) {
		$args = wp_parse_args( $args, array( 'action' => '', 'group' => '', 'nonce' => '', 'hidden' => array(), 'id' => '' ) );
		$api  = 'options.php' === (string) $args['action'];
		echo '<form method="post" action="' . esc_url( admin_url( $api ? 'options.php' : 'admin-post.php' ) ) . '" class="cvf-settings"' . ( '' !== $args['id'] ? ' id="' . esc_attr( $args['id'] ) . '"' : '' ) . '>';
		if ( $api ) {
			settings_fields( (string) $args['group'] );
		} else {
			$action = sanitize_key( (string) $args['action'] );
			echo '<input type="hidden" name="action" value="' . esc_attr( $action ) . '"><input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( '' !== (string) $args['nonce'] ? (string) $args['nonce'] : $action ) ) . '">';
		}
		foreach ( (array) $args['hidden'] as $n => $v ) {
			if ( is_scalar( $v ) ) {
				echo '<input type="hidden" name="' . esc_attr( (string) $n ) . '" value="' . esc_attr( (string) $v ) . '">';
			}
		}
		echo '<table class="form-table" role="presentation"><tbody>';
	}

	/**
	 * Closes settings_open() with the "Save settings" button.
	 *
	 * @return void
	 */
	public static function settings_close() {
		echo '</tbody></table>';
		self::save_button();
		echo '</form>';
	}

	/**
	 * One settings row: checkbox | select | radio | number | text | url (address keyboard, validated by the save
	 * handler) | textarea. Echoes <tr>.
	 *
	 * @param array $f type, name, label, value, description, options (select, radio: value => label), min/max/step
	 *                 (number), placeholder,
	 *                 text (checkbox label next to the box; default = label), rows (textarea, default 4),
	 *                 secret (text: an API key – no autocomplete, spell check or password-manager filling),
	 *                 datalist (text: suggestions, a list of values or value => label).
	 * @return void
	 */
	public static function setting( array $f ) {
		$f    = wp_parse_args( $f, array( 'type' => 'text', 'name' => '', 'label' => '', 'value' => '', 'description' => '', 'options' => array(), 'min' => null, 'max' => null, 'step' => null, 'placeholder' => '', 'text' => '', 'rows' => 4, 'datalist' => array(), 'secret' => false ) );
		$name = preg_replace( '/[^a-zA-Z0-9_\[\]-]/', '', (string) $f['name'] );
		$id   = 'cvf-set-' . sanitize_html_class( str_replace( array( '[', ']' ), '-', $name ) );
		$desc = self::text( $f['description'] );
		$did  = '' !== $desc ? $id . '-desc' : '';
		echo '<tr><th scope="row">';
		if ( 'radio' === $f['type'] ) {
			// A group: the row header names it, the fieldset's legend repeats it for screen readers.
			echo esc_html( self::text( $f['label'] ) ) . '</th><td><fieldset class="cvf-radios"' . ( $did ? ' aria-describedby="' . esc_attr( $did ) . '"' : '' ) . '><legend class="screen-reader-text">' . esc_html( self::text( $f['label'] ) ) . '</legend>';
			$i = 0;
			foreach ( (array) $f['options'] as $ov => $ol ) {
				$rid = $id . '-' . ( ++$i );
				echo '<label class="cvf-radio" for="' . esc_attr( $rid ) . '"><input type="radio" id="' . esc_attr( $rid ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $ov ) . '"' . checked( self::text( $f['value'] ), (string) $ov, false ) . '> ' . esc_html( self::text( $ol ) ) . '</label>';
			}
			echo '</fieldset>';
		} elseif ( 'checkbox' === $f['type'] ) {
			echo esc_html( self::text( $f['label'] ) ) . '</th><td><label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( ! empty( $f['value'] ), true, false ) . ( $did ? ' aria-describedby="' . esc_attr( $did ) . '"' : '' ) . '> ' . esc_html( '' !== self::text( $f['text'] ) ? self::text( $f['text'] ) : self::text( $f['label'] ) ) . '</label>';
		} else {
			echo '<label for="' . esc_attr( $id ) . '">' . esc_html( self::text( $f['label'] ) ) . '</label></th><td>';
			if ( 'textarea' === $f['type'] ) {
				echo '<textarea class="large-text" rows="' . esc_attr( (string) max( 2, (int) $f['rows'] ) ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"'
					. ( '' !== self::text( $f['placeholder'] ) ? ' placeholder="' . esc_attr( self::text( $f['placeholder'] ) ) . '"' : '' ) . ( $did ? ' aria-describedby="' . esc_attr( $did ) . '"' : '' ) . '>'
					. esc_textarea( is_scalar( $f['value'] ) ? (string) $f['value'] : '' ) . '</textarea>';
			} elseif ( 'select' === $f['type'] ) {
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . ( $did ? ' aria-describedby="' . esc_attr( $did ) . '"' : '' ) . '>';
				foreach ( (array) $f['options'] as $ov => $ol ) {
					echo '<option value="' . esc_attr( (string) $ov ) . '"' . selected( self::text( $f['value'] ), (string) $ov, false ) . '>' . esc_html( self::text( $ol ) ) . '</option>';
				}
				echo '</select>';
			} else {
				$num = 'number' === $f['type'];
				$url = 'url' === $f['type'];
				$key = ! $num && ! empty( $f['secret'] );
				// url: a text field with the address keyboard; the save handler validates (and reports corrections), so a
				// browser check does not block addresses the handler accepts (example.com/logo.png).
				echo '<input type="' . ( $num ? 'number' : 'text' ) . '" class="' . ( $num ? 'small-text' : ( $url || $key ? 'regular-text code' : 'regular-text' ) ) . '"' . ( $url ? ' inputmode="url" spellcheck="false"' : '' ) . ( $key ? ' autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true"' : '' ) . ' id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( self::text( $f['value'] ) ) . '"'
					. ( $num && null !== $f['min'] ? ' min="' . esc_attr( (string) $f['min'] ) . '"' : '' ) . ( $num && null !== $f['max'] ? ' max="' . esc_attr( (string) $f['max'] ) . '"' : '' ) . ( $num && null !== $f['step'] ? ' step="' . esc_attr( (string) $f['step'] ) . '"' : '' )
					. ( '' !== self::text( $f['placeholder'] ) ? ' placeholder="' . esc_attr( self::text( $f['placeholder'] ) ) . '"' : '' ) . ( $did ? ' aria-describedby="' . esc_attr( $did ) . '"' : '' )
					. ( ! $num && $f['datalist'] ? ' list="' . esc_attr( $id . '-list' ) . '"' : '' ) . '>';
				if ( ! $num && $f['datalist'] ) {
					echo '<datalist id="' . esc_attr( $id . '-list' ) . '">';
					foreach ( (array) $f['datalist'] as $dv => $dl ) {
						$value = is_int( $dv ) ? (string) $dl : (string) $dv;   // list of values, or value => label
						echo '<option value="' . esc_attr( self::text( $value ) ) . '"' . ( is_int( $dv ) ? '' : ' label="' . esc_attr( self::text( $dl ) ) . '"' ) . '></option>';
					}
					echo '</datalist>';
				}
			}
		}
		if ( '' !== $desc ) {
			echo '<p class="description" id="' . esc_attr( $did ) . '">' . esc_html( $desc ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * "Save settings" submit button (nothing else is called "Save Changes").
	 *
	 * @param array $args name (default "submit"), id, label.
	 * @return void
	 */
	public static function save_button( array $args = array() ) {
		$args = wp_parse_args( $args, array( 'name' => 'submit', 'id' => '', 'label' => __( 'Save settings', 'clearyvo-media-cleanup' ) ) );
		echo '<p class="submit cvf-save">';
		self::button( array( 'label' => $args['label'], 'type' => 'submit', 'primary' => true, 'name' => $args['name'], 'id' => '' !== $args['id'] ? $args['id'] : null ) );
		echo '</p>';
	}

	/**
	 * One correction line: "Pages per scan: 0 → 1 (minimum)".
	 *
	 * @param string $field  Field label.
	 * @param mixed  $from   Submitted value.
	 * @param mixed  $to     Saved value.
	 * @param string $reason Optional reason.
	 * @return string Plain text.
	 */
	public static function correction( $field, $from, $to, $reason = '' ) {
		$from  = self::text( $from );
		$to    = self::text( $to );
		$empty = __( '(empty)', 'clearyvo-media-cleanup' );
		$line  = self::text( $field ) . ': ' . ( '' === $from ? $empty : $from ) . ' → ' . ( '' === $to ? $empty : $to );
		return '' !== (string) $reason ? $line . ' (' . self::text( $reason ) . ')' : $line;
	}

	/**
	 * Transient name of the settings notice of a checker and the current user.
	 *
	 * @param string $module_id Module id.
	 * @return string
	 */
	private static function notice_key( $module_id ) {
		return 'wpsitechecker_ui_saved_' . substr( sanitize_key( $module_id ), 0, 40 ) . '_' . get_current_user_id();
	}

	/**
	 * Remembers a successful save (and the corrected values) for the next page view. Call it after every successful
	 * save; an empty list just shows "Settings saved.". Repeated calls are merged. Kept 5 minutes, per user.
	 *
	 * @param string $module_id Module id.
	 * @param array  $list      Correction lines (see correction()).
	 * @return void
	 */
	public static function remember_corrections( $module_id, array $list = array() ) {
		$key  = self::notice_key( $module_id );
		$prev = get_transient( $key );
		$prev = is_array( $prev ) && isset( $prev['corrections'] ) && is_array( $prev['corrections'] ) ? $prev['corrections'] : array();
		$list = array_filter( array_map( array( __CLASS__, 'text' ), $list ), 'strlen' );
		set_transient( $key, array( 'saved' => 1, 'corrections' => array_values( array_unique( array_merge( $prev, $list ) ) ) ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Prints "Settings saved." and, if values were corrected, ONE warning "Some values were adjusted:" with the list.
	 * Also shows "Settings saved." after an options.php redirect (settings-updated=true).
	 *
	 * @param string $module_id Module id.
	 * @return void
	 */
	public static function settings_notices( $module_id ) {
		$key  = self::notice_key( $module_id );
		$data = get_transient( $key );
		$flag = isset( $_GET['settings-updated'] ) && in_array( sanitize_key( wp_unslash( $_GET['settings-updated'] ) ), array( 'true', '1' ), true ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag of options.php.
		if ( ! is_array( $data ) && ! $flag ) {
			return;
		}
		delete_transient( $key );
		self::notice( __( 'Settings saved.', 'clearyvo-media-cleanup' ), 'success' );
		$list = is_array( $data ) && ! empty( $data['corrections'] ) ? (array) $data['corrections'] : array();
		if ( $list ) {
			self::notice( __( 'Some values were adjusted:', 'clearyvo-media-cleanup' ), 'warning', false, $list );
		}
	}

	// ---------------------------------------------------------------------------------------------------------------
	// CSV
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Choices of the CSV separator setting.
	 *
	 * @return array value => label
	 */
	public static function csv_separator_choices() {
		return array(
			'auto'      => __( 'Automatic (based on the site language)', 'clearyvo-media-cleanup' ),
			'comma'     => __( 'Comma (,)', 'clearyvo-media-cleanup' ),
			'semicolon' => __( 'Semicolon (;)', 'clearyvo-media-cleanup' ),
		);
	}

	/**
	 * The stored setting: auto | comma | semicolon.
	 *
	 * @return string
	 */
	public static function csv_separator_setting() {
		$v = get_option( self::CSV_OPTION, null );
		if ( null === $v || false === $v ) {
			$v = get_option( self::CSV_OPTION_CORE, 'auto' );
		}
		return is_string( $v ) && isset( self::csv_separator_choices()[ $v ] ) ? $v : 'auto';
	}

	/**
	 * CSV separator: the global setting or, on Automatic, ';' when the site language writes decimals with a comma.
	 *
	 * @return string ',' or ';'
	 */
	public static function csv_separator() {
		$s = self::csv_separator_setting();
		if ( 'comma' === $s ) {
			return ',';
		}
		if ( 'semicolon' === $s ) {
			return ';';
		}
		global $wp_locale;
		$dp = isset( $wp_locale->number_format['decimal_point'] ) ? $wp_locale->number_format['decimal_point'] : '.';
		if ( '.' === $dp && function_exists( 'determine_locale' ) ) {
			// The interface is English (no .mo loaded), so $wp_locale says "."; the site language decides.
			$lang = strtolower( substr( (string) get_locale(), 0, 2 ) );
			$dp   = in_array( $lang, array( 'de', 'fr', 'es', 'it', 'nl', 'pt', 'pl', 'cs', 'sk', 'hu', 'ro', 'ru', 'uk', 'sv', 'da', 'nb', 'nn', 'fi', 'tr', 'el', 'bg', 'hr', 'sl', 'sr', 'lt', 'lv', 'et', 'id', 'vi', 'ca', 'eu', 'gl', 'is', 'az', 'ka', 'kk', 'be', 'mk', 'sq', 'bs' ), true ) ? ',' : '.';
		}
		return ',' === $dp ? ';' : ',';
	}

	/**
	 * Saves the CSV separator from a submitted value. An unknown value is saved as "auto" and reported.
	 *
	 * @param mixed $raw Submitted value (null: field absent, nothing changes).
	 * @return string Correction line, or ''.
	 */
	public static function save_csv_separator( $raw ) {
		if ( null === $raw ) {
			return '';
		}
		$raw = sanitize_key( self::text( $raw ) );
		$ok  = isset( self::csv_separator_choices()[ $raw ] );
		update_option( self::CSV_OPTION, $ok ? $raw : 'auto', false );
		return $ok ? '' : self::correction( __( 'CSV separator', 'clearyvo-media-cleanup' ), '' === $raw ? '' : $raw, __( 'Automatic', 'clearyvo-media-cleanup' ), __( 'unknown value', 'clearyvo-media-cleanup' ) );
	}

	/**
	 * Does Site Toolkit (0.15+) show the CSV separator on Modules → Settings?
	 *
	 * @return bool
	 */
	public static function csv_setting_on_modules() {
		// Site Toolkit 0.15+ (bundle) or the hub (1.0+, family 3.4): both have Modules → Settings.
		$here = ( WPSiteChecker_Family::core_active() && version_compare( (string) CVSC_VERSION, '0.15.0', '>=' ) )
			|| ( method_exists( 'WPSiteChecker_Family', 'hub_active' ) && WPSiteChecker_Family::hub_active() );
		return $here && current_user_can( 'manage_options' );
	}

	/**
	 * The CSV separator row for a checker's Settings form. With Site Toolkit the setting lives on Modules → Settings:
	 * the row then only points there. Save it with save_csv_separator( $_POST['wpsitechecker_csv_separator'] ?? null ).
	 *
	 * @return void
	 */
	public static function csv_setting_row() {
		$label = __( 'CSV separator', 'clearyvo-media-cleanup' );
		if ( self::csv_setting_on_modules() ) {
			$cur = self::csv_separator_choices()[ self::csv_separator_setting() ];
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><p>' . esc_html( $cur ) . '. <a href="' . esc_url( self::section_url( 'settings', 'view', array(), 'wp-sitechecker-modules' ) ) . '">' . esc_html__( 'Change it on Modules → Settings', 'clearyvo-media-cleanup' ) . '</a></p><p class="description">' . esc_html__( 'One setting for the CSV exports of every Clearyvo checker.', 'clearyvo-media-cleanup' ) . '</p></td></tr>';
			return;
		}
		self::setting(
			array(
				'type'        => 'select',
				'name'        => self::CSV_OPTION,
				'label'       => $label,
				'value'       => self::csv_separator_setting(),
				'options'     => self::csv_separator_choices(),
				'description' => __( 'For the CSV exports of every Clearyvo checker. Automatic uses a semicolon when the site language writes decimals with a comma (spreadsheets then open the file correctly), otherwise a comma.', 'clearyvo-media-cleanup' ),
			)
		);
	}

	/**
	 * Decimal number for CSV (no thousands separator; decimal comma when the separator is ';').
	 *
	 * @param int|float|string $number   Number.
	 * @param int|null         $decimals Fixed decimals, or null to keep the value's own precision.
	 * @return string
	 */
	public static function csv_number( $number, $decimals = null ) {
		if ( ! is_numeric( $number ) ) {
			return '';
		}
		$text = null === $decimals ? (string) ( $number + 0 ) : number_format( (float) $number, max( 0, (int) $decimals ), '.', '' );
		if ( false !== stripos( $text, 'e' ) ) {
			$text = rtrim( rtrim( number_format( (float) $number, 10, '.', '' ), '0' ), '.' );
		}
		return ';' === self::csv_separator() ? str_replace( '.', ',', $text ) : $text;
	}

	/**
	 * Date for CSV: "Y-m-d H:i" in the site time zone ('' when empty).
	 *
	 * @param int|string|null $timestamp Timestamp, or a "Y-m-d H:i:s" GMT date string.
	 * @return string
	 */
	public static function csv_date( $timestamp ) {
		if ( is_string( $timestamp ) && '' !== $timestamp && ! is_numeric( $timestamp ) ) {
			$timestamp = strtotime( $timestamp . ' UTC' );
		}
		if ( ! is_numeric( $timestamp ) || (int) $timestamp <= 0 ) {
			return '';
		}
		return WPSiteChecker_Family::date( 'Y-m-d H:i', (int) $timestamp );
	}

	/**
	 * One CSV cell: floats via csv_number(), booleans as Yes/No, null as '', text with a formula-injection guard
	 * (a leading = + - @ tab or CR gets a ' prefix, except plain numbers like "-5").
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function csv_cell( $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'clearyvo-media-cleanup' ) : __( 'No', 'clearyvo-media-cleanup' );
		}
		if ( is_float( $value ) ) {
			return self::csv_number( $value );
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) && ! is_numeric( $value ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	/**
	 * File name "clearyvo-<module>-YYYY-MM-DD.csv" (site date).
	 *
	 * @param string $module Module id (with or without "clearyvo-") plus an optional suffix ("ssl-findings").
	 * @return string
	 */
	public static function csv_filename( $module ) {
		$module = preg_replace( '/^clearyvo-/', '', sanitize_file_name( strtolower( self::text( $module ) ) ) );
		return 'clearyvo-' . ( '' !== $module ? $module . '-' : '' ) . WPSiteChecker_Family::date( 'Y-m-d' ) . '.csv';
	}

	/**
	 * Writes CSV to a stream: header row, then every row (family 3.7.5: the UTF-8 BOM is sent by csv_download()).
	 *
	 * @param resource          $handle  Writable stream.
	 * @param array             $headers Title-case column headers.
	 * @param iterable|callable $rows    Rows (array/Generator/Traversable of lists of cells), or a callable returning one.
	 * @return int Number of data rows written.
	 */
	public static function csv_stream( $handle, array $headers, $rows ) {
		$sep = self::csv_separator();
		if ( is_callable( $rows ) && ! is_array( $rows ) ) {
			$rows = call_user_func( $rows );
		}
		fputcsv( $handle, array_map( array( __CLASS__, 'csv_cell' ), array_values( $headers ) ), $sep, '"', '' );
		$count = 0;
		if ( is_array( $rows ) || $rows instanceof Traversable ) {
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				fputcsv( $handle, array_map( array( __CLASS__, 'csv_cell' ), array_values( $row ) ), $sep, '"', '' );
				++$count;
				if ( 0 === $count % 500 ) {
					fflush( $handle );
					if ( function_exists( 'wp_cache_flush_runtime' ) ) {
						wp_cache_flush_runtime();
					}
				}
			}
		}
		return $count;
	}

	/**
	 * Sends a CSV download and exits. Check the capability and the nonce BEFORE calling.
	 *
	 * @param string            $module  Module id (file name clearyvo-<module>-YYYY-MM-DD.csv).
	 * @param array             $headers Column headers.
	 * @param iterable|callable $rows    Rows or a generator (see csv_stream()).
	 * @return void
	 */
	public static function csv_download( $module, array $headers, $rows ) {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::csv_filename( $module ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo "\xEF\xBB\xBF"; // UTF-8 BOM, so spreadsheet apps read the file as UTF-8.
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming to php://output.
		self::csv_stream( $out, $headers, $rows );
		exit; // PHP closes the output stream.
	}

	/**
	 * Export URL for an admin-post CSV handler, with a nonce and the given args (e.g. the current filter values).
	 *
	 * @param string $action admin-post action (also the nonce action).
	 * @param array  $args   Query args.
	 * @return string Unescaped URL.
	 */
	public static function export_url( $action, array $args = array() ) {
		$action = sanitize_key( (string) $action );
		$args   = array_filter( $args, function ( $v ) { return is_scalar( $v ) && '' !== (string) $v; } );
		return wp_nonce_url( add_query_arg( array_merge( array( 'action' => $action ), $args ), admin_url( 'admin-post.php' ) ), $action );
	}

	// ---------------------------------------------------------------------------------------------------------------
	// Assets (the family enqueues them on every family page)
	// ---------------------------------------------------------------------------------------------------------------

	/**
	 * Enqueues ui.css and ui.js (handle 'wpsitechecker-ui').
	 *
	 * @return void
	 */
	public static function enqueue() {
		// wp_script_is( …, 'enqueued' ) is also true when the handle is only a dependency of a queued checker script
		// (enqueued before the kit was registered): register and enqueue explicitly, once per request.
		static $done = false;
		if ( $done ) {
			return;
		}
		$done = true;
		if ( ! wp_style_is( 'wpsitechecker-ui', 'registered' ) ) {
			wp_register_style( 'wpsitechecker-ui', plugins_url( 'assets/ui.css', __FILE__ ), array(), WPSiteChecker_Family::VERSION );
		}
		wp_enqueue_style( 'wpsitechecker-ui' );
		$registered = wp_script_is( 'wpsitechecker-ui', 'registered' );
		if ( ! $registered ) {
			wp_register_script( 'wpsitechecker-ui', plugins_url( 'assets/ui.js', __FILE__ ), array(), WPSiteChecker_Family::VERSION, true );
		}
		wp_enqueue_script( 'wpsitechecker-ui' );
		if ( $registered ) {
			return;   // registered by another copy of this method, with its strings
		}
		$l10n = array(
			/* translators: 1: number of rows shown, 2: total rows. */
			'showing'  => __( 'Showing %1$s of %2$s', 'clearyvo-media-cleanup' ),
			'severity' => self::severity_labels(),
			'running'  => array(
				/* translators: 1: items done, 2: total items. */
				'scan'     => __( 'Scanning… %1$s of %2$s', 'clearyvo-media-cleanup' ),
				/* translators: 1: items done, 2: total items. */
				'check'    => __( 'Checking… %1$s of %2$s', 'clearyvo-media-cleanup' ),
				/* translators: 1: items done, 2: total items. */
				'generate' => __( 'Generating… %1$s of %2$s', 'clearyvo-media-cleanup' ),
			),
			'ajax'     => admin_url( 'admin-ajax.php' ),
			'job'      => array(
				'working'    => __( 'Working…', 'clearyvo-media-cleanup' ),
				'reloading'  => __( 'Reloading…', 'clearyvo-media-cleanup' ),
				/* translators: %s: error message. */
				'error'      => __( 'Error: %s', 'clearyvo-media-cleanup' ),
				'expired'    => __( 'Your session has expired. Please reload the page and try again.', 'clearyvo-media-cleanup' ),
				'unexpected' => __( 'The server returned an unexpected answer (timeout or PHP error).', 'clearyvo-media-cleanup' ),
				'failed'     => __( 'Request failed.', 'clearyvo-media-cleanup' ),
			),
		);
		wp_add_inline_script( 'wpsitechecker-ui', 'window.wpsitecheckerUIL10n = ' . wp_json_encode( $l10n ) . ';', 'before' );
	}

	/**
	 * Clearyvo_UI alias for ported Core-style code: only when no Clearyvo_UI class exists and no Clearyvo Core build
	 * is installed (a Core build loads its own Clearyvo_UI with other markup; the two must never meet). New family
	 * code calls WPSiteChecker_UI directly.
	 *
	 * @return void
	 */
	public static function maybe_alias() {
		if ( ! class_exists( 'Clearyvo_UI', false ) && empty( $GLOBALS['clearyvo_core_candidates'] ) && ! class_exists( 'Clearyvo_Core', false ) ) {
			class_alias( __CLASS__, 'Clearyvo_UI' );
		}
	}
}
