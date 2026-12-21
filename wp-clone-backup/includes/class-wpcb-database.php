<?php
/**
 * Database export / import primitives.
 *
 * Export writes a portable .sql file where:
 *   - every statement lives on a single line terminated by ";\n"
 *     (string values are escaped, so no raw newline ever appears inside data,
 *      which makes line-based import safe and resumable);
 *   - table names have their prefix replaced by the token {{WPCB_PREFIX}} so a
 *     backup can be restored onto a site that uses a different table prefix.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Database {

	const PREFIX_TOKEN = '{{WPCB_PREFIX}}';

	/**
	 * Tables belonging to this WordPress install (matched by table prefix).
	 *
	 * @return string[]
	 */
	public static function get_tables() {
		global $wpdb;
		$prefix = $wpdb->prefix;
		$like   = $wpdb->esc_like($prefix) . '%';
		$tables = $wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s', $like));
		return is_array($tables) ? $tables : array();
	}

	/**
	 * Number of rows in a table.
	 *
	 * @return int
	 */
	public static function count_rows($table) {
		global $wpdb;
		// Table name comes from SHOW TABLES, so it is trusted; it still cannot
		// be parameterised, hence backtick-quoting.
		return (int) $wpdb->get_var('SELECT COUNT(*) FROM `' . str_replace('`', '', $table) . '`');
	}

	/**
	 * Estimated on-disk size (bytes) of this site's tables, from
	 * information_schema. Used by the pre-backup scan to report the total size
	 * before any work starts. Returned as a float so multi-GB databases stay
	 * exact on 32-bit PHP.
	 *
	 * @return float
	 */
	public static function estimate_size() {
		global $wpdb;
		$like = $wpdb->esc_like($wpdb->prefix) . '%';
		$size = $wpdb->get_var($wpdb->prepare(
			'SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = %s AND table_name LIKE %s',
			DB_NAME,
			$like
		));
		return (null === $size) ? 0.0 : (float) $size;
	}

	/**
	 * Replace the live prefix at the start of a table name with the portable
	 * token.
	 *
	 * @return string
	 */
	private static function tokenize($table) {
		global $wpdb;
		$prefix = $wpdb->prefix;
		if (0 === strpos($table, $prefix)) {
			return self::PREFIX_TOKEN . substr($table, strlen($prefix));
		}
		return $table;
	}

	/**
	 * Write the .sql header (charset + session flags) to an open handle.
	 */
	public static function write_header($handle) {
		global $wpdb;
		$lines = array(
			'-- WP Clone & Backup SQL dump',
			'-- Source prefix: ' . $wpdb->prefix,
			'-- Generated: ' . gmdate('Y-m-d H:i:s') . ' UTC',
			'SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";',
			'SET FOREIGN_KEY_CHECKS = 0;',
			'SET NAMES ' . ('utf8mb4' === $wpdb->charset ? 'utf8mb4' : 'utf8') . ';',
		);
		fwrite($handle, implode("\n", $lines) . "\n");
	}

	/**
	 * Write a footer that re-enables constraint checks.
	 */
	public static function write_footer($handle) {
		fwrite($handle, "SET FOREIGN_KEY_CHECKS = 1;\n");
	}

	/**
	 * Write DROP TABLE + CREATE TABLE (single line, tokenized) for a table.
	 *
	 * @return bool
	 */
	public static function write_create_table($handle, $table) {
		global $wpdb;
		$clean  = str_replace('`', '', $table);
		$create = $wpdb->get_row('SHOW CREATE TABLE `' . $clean . '`', ARRAY_N);
		if (!is_array($create) || !isset($create[1])) {
			return false;
		}
		$create_sql = $create[1];

		// Collapse the multi-line CREATE statement onto one line.
		$create_sql = preg_replace('/\s+/', ' ', $create_sql);

		// Tokenise the table name (it appears as `prefix_name` after CREATE TABLE).
		$token_name = self::tokenize($table);
		$create_sql = str_replace('`' . $clean . '`', '`' . $token_name . '`', $create_sql);

		fwrite($handle, 'DROP TABLE IF EXISTS `' . $token_name . "`;\n");
		fwrite($handle, $create_sql . ";\n");
		return true;
	}

	/**
	 * Return a single-column integer primary key suitable for fast keyset
	 * pagination (e.g. ID, meta_id, option_id). Returns '' when the table has
	 * no such key, in which case OFFSET pagination is used instead.
	 *
	 * @return string
	 */
	public static function get_keyset_column($table) {
		global $wpdb;
		$clean = str_replace('`', '', $table);
		$cols  = $wpdb->get_results('SHOW COLUMNS FROM `' . $clean . '`');
		if (!is_array($cols)) {
			return '';
		}
		$pk = array();
		foreach ($cols as $c) {
			if ('PRI' === $c->Key) {
				$pk[] = $c;
			}
		}
		if (1 !== count($pk)) {
			return '';
		}
		return preg_match('/int/i', $pk[0]->Type) ? $pk[0]->Field : '';
	}

	/**
	 * Write a batch of rows as multi-row INSERT statements (each statement on a
	 * single line, byte-capped).
	 */
	private static function emit_inserts($handle, $token_name, array $rows) {
		global $wpdb;

		$columns  = array_keys($rows[0]);
		$col_list = '`' . implode('`, `', array_map(function ($c) {
			return str_replace('`', '', $c);
		}, $columns)) . '`';

		$buffer    = '';
		$value_set = array();
		$max_bytes = 512 * 1024;

		$flush = function () use (&$buffer, &$value_set, $handle, $token_name, $col_list) {
			if (empty($value_set)) {
				return;
			}
			fwrite($handle, 'INSERT INTO `' . $token_name . '` (' . $col_list . ') VALUES ' . implode(', ', $value_set) . ";\n");
			$value_set = array();
			$buffer    = '';
		};

		foreach ($rows as $row) {
			$vals = array();
			foreach ($row as $value) {
				// real_escape turns newlines into \n sequences, so each
				// statement stays on a single line (safe for line-based import).
				$vals[] = (null === $value) ? 'NULL' : "'" . $wpdb->_real_escape($value) . "'";
			}
			$tuple       = '(' . implode(', ', $vals) . ')';
			$value_set[] = $tuple;
			$buffer     .= $tuple;
			if (strlen($buffer) >= $max_bytes) {
				$flush();
			}
		}
		$flush();
	}

	/**
	 * Write up to $limit rows starting at $offset (OFFSET pagination - used for
	 * tables without a suitable integer primary key). Returns rows written.
	 *
	 * @return int
	 */
	public static function write_rows($handle, $table, $offset, $limit) {
		global $wpdb;
		$clean = str_replace('`', '', $table);
		$rows  = $wpdb->get_results(
			'SELECT * FROM `' . $clean . '` LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset,
			ARRAY_A
		);
		if (empty($rows)) {
			return 0;
		}
		self::emit_inserts($handle, self::tokenize($table), $rows);
		$total = count($rows);
		unset($rows);
		$wpdb->flush();
		return $total;
	}

	/**
	 * Write up to $limit rows using keyset pagination (WHERE pk > $last ORDER BY
	 * pk). This stays fast no matter how deep into a huge table we are, unlike
	 * OFFSET which slows down linearly.
	 *
	 * @return array{written:int,last:mixed}
	 */
	public static function write_rows_keyset($handle, $table, $pk, $last, $limit) {
		global $wpdb;
		$clean = str_replace('`', '', $table);
		$pkc   = str_replace('`', '', $pk);

		$where = '';
		if (null !== $last) {
			$bound = is_numeric($last) ? $last : "'" . $wpdb->_real_escape($last) . "'";
			$where = ' WHERE `' . $pkc . '` > ' . $bound;
		}
		$rows = $wpdb->get_results(
			'SELECT * FROM `' . $clean . '`' . $where . ' ORDER BY `' . $pkc . '` ASC LIMIT ' . (int) $limit,
			ARRAY_A
		);
		if (empty($rows)) {
			return array('written' => 0, 'last' => $last);
		}
		self::emit_inserts($handle, self::tokenize($table), $rows);

		$last_row = $rows[count($rows) - 1];
		$new_last = array_key_exists($pk, $last_row) ? $last_row[$pk] : $last;
		$total    = count($rows);
		unset($rows);
		$wpdb->flush();
		return array('written' => $total, 'last' => $new_last);
	}

	// -----------------------------------------------------------------------
	// Import
	// -----------------------------------------------------------------------

	/**
	 * Execute statements from a .sql file starting at a byte offset, stopping
	 * after roughly $max_bytes have been read. Token prefixes are rewritten to
	 * $target_prefix on the fly.
	 *
	 * @return array{offset:int,done:bool,queries:int,errors:string[]}
	 */
	public static function import_chunk($sql_path, $offset, $target_prefix, $max_bytes) {
		global $wpdb;

		$result = array('offset' => $offset, 'done' => false, 'queries' => 0, 'errors' => array());

		$fh = fopen($sql_path, 'rb');
		if (!$fh) {
			$result['errors'][] = 'SQL dosyası açılamadı.';
			$result['done']     = true;
			return $result;
		}
		if ($offset > 0) {
			fseek($fh, $offset);
		}

		// Silence wpdb error printing during bulk import; we collect them.
		$suppress = $wpdb->suppress_errors(true);
		$show     = $wpdb->hide_errors();

		$read = 0;
		while (($line = fgets($fh)) !== false) {
			$read += strlen($line);
			$stmt  = trim($line);

			if ('' === $stmt || 0 === strpos($stmt, '--')) {
				if ($read >= $max_bytes) {
					break;
				}
				continue;
			}

			$stmt = str_replace(self::PREFIX_TOKEN, $target_prefix, $stmt);

			$ok = $wpdb->query($stmt);
			$result['queries']++;
			if (false === $ok) {
				// Database messages may contain row data. Keep only the SQL file position.
				$result['errors'][] = 'SQL içe aktarma hatası, dosya konumu ' . (int) ftell($fh) . '.';
			}

			if ($read >= $max_bytes) {
				break;
			}
		}

		$result['offset'] = ftell($fh);
		$result['done']   = feof($fh);
		fclose($fh);

		$wpdb->suppress_errors($suppress);
		if (!$show) {
			$wpdb->show_errors();
		}

		return $result;
	}

	/**
	 * After importing with a changed prefix, fix the option/usermeta keys that
	 * embed the old prefix (e.g. wp_user_roles, wp_capabilities, wp_user_level).
	 *
	 * @param string $old_prefix Prefix used inside the dump.
	 * @param string $new_prefix Live prefix.
	 * @return void
	 */
	public static function fix_prefix_in_data($old_prefix, $new_prefix) {
		global $wpdb;
		if ($old_prefix === $new_prefix || '' === $old_prefix) {
			return;
		}

		$options  = $new_prefix . 'options';
		$usermeta = $new_prefix . 'usermeta';

		$wpdb->query($wpdb->prepare(
			"UPDATE `{$options}` SET option_name = CONCAT(%s, SUBSTRING(option_name, %d)) WHERE option_name LIKE %s",
			$new_prefix,
			strlen($old_prefix) + 1,
			$wpdb->esc_like($old_prefix) . '%'
		));

		$wpdb->query($wpdb->prepare(
			"UPDATE `{$usermeta}` SET meta_key = CONCAT(%s, SUBSTRING(meta_key, %d)) WHERE meta_key LIKE %s",
			$new_prefix,
			strlen($old_prefix) + 1,
			$wpdb->esc_like($old_prefix) . '%'
		));
	}
}
