<?php
/**
 * Pure-PHP database export / import / clone that works in small resumable chunks,
 * so no phpMyAdmin or shell access is needed.
 */

defined( 'ABSPATH' ) || exit;

class ASBS_Database {

	/** Written in place of the table prefix so a dump can be imported under any prefix. */
	const PLACEHOLDER = '{{ASB_PREFIX}}';

	const EXPORT_ROWS   = 500;
	const CLONE_ROWS    = 5000;
	const MAX_STATEMENT = 1000000;

	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Backup, restore and staging copy whole tables, which no WordPress API (options, posts...) can do; results must never be cached.
	// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Queries are prepared with placeholders built by this class (see below).
	// phpcs:disable WordPress.WP.AlternativeFunctions -- Writes/reads database dumps of any size line by line (append + streaming read); WP_Filesystem has no streaming API.
	/*
	 * All queries go through $wpdb. Values, table names and column names are passed to
	 * $wpdb->prepare() (%s, %d and %i placeholders). The only statements that are not
	 * prepared are the lines of a database dump written by this plugin (import_step()),
	 * whose values were escaped with esc_sql() when the dump was made.
	 */

	/**
	 * Run a statement. With $args, $sql is a template with placeholders for $wpdb->prepare().
	 * Returns the number of affected rows.
	 */
	public static function query( $sql, ...$args ) {
		global $wpdb;
		if ( $args ) {
			$sql = $wpdb->prepare( $sql, $args );
		}
		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql was prepared above, or is a fixed statement of this class, or a line of a dump this plugin wrote (values escaped with esc_sql() at export).
		$result   = $wpdb->query( $sql );
		$wpdb->suppress_errors( $suppress );
		if ( false === $result ) {
			throw new Exception( esc_html( $wpdb->last_error ) );
		}
		return (int) $result;
	}

	/**
	 * Escape a value for a statement written to a dump file.
	 */
	public static function escape( $value ) {
		global $wpdb;
		// esc_sql() hides "%" behind a placeholder that is only valid during this request;
		// the dump is imported in a later request, so store the plain escaped value.
		return $wpdb->remove_placeholder_escape( esc_sql( (string) $value ) );
	}

	/**
	 * "%i, %i, ..." — one identifier placeholder per name.
	 */
	public static function identifiers( array $names ) {
		return implode( ', ', array_fill( 0, count( $names ), '%i' ) );
	}

	/**
	 * Base tables that start with the given prefix.
	 */
	public static function tables( $prefix, $skip_foreign = false ) {
		global $wpdb;
		$tables = array();
		foreach ( (array) $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ) as $row ) {
			if ( 'BASE TABLE' !== $row[1] || 0 !== strpos( $row[0], $prefix ) ) {
				continue;
			}
			if ( $skip_foreign && ASBS_Helpers::is_foreign_table( $row[0] ) ) {
				continue;
			}
			$tables[] = $row[0];
		}
		return $tables;
	}

	/**
	 * Tables belonging to the live site.
	 */
	public static function live_tables() {
		global $wpdb;
		return self::tables( $wpdb->prefix, true );
	}

	/**
	 * Live tables with name, rows and size, for the table picker.
	 */
	public static function table_stats() {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS name, TABLE_ROWS AS rows_count, (DATA_LENGTH + INDEX_LENGTH) AS size FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s', DB_NAME ), ARRAY_A );
		$live  = array_flip( self::live_tables() );
		$stats = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $live[ $row['name'] ] ) ) {
				$stats[ $row['name'] ] = array( 'rows' => (int) $row['rows_count'], 'size' => (float) $row['size'] );
			}
		}
		ksort( $stats );
		return $stats;
	}

	public static function primary_key( $table ) {
		global $wpdb;
		$keys = $wpdb->get_results( $wpdb->prepare( "SHOW KEYS FROM %i WHERE Key_name = 'PRIMARY'", $table ), ARRAY_A );
		usort( $keys, function ( $a, $b ) {
			return (int) $a['Seq_in_index'] - (int) $b['Seq_in_index'];
		} );
		return wp_list_pluck( $keys, 'Column_name' );
	}

	public static function drop_tables( $prefix ) {
		self::query( 'SET foreign_key_checks = 0' );
		foreach ( self::tables( $prefix ) as $table ) {
			self::query( 'DROP TABLE IF EXISTS %i', $table );
		}
	}

	/**
	 * Dump tables into an SQL file, one statement per line. Returns true when finished.
	 */
	public static function export_step( array &$state, $file, array $tables, $prefix, $deadline, array $filters = array() ) {
		global $wpdb;
		$state = wp_parse_args( $state, array( 'ti' => 0, 'created' => false, 'pk' => array(), 'last' => null, 'offset' => 0, 'rows' => 0 ) );
		$fh    = fopen( $file, 'ab' );
		if ( ! $fh ) {
			throw new Exception( esc_html__( 'Could not write the database dump file.', 'mg-true-backup' ) );
		}

		while ( time() < $deadline ) {
			if ( $state['ti'] >= count( $tables ) ) {
				fclose( $fh );
				return true;
			}
			$table  = $tables[ $state['ti'] ];
			$target = '`' . self::PLACEHOLDER . substr( $table, strlen( $prefix ) ) . '`';

			if ( ! $state['created'] ) {
				$row    = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
				$create = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . $target, $row[1] );
				$create = str_replace( array( "\r\n", "\n", "\r" ), ' ', $create );
				fwrite( $fh, "DROP TABLE IF EXISTS {$target};\n{$create};\n" );
				$state['created'] = true;
				$state['pk']      = self::primary_key( $table );
				$state['last']    = null;
				$state['offset']  = 0;
			}

			$pk    = $state['pk'];
			$args  = array( $table );
			$where = array();
			if ( isset( $filters[ $table ] ) ) {
				// Fixed conditions written in ASBS_Backup (no user input).
				$where[] = '(' . $filters[ $table ] . ')';
			}
			if ( 1 === count( $pk ) && null !== $state['last'] ) {
				// Resume after the last exported key (faster than OFFSET on big tables).
				$where[] = '%i > %s';
				array_push( $args, $pk[0], $state['last'] );
			}
			$sql = 'SELECT * FROM %i' . ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' );
			if ( $pk ) {
				$sql .= ' ORDER BY ' . self::identifiers( $pk );
				$args = array_merge( $args, $pk );
			}
			if ( 1 === count( $pk ) ) {
				$sql   .= ' LIMIT %d';
				$args[] = self::EXPORT_ROWS;
			} else {
				$sql .= ' LIMIT %d, %d';
				array_push( $args, (int) $state['offset'], self::EXPORT_ROWS );
			}
			// phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- Prepared: $sql only contains fixed SQL and %i / %s / %d placeholders; every table, column and value is in $args.
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
			if ( $wpdb->last_error ) {
				throw new Exception( esc_html( sprintf( 'Export of %s failed: %s', $table, $wpdb->last_error ) ) );
			}

			if ( $rows ) {
				$head   = "INSERT INTO {$target} (`" . implode( '`, `', array_keys( $rows[0] ) ) . '`) VALUES ';
				$values = array();
				$length = 0;
				foreach ( $rows as $row ) {
					$vals = array();
					foreach ( $row as $value ) {
						$vals[] = null === $value ? 'NULL' : "'" . self::escape( $value ) . "'";
					}
					$tuple    = '(' . implode( ',', $vals ) . ')';
					$values[] = $tuple;
					$length  += strlen( $tuple );
					if ( $length > self::MAX_STATEMENT ) {
						fwrite( $fh, $head . implode( ',', $values ) . ";\n" );
						$values = array();
						$length = 0;
					}
				}
				if ( $values ) {
					fwrite( $fh, $head . implode( ',', $values ) . ";\n" );
				}
				$last             = end( $rows );
				$state['last']    = 1 === count( $pk ) ? $last[ $pk[0] ] : null;
				$state['offset'] += count( $rows );
				$state['rows']   += count( $rows );
			}

			if ( count( $rows ) < self::EXPORT_ROWS ) {
				$state['ti']++;
				$state['created'] = false;
			}
		}
		fclose( $fh );
		return false;
	}

	/**
	 * Import an SQL dump produced by export_step(), swapping the placeholder for $prefix.
	 */
	public static function import_step( array &$state, $file, $prefix, $deadline, ASBS_Job $job ) {
		$state = wp_parse_args( $state, array( 'pos' => 0, 'errors' => 0 ) );
		$fh    = fopen( $file, 'rb' );
		if ( ! $fh ) {
			throw new Exception( esc_html__( 'Could not read the database dump.', 'mg-true-backup' ) );
		}
		fseek( $fh, (int) $state['pos'] );
		self::query( 'SET foreign_key_checks = 0' );
		self::query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );

		while ( time() < $deadline ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				fclose( $fh );
				return true;
			}
			$state['pos'] = ftell( $fh );
			$line         = rtrim( $line, "\r\n" );
			if ( '' === $line || 0 === strpos( $line, '--' ) ) {
				continue;
			}
			$at = strpos( $line, '`' . self::PLACEHOLDER );
			if ( false !== $at && $at < 64 ) {
				$line = substr_replace( $line, '`' . $prefix, $at, strlen( self::PLACEHOLDER ) + 1 );
			}
			try {
				// A statement from a dump written by export_step(): values were escaped there.
				self::query( $line );
			} catch ( Exception $e ) {
				if ( 0 === strpos( $line, 'CREATE TABLE' ) && false !== stripos( $e->getMessage(), 'collation' ) ) {
					// Older MySQL servers lack newer collations; fall back to a universal one.
					self::query( str_replace( array( 'utf8mb4_unicode_520_ci', 'utf8mb4_0900_ai_ci' ), 'utf8mb4_unicode_ci', $line ) );
				} else {
					$state['errors']++;
					if ( $state['errors'] <= 20 ) {
						$job->log( 'SQL error: ' . ASBS_Helpers::error_text( $e ) );
					}
				}
			}
		}
		$state['size'] = filesize( $file );
		fclose( $fh );
		return false;
	}

	/**
	 * Copy tables to a new prefix inside the same database (used for staging).
	 */
	public static function clone_step( array &$state, array $tables, $from, $to, $deadline ) {
		$state = wp_parse_args( $state, array( 'ti' => 0, 'created' => false, 'offset' => 0, 'pk' => array() ) );
		self::query( 'SET foreign_key_checks = 0' );
		self::query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );

		while ( time() < $deadline ) {
			if ( $state['ti'] >= count( $tables ) ) {
				return true;
			}
			$source = $tables[ $state['ti'] ];
			$target = $to . substr( $source, strlen( $from ) );
			if ( ! $state['created'] ) {
				self::query( 'DROP TABLE IF EXISTS %i', $target );
				self::query( 'CREATE TABLE %i LIKE %i', $target, $source );
				$state['created'] = true;
				$state['offset']  = 0;
				$state['pk']      = self::primary_key( $source );
			}
			$pk     = $state['pk'];
			$copied = self::query(
				'INSERT INTO %i SELECT * FROM %i' . ( $pk ? ' ORDER BY ' . self::identifiers( $pk ) : '' ) . ' LIMIT %d, %d',
				...array_merge( array( $target, $source ), $pk, array( (int) $state['offset'], self::CLONE_ROWS ) )
			);
			$state['offset'] += self::CLONE_ROWS;
			if ( $copied < self::CLONE_ROWS ) {
				$state['ti']++;
				$state['created'] = false;
			}
		}
		return false;
	}

	/**
	 * After importing/cloning under a different prefix, rename prefix-bound keys
	 * (user roles option and capability user meta) so logins keep working.
	 */
	public static function fix_prefix_keys( $table_prefix, $old, $new ) {
		if ( $old === $new || '' === $old ) {
			return;
		}
		$options  = $table_prefix . 'options';
		$usermeta = $table_prefix . 'usermeta';
		if ( self::table_exists( $options ) ) {
			self::query( 'UPDATE %i SET option_name = %s WHERE option_name = %s', $options, $new . 'user_roles', $old . 'user_roles' );
		}
		if ( self::table_exists( $usermeta ) ) {
			self::query(
				'UPDATE %i SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s',
				$usermeta,
				$new,
				strlen( $old ) + 1,
				$GLOBALS['wpdb']->esc_like( $old ) . '%'
			);
		}
	}

	/**
	 * Replace the live tables with the ones prepared under $tmp prefix, in one atomic
	 * RENAME so the site never sees a half-swapped database. Live tables that have no
	 * temporary counterpart are left alone.
	 */
	public static function swap_in( $tmp ) {
		global $wpdb;
		self::drop_tables( ASBS_Helpers::OLD_PREFIX );
		$renames = array();
		$names   = array();
		foreach ( self::tables( $tmp ) as $table ) {
			$suffix = substr( $table, strlen( $tmp ) );
			$live   = $wpdb->prefix . $suffix;
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $live ) ) ) ) {
				$renames[] = '%i TO %i';
				array_push( $names, $live, ASBS_Helpers::OLD_PREFIX . $suffix );
			}
			$renames[] = '%i TO %i';
			array_push( $names, $table, $live );
		}
		if ( $renames ) {
			self::query( 'RENAME TABLE ' . implode( ', ', $renames ), ...$names );
		}
		self::drop_tables( ASBS_Helpers::OLD_PREFIX );
		wp_cache_flush();
	}

	public static function table_exists( $table ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	public static function get_option_raw( $table_prefix, $name ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s LIMIT 1', $table_prefix . 'options', $name ) );
	}

	public static function set_option_raw( $table_prefix, $name, $value ) {
		global $wpdb;
		$table = $table_prefix . 'options';
		$count = self::query( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $table, $value, $name );
		// UPDATE reports 0 rows when the value is unchanged, so check existence explicitly.
		if ( 0 === $count && ! $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $table, $name ) ) ) {
			self::query( 'INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $table, $name, $value, 'yes' );
		}
	}
}
