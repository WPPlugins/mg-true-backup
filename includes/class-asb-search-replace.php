<?php
/**
 * Serialization-safe search & replace across database tables (URL and path changes
 * after a migration or when creating a staging site).
 *
 * Serialized strings are rewritten by walking the serialized format directly, so the
 * data never has to be unserialized (no object instantiation, no broken lengths).
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Works on whole tables, which no WordPress API can do; results must never be cached.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries are prepared with placeholder lists built from ASBS_Database::identifiers().

class ASBS_Search_Replace {

	const ROWS = 500;

	/**
	 * Build replacement pairs for a site move. Each pair list is applied in a single pass
	 * with strtr(), so a replacement that contains its own search string is never re-replaced.
	 *
	 * @param array $urls  old URL => new URL.
	 * @param array $paths old absolute path => new absolute path.
	 */
	public static function build_pairs( array $urls, array $paths ) {
		$pairs = array();
		foreach ( $urls as $old => $new ) {
			$old = untrailingslashit( $old );
			$new = untrailingslashit( $new );
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$old_rel = preg_replace( '#^https?:#i', '', $old );
			$new_rel = preg_replace( '#^https?:#i', '', $new );
			$variants = array(
				'http:' . $old_rel  => $new,
				'https:' . $old_rel => $new,
				$old_rel            => $new_rel,
			);
			foreach ( $variants as $from => $to ) {
				$pairs[ $from ]                                  = $to;
				$pairs[ str_replace( '/', '\\/', $from ) ]       = str_replace( '/', '\\/', $to );
				$pairs[ rawurlencode( $from ) ]                  = rawurlencode( $to );
			}
		}
		foreach ( $paths as $old => $new ) {
			$old = untrailingslashit( wp_normalize_path( $old ) );
			$new = untrailingslashit( wp_normalize_path( $new ) );
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$pairs[ $old ]                            = $new;
			$pairs[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
			$win_old                                  = str_replace( '/', '\\', $old );
			$win_new                                  = str_replace( '/', '\\', $new );
			$pairs[ $win_old ]                        = $win_new;
			$pairs[ str_replace( '\\', '\\\\', $win_old ) ] = str_replace( '\\', '\\\\', $win_new );
		}
		foreach ( $pairs as $from => $to ) {
			if ( '' === $from || $from === $to ) {
				unset( $pairs[ $from ] );
			}
		}
		return $pairs;
	}

	public static function replace( $value, array $pairs ) {
		if ( ! is_string( $value ) || '' === $value || ! self::contains_any( $value, $pairs ) ) {
			return $value;
		}
		if ( is_serialized( $value, false ) ) {
			try {
				$pos = 0;
				$out = self::walk( $value, $pos, $pairs );
				if ( strlen( $value ) === $pos ) {
					return $out;
				}
			} catch ( Exception $e ) {
				// Not valid serialized data after all; treat as a plain string.
			}
		}
		return strtr( $value, $pairs );
	}

	private static function contains_any( $value, array $pairs ) {
		foreach ( $pairs as $from => $to ) {
			if ( false !== strpos( $value, (string) $from ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Copy one serialized value starting at $p, replacing inside string values.
	 */
	private static function walk( $s, &$p, array $pairs ) {
		$type = isset( $s[ $p ] ) ? $s[ $p ] : '';
		switch ( $type ) {
			case 'N':
				self::expect( $s, $p, 'N;' );
				$p += 2;
				return 'N;';

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$end = strpos( $s, ';', $p );
				if ( false === $end ) {
					throw new Exception( 'bad scalar' );
				}
				$token = substr( $s, $p, $end - $p + 1 );
				$p     = $end + 1;
				return $token;

			case 's':
				list( $len, $start ) = self::read_length( $s, $p );
				self::expect( $s, $start, '"' );
				$str = (string) substr( $s, $start + 1, $len );
				self::expect( $s, $start + 1 + $len, '";' );
				$p   = $start + 1 + $len + 2;
				$new = self::replace( $str, $pairs );
				return 's:' . strlen( $new ) . ':"' . $new . '";';

			case 'a':
				list( $count, $start ) = self::read_length( $s, $p );
				self::expect( $s, $start, '{' );
				$p   = $start + 1;
				$out = 'a:' . $count . ':{';
				for ( $i = 0; $i < $count * 2; $i++ ) {
					$out .= self::walk( $s, $p, $pairs );
				}
				self::expect( $s, $p, '}' );
				$p++;
				return $out . '}';

			case 'O':
			case 'C':
			case 'E':
				list( $clen, $start ) = self::read_length( $s, $p );
				self::expect( $s, $start, '"' );
				$class = substr( $s, $start + 1, $clen );
				$p2    = $start + 1 + $clen;
				if ( 'E' === $type ) {
					self::expect( $s, $p2, '";' );
					$p = $p2 + 2;
					return 'E:' . $clen . ':"' . $class . '";';
				}
				self::expect( $s, $p2, '":' );
				list( $n, $brace ) = self::read_length( $s, $p2 + 2, true );
				self::expect( $s, $brace, '{' );
				if ( 'C' === $type ) {
					// Custom serialized payload is opaque; copy as-is.
					$data = substr( $s, $brace + 1, $n );
					self::expect( $s, $brace + 1 + $n, '}' );
					$p = $brace + 1 + $n + 1;
					return 'C:' . $clen . ':"' . $class . '":' . $n . ':{' . $data . '}';
				}
				$p   = $brace + 1;
				$out = 'O:' . $clen . ':"' . $class . '":' . $n . ':{';
				for ( $i = 0; $i < $n * 2; $i++ ) {
					$out .= self::walk( $s, $p, $pairs );
				}
				self::expect( $s, $p, '}' );
				$p++;
				return $out . '}';
		}
		throw new Exception( 'unknown token' );
	}

	/**
	 * Parse "x:123:" at $p (or "123:" when $bare). Returns [number, position after the colon].
	 */
	private static function read_length( $s, $p, $bare = false ) {
		$from  = $bare ? $p : $p + 2;
		$colon = strpos( $s, ':', $from );
		if ( false === $colon ) {
			throw new Exception( 'bad length' );
		}
		$num = substr( $s, $from, $colon - $from );
		if ( ! ctype_digit( $num ) ) {
			throw new Exception( 'bad length' );
		}
		return array( (int) $num, $colon + 1 );
	}

	private static function expect( $s, $p, $token ) {
		if ( substr( $s, $p, strlen( $token ) ) !== $token ) {
			throw new Exception( 'unexpected token' );
		}
	}

	/**
	 * Run the replacement across every text column of the given tables, in chunks.
	 */
	public static function tables_step( array &$state, array $tables, array $pairs, $deadline, ASBS_Job $job, $dry_run = false ) {
		global $wpdb;
		$state = wp_parse_args( $state, array( 'ti' => 0, 'init' => false, 'pk' => array(), 'cols' => array(), 'last' => null, 'offset' => 0, 'updated' => 0 ) );
		if ( ! $pairs ) {
			return true;
		}

		while ( time() < $deadline ) {
			if ( $state['ti'] >= count( $tables ) ) {
				return true;
			}
			$table = $tables[ $state['ti'] ];

			if ( ! $state['init'] ) {
				$state['pk']     = ASBS_Database::primary_key( $table );
				$state['cols']   = array();
				$state['last']   = null;
				$state['offset'] = 0;
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A ) as $col ) {
					if ( preg_match( '/char|text|enum|set/i', $col['Type'] ) && ! in_array( $col['Field'], $state['pk'], true ) ) {
						$state['cols'][] = $col['Field'];
					}
				}
				$state['init'] = true;
				if ( ! $state['pk'] || ! $state['cols'] ) {
					if ( ! $state['pk'] && $state['cols'] ) {
						$job->log( sprintf( 'Skipped %s (no primary key).', $table ) );
					}
					$state['ti']++;
					$state['init'] = false;
					continue;
				}
			}

			$pk   = $state['pk'];
			$cols = array_merge( $pk, $state['cols'] );
			$sql  = 'SELECT ' . ASBS_Database::identifiers( $cols ) . ' FROM %i';
			$args = array_merge( $cols, array( $table ) );
			if ( 1 === count( $pk ) && null !== $state['last'] ) {
				$sql .= ' WHERE %i > %s';
				array_push( $args, $pk[0], $state['last'] );
			}
			$sql .= ' ORDER BY ' . ASBS_Database::identifiers( $pk );
			$args = array_merge( $args, $pk );
			if ( 1 === count( $pk ) ) {
				$sql   .= ' LIMIT %d';
				$args[] = self::ROWS;
			} else {
				$sql .= ' LIMIT %d, %d';
				array_push( $args, (int) $state['offset'], self::ROWS );
			}
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared: $sql only contains fixed SQL and %i / %s / %d placeholders; every table, column and value is in $args.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );

			foreach ( (array) $rows as $row ) {
				$set  = array();
				$args = array( $table );
				foreach ( $state['cols'] as $col ) {
					if ( null === $row[ $col ] ) {
						continue;
					}
					$new = self::replace( $row[ $col ], $pairs );
					if ( $new !== $row[ $col ] ) {
						$set[] = '%i = %s';
						array_push( $args, $col, $new );
					}
				}
				if ( $set && $dry_run ) {
					$state['updated']++;
				} elseif ( $set ) {
					$where = array();
					foreach ( $pk as $key ) {
						$where[] = '%i = %s';
						array_push( $args, $key, $row[ $key ] );
					}
					ASBS_Database::query( 'UPDATE %i SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ), ...$args );
					$state['updated']++;
				}
			}

			if ( $rows ) {
				$last             = end( $rows );
				$state['last']    = $last[ $pk[0] ];
				$state['offset'] += count( $rows );
			}
			if ( count( (array) $rows ) < self::ROWS ) {
				$state['ti']++;
				$state['init'] = false;
			}
		}
		return false;
	}
}
