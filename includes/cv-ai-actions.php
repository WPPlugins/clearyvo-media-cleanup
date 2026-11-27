<?php
/**
 * Clearyvo Media Cleanup: actions for AI assistants (family 3.8.0, WordPress 6.9 Abilities API). Files are never
 * deleted here: they go to the quarantine (kept for the set number of days) and every move is written to the Clearyvo
 * activity log, so clearyvo/undo-change puts them back. The read-only abilities (clearyvo/media-cleanup-summary,
 * -list-files, -quarantine) are registered by the code they belong to.
 *
 * @package Clearyvo_Media_Cleanup
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WPMC_AI_Actions', false ) ) {

	/**
	 * Write abilities of Clearyvo Media Cleanup and its PDF Cleanup.
	 */
	final class WPMC_AI_Actions {

		/**
		 * Hooks.
		 */
		public static function init() {
			add_filter( 'wpsitechecker_abilities', array( __CLASS__, 'abilities' ) );
			add_filter( 'wpsitechecker_undo_mediachecker', array( __CLASS__, 'undo' ), 10, 2 );
			add_filter( 'wpsitechecker_undo_pdfchecker', array( __CLASS__, 'undo_pdf' ), 10, 2 );
			add_filter( 'wpsitechecker_scan_jobs', array( __CLASS__, 'jobs' ) );
		}

		/**
		 * Checks that run on the server (family 3.8.1): the image scan, the PDF scan and the disk space scan.
		 *
		 * @param array $j Jobs.
		 * @return array
		 */
		public static function jobs( $j ) {
			if ( class_exists( 'WPMC_Scan' ) ) {
				$j['mediachecker'] = array(
					'label' => 'Media Cleanup scan',
					'start' => function () {
						if ( WPMC_Scan::job() ) {
							return array( 'resume' => 1 );   // an unfinished scan continues
						}
						$r = WPSiteChecker_Family_Jobs::call_ajax( array( 'WPMC_Scan', 'ajax_start' ), array(), 'wpmc_nonce' );
						return is_wp_error( $r ) ? $r : array();
					},
					'step'  => function ( $st ) {
						$r = WPSiteChecker_Family_Jobs::call_ajax( array( 'WPMC_Scan', 'ajax_step' ), array(), 'wpmc_nonce' );
						if ( is_wp_error( $r ) ) {
							return $r;
						}
						return array( 'done' => ! empty( $r['done'] ), 'progress' => (int) ( $r['pct'] ?? 0 ), 'message' => wp_strip_all_tags( (string) ( $r['message'] ?? '' ) ) );
					},
				);
			}
			if ( class_exists( 'WPPDF_Scan' ) ) {
				$j['pdfchecker'] = array(
					'label' => 'PDF scan',
					'start' => function () {
						return array( 'restart' => 1 );
					},
					'step'  => function ( $st ) {
						$r = WPPDF_Scan::step( ! empty( $st['restart'] ) );
						if ( ! empty( $r['busy'] ) ) {
							return array( 'restart' => 0, 'progress' => 1, 'message' => 'Waiting for another scan step' );
						}
						if ( isset( $r['error'] ) ) {
							return new WP_Error( 'wppdf_scan', (string) $r['error'] );
						}
						return array( 'restart' => 0, 'done' => ! empty( $r['done'] ), 'progress' => (int) ( $r['pct'] ?? 0 ), 'message' => wp_strip_all_tags( (string) ( $r['label'] ?? '' ) ) );
					},
				);
			}
			if ( class_exists( 'CVDS_Space' ) ) {
				$j['spacechecker'] = array(
					'label' => 'Disk space scan',
					'start' => function () {
						$r = WPSiteChecker_Family_Jobs::call_ajax( array( 'CVDS_Space', 'start' ), array(), 'cvds_action' );
						return is_wp_error( $r ) ? $r : array( 'phase' => 'files' );
					},
					'step'  => function ( $st ) {
						if ( 'db' === $st['phase'] ) {
							$r = WPSiteChecker_Family_Jobs::call_ajax( array( 'CVDS_Space', 'db_run' ), array(), 'cvds_action' );
							return is_wp_error( $r ) ? $r : array( 'done' => true, 'message' => 'Disk space scan finished.' );
						}
						$r = WPSiteChecker_Family_Jobs::call_ajax( array( 'CVDS_Space', 'step' ), array(), 'cvds_action' );
						if ( is_wp_error( $r ) ) {
							return $r;
						}
						if ( ! empty( $r['done'] ) ) {
							return array( 'phase' => 'db', 'progress' => 95, 'message' => 'Measuring the database' );
						}
						return array( 'phase' => 'files', 'progress' => (int) ( $r['percent'] ?? 0 ), 'message' => wp_strip_all_tags( (string) ( $r['details'] ?? '' ) ) );
					},
				);
			}
			return $j;
		}

		/**
		 * Preview of a quarantine move: which paths would move and which would be skipped (without the deep checks).
		 *
		 * @param array $in Input.
		 * @return array
		 */
		public static function preview_move( $in ) {
			global $wpdb;
			$out = array( 'would_move' => array(), 'skipped' => array() );
			foreach ( self::paths( $in['paths'] ?? array() ) as $p ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE path_hash = %s', WPMC_DB::t( 'files' ), md5( $p ) ) );
				if ( ! $r ) {
					$out['skipped'][] = array( $p, 'not in the scan results' );
				} elseif ( 'candidate' !== $r->decision || ! in_array( $r->cat, array( 'exact', 'orphan', 'visual', 'orig', 'unused' ), true ) ) {
					$out['skipped'][] = array( $p, 'not marked "can be removed" by the scan' );
				} else {
					$out['would_move'][] = array( 'path' => $p, 'bytes' => (int) $r->size, 'reason' => (string) $r->reason );
				}
			}
			$out['note'] = 'Each file is checked again (still unused, not linked) when it is really moved; nothing is deleted.';
			return $out;
		}

		/**
		 * The abilities.
		 *
		 * @param array $a Abilities.
		 * @return array
		 */
		public static function abilities( $a ) {
			$paths = array(
				'type'     => 'array',
				'items'    => array( 'type' => 'string' ),
				'minItems' => 1,
				'maxItems' => 50,
			);
			if ( class_exists( 'WPMC_Quarantine' ) && class_exists( 'WPMC_DB' ) ) {
				$a['clearyvo/media-cleanup-move-to-quarantine'] = array(
					'label'         => 'Clearyvo Media Cleanup: move image files to the quarantine',
					'description'   => 'Moves image files the last scan marked "can be removed" (paths exactly as clearyvo/media-cleanup-list-files gives them, lists exact, orphan, visual, orig, unused) out of the uploads folder into the quarantine. Every file is checked again first (still unused, not in the Media Library, not linked) and skipped otherwise; similar, protected and heavy files are never moved. Nothing is deleted: the quarantine keeps them for the set number of days. Max 50 per call. Logged, can be undone.',
					'readonly'      => false,
					'destructive'   => false,
					'idempotent'    => false,
					'input_schema'  => array(
						'type'                 => 'object',
						'properties'           => array( 'paths' => $paths ),
						'required'             => array( 'paths' ),
						'additionalProperties' => false,
					),
					'output_schema' => array( 'type' => 'object' ),
					'execute'       => array( __CLASS__, 'move' ),
					'preview'       => array( __CLASS__, 'preview_move' ),
				);
				$a['clearyvo/media-cleanup-restore']            = array(
					'label'         => 'Clearyvo Media Cleanup: restore files from the quarantine',
					'description'   => 'Puts quarantined image files (paths as clearyvo/media-cleanup-quarantine gives them) back to their place in the uploads folder (and the Media Library item, for a whole item).',
					'readonly'      => false,
					'destructive'   => false,
					'idempotent'    => true,
					'input_schema'  => array(
						'type'                 => 'object',
						'properties'           => array( 'paths' => $paths ),
						'required'             => array( 'paths' ),
						'additionalProperties' => false,
					),
					'output_schema' => array( 'type' => 'object' ),
					'execute'       => array( __CLASS__, 'restore' ),
				);
			}
			if ( class_exists( 'WPPDF_Clean' ) && method_exists( 'WPPDF_Clean', 'restore' ) ) {
				$ids = array(
					'type'     => 'array',
					'items'    => array( 'type' => 'integer' ),
					'minItems' => 1,
					'maxItems' => 50,
				);
				$a['clearyvo/pdf-cleanup-move-to-quarantine'] = array(
					'label'         => 'Clearyvo PDF Cleanup: move PDFs to the quarantine',
					'description'   => 'Moves PDFs of the Media Library (attachment IDs from clearyvo/tool-issues with tool pdfchecker) that no page, setting or menu links to into the quarantine: the files leave the uploads folder and the Media Library item goes to the trash, for 30 days. A PDF linked anywhere now is skipped, and of duplicate copies one is always kept. Logged, can be undone.',
					'readonly'      => false,
					'destructive'   => false,
					'idempotent'    => false,
					'input_schema'  => array(
						'type'                 => 'object',
						'properties'           => array( 'ids' => $ids ),
						'required'             => array( 'ids' ),
						'additionalProperties' => false,
					),
					'output_schema' => array( 'type' => 'object' ),
					'execute'       => array( __CLASS__, 'pdf_move' ),
					'preview'       => function ( $in ) {
						$out = array();
						foreach ( array_slice( array_map( 'absint', (array) ( $in['ids'] ?? array() ) ), 0, 50 ) as $id ) {
							$out[] = array( 'id' => $id, 'title' => get_the_title( $id ), 'is_pdf' => 'application/pdf' === get_post_mime_type( $id ), 'linked_now' => WPPDF_Clean::referenced_now( $id ) );
						}
						return array( 'pdfs' => $out, 'note' => 'Linked PDFs are skipped; of duplicates one copy is kept.' );
					},
				);
			}
			return $a;
		}

		/**
		 * Clean list of relative paths.
		 *
		 * @param mixed $p Input.
		 * @return string[]
		 */
		private static function paths( $p ) {
			$out = array();
			foreach ( array_slice( (array) $p, 0, 50 ) as $x ) {
				$x = ltrim( wp_normalize_path( (string) $x ), '/' );
				if ( '' !== $x && false === strpos( $x, '..' ) ) {
					$out[] = $x;
				}
			}
			return array_values( array_unique( $out ) );
		}

		/**
		 * Move to the quarantine.
		 *
		 * @param array $in Input.
		 * @return array|WP_Error
		 */
		public static function move( $in ) {
			global $wpdb;
			$why = WPMC_Quarantine::blocked_reason();
			if ( $why ) {
				return new WP_Error( 'wpmc_blocked', wp_strip_all_tags( (string) $why ) );
			}
			$lock = get_transient( WPMC_Quarantine::QLOCK );
			if ( $lock && (int) $lock > time() - 40 ) {
				return new WP_Error( 'wpmc_busy', 'Another quarantine request is running. Try again in a moment.' );
			}
			set_transient( WPMC_Quarantine::QLOCK, time(), 60 );
			try {
				$t       = WPMC_DB::t( 'files' );
				$rows    = array();
				$skipped = array();
				foreach ( self::paths( $in['paths'] ?? array() ) as $p ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$r = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE path_hash = %s', $t, md5( $p ) ) );
					if ( ! $r ) {
						$skipped[] = array( $p, 'not in the scan results' );
					} elseif ( 'candidate' !== $r->decision || ! in_array( $r->cat, array( 'exact', 'orphan', 'visual', 'orig', 'unused' ), true ) ) {
						$skipped[] = array( $p, 'not marked "can be removed" by the scan' );
					} else {
						$rows[] = $r;
					}
				}
				$moved = 0;
				$bytes = 0;
				$cid   = '';
				if ( $rows ) {
					$since                     = gmdate( 'Y-m-d H:i:s', time() - 1 );
					list( $moved, $bytes, $s ) = WPMC_Quarantine::process( $rows, false );
					$skipped                   = array_merge( $skipped, (array) $s );
					$qt                        = WPMC_DB::t( 'quarantine' );
					$paths                     = array_map(
						static function ( $r ) {
							return (string) $r->path;
						},
						$rows
					);
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$qids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('quarantined','q_att') AND created >= %s AND rel_path IN (" . implode( ',', array_fill( 0, count( $paths ), '%s' ) ) . ')', array_merge( array( $qt, $since ), $paths ) ) ) );
					if ( $moved ) {
						$cid = WPSiteChecker_Family_Activity::log( 'mediachecker', 'quarantine', sprintf( 'Moved %d image file(s) to the quarantine (%s)', $moved, size_format( $bytes ) ), $qids ? array( 'do' => 'restore', 'ids' => $qids ) : null );
					}
				}
			} finally {
				delete_transient( WPMC_Quarantine::QLOCK );
			}
			return array(
				'moved'     => (int) $moved,
				'bytes'     => (int) $bytes,
				'skipped'   => array_slice( $skipped, 0, 50 ),
				'change_id' => $cid,
			);
		}

		/**
		 * Restore by path.
		 *
		 * @param array $in Input.
		 * @return array
		 */
		public static function restore( $in ) {
			global $wpdb;
			$paths = self::paths( $in['paths'] ?? array() );
			if ( ! $paths ) {
				return new WP_Error( 'wpmc_nothing', 'No paths.' );
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$ids             = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('quarantined','q_att') AND rel_path IN (" . implode( ',', array_fill( 0, count( $paths ), '%s' ) ) . ')', array_merge( array( WPMC_DB::t( 'quarantine' ) ), $paths ) ) ) );
			list( $ok, $errs ) = WPMC_Quarantine::restore( $ids );
			if ( $ok ) {
				WPSiteChecker_Family_Activity::log( 'mediachecker', 'restore', sprintf( 'Restored %d image file(s) from the quarantine', $ok ) );
			}
			return array(
				'restored' => (int) $ok,
				'errors'   => array_values( (array) $errs ),
			);
		}

		/**
		 * Undo a move.
		 *
		 * @param mixed $r Result so far.
		 * @param array $u Undo data.
		 * @return mixed
		 */
		public static function undo( $r, $u ) {
			if ( 'restore' !== ( $u['do'] ?? '' ) || ! class_exists( 'WPMC_Quarantine' ) ) {
				return $r;
			}
			list( $ok, $errs ) = WPMC_Quarantine::restore( array_map( 'intval', (array) $u['ids'] ) );
			if ( ! $ok && $errs ) {
				return new WP_Error( 'wpmc_undo', implode( ' ', array_slice( (array) $errs, 0, 3 ) ) );
			}
			return true;
		}

		/**
		 * PDFs to the quarantine.
		 *
		 * @param array $in Input.
		 * @return array
		 */
		public static function pdf_move( $in ) {
			$ids     = array_values( array_unique( array_filter( array_map( 'absint', (array) ( $in['ids'] ?? array() ) ) ) ) );
			$res     = class_exists( 'WPPDF_Scan' ) ? WPPDF_Scan::result() : array();
			$hash    = isset( $res['hash'] ) ? (array) $res['hash'] : array();
			$chosen  = array_flip( $ids );
			$moved   = array();
			$skipped = array();
			$bytes   = 0;
			foreach ( array_slice( $ids, 0, 50 ) as $id ) {
				$p = get_post( $id );
				if ( ! $p || 'attachment' !== $p->post_type || 'application/pdf' !== $p->post_mime_type || 'trash' === $p->post_status ) {
					$skipped[] = array( $id, 'not a PDF in the Media Library' );
					continue;
				}
				if ( ! empty( $hash[ $id ] ) ) {
					$left = 0;
					foreach ( $hash as $oid => $h ) {
						if ( $h === $hash[ $id ] && ! isset( $chosen[ $oid ] ) && 'trash' !== get_post_status( (int) $oid ) && get_post_status( (int) $oid ) ) {
							++$left;
						}
					}
					if ( count( array_keys( $hash, $hash[ $id ], true ) ) > 1 && ! $left ) {
						$skipped[] = array( $id, 'every copy of this file was selected: one copy is kept' );
						unset( $chosen[ $id ] );
						continue;
					}
				}
				if ( WPPDF_Clean::referenced_now( $id ) ) {
					$skipped[] = array( $id, 'it is linked from a page, setting or menu now' );
					continue;
				}
				try {
					$bytes  += WPPDF_Clean::quarantine( $id, 'ai' );
					$moved[] = $id;
				} catch ( Exception $e ) {
					$skipped[] = array( $id, $e->getMessage() );
				}
			}
			$cid = $moved ? WPSiteChecker_Family_Activity::log( 'pdfchecker', 'quarantine', sprintf( 'Moved %d PDF(s) to the quarantine (%s)', count( $moved ), size_format( $bytes ) ), array( 'do' => 'restore', 'ids' => $moved ) ) : '';
			return array(
				'moved'     => $moved,
				'bytes'     => $bytes,
				'skipped'   => $skipped,
				'change_id' => $cid,
			);
		}

		/**
		 * Undo a PDF move.
		 *
		 * @param mixed $r Result so far.
		 * @param array $u Undo data.
		 * @return mixed
		 */
		public static function undo_pdf( $r, $u ) {
			if ( 'restore' !== ( $u['do'] ?? '' ) || ! class_exists( 'WPPDF_Clean' ) || ! method_exists( 'WPPDF_Clean', 'restore' ) ) {
				return $r;
			}
			list( $ok, $err ) = WPPDF_Clean::restore( array_map( 'intval', (array) $u['ids'] ) );
			if ( ! $ok && $err ) {
				return new WP_Error( 'wppdf_undo', implode( '; ', array_map( static function ( $e ) { return implode( ': ', (array) $e ); }, array_slice( $err, 0, 3 ) ) ) );
			}
			return true;
		}
	}

	WPMC_AI_Actions::init();
}
