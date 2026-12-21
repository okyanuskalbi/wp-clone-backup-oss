<?php
/**
 * Serialization-safe search & replace.
 *
 * When a site moves to a new domain (or path) the old URL is embedded all over
 * the database, including inside PHP-serialized strings such as widget and
 * theme settings. A naive str_replace would corrupt those because the byte
 * length stored in the serialized string would no longer match. This class
 * walks each value recursively, unserializing where needed, so replacements
 * stay valid.
 *
 * The recursive routine is based on the well known GPL "Search-Replace-DB"
 * approach used by interconnect/it and WP-CLI.
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Search_Replace {

	/**
	 * Recursively walk a value, replacing $from with $to, keeping serialized
	 * data valid.
	 *
	 * @param string|string[] $from
	 * @param string|string[] $to
	 * @param mixed           $data
	 * @param bool            $serialised Whether the caller wants the result re-serialized.
	 * @return mixed
	 */
	public static function recursive_replace($from, $to, $data, $serialised = false) {
		try {
			if (is_string($data) && is_serialized($data)) {
				// allowed_classes => false: never instantiate arbitrary objects from
				// imported data. A clone/pull package (or a tampered backup) could
				// otherwise carry a serialized object that triggers a POP-gadget in a
				// plugin loaded on the target during restore. Any object becomes a
				// harmless __PHP_Incomplete_Class, which the object branch below skips.
				$unserialized = @unserialize($data, array('allowed_classes' => false)); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$data = self::recursive_replace($from, $to, $unserialized, true);
			} elseif (is_array($data)) {
				$tmp = array();
				foreach ($data as $key => $value) {
					$tmp[$key] = self::recursive_replace($from, $to, $value, false);
				}
				$data = $tmp;
				unset($tmp);
			} elseif (is_object($data)) {
				if (!($data instanceof __PHP_Incomplete_Class)) {
					$tmp = $data;
					foreach (get_object_vars($data) as $key => $value) {
						$tmp->$key = self::recursive_replace($from, $to, $value, false);
					}
					$data = $tmp;
					unset($tmp);
				}
			} elseif (is_string($data)) {
				$data = str_replace($from, $to, $data);
			}

			if ($serialised) {
				return serialize($data);
			}
		} catch (Exception $e) {
			// On any failure leave the original data untouched.
		}

		return $data;
	}

	/**
	 * Text-like columns of a table (the only ones worth scanning). Binary blob
	 * columns are skipped so we never corrupt them.
	 *
	 * @return array{text:string[],pk:string[]}
	 */
	public static function inspect_columns($table) {
		global $wpdb;
		$clean = str_replace('`', '', $table);
		$cols  = $wpdb->get_results('SHOW COLUMNS FROM `' . $clean . '`');
		$text  = array();
		$pk    = array();
		if (is_array($cols)) {
			foreach ($cols as $col) {
				$type = strtolower($col->Type);
				if (preg_match('/char|text|json|enum|set/', $type) && !preg_match('/blob|binary/', $type)) {
					$text[] = $col->Field;
				}
				if ('PRI' === $col->Key) {
					$pk[] = $col->Field;
				}
			}
		}
		return array('text' => $text, 'pk' => $pk);
	}

	/**
	 * Run the replacement over a slice of one table.
	 *
	 * @param string   $table   Real table name.
	 * @param string[] $text    Text columns to scan.
	 * @param string[] $pk      Primary key columns (may be empty).
	 * @param int      $offset
	 * @param int      $limit
	 * @param string[] $from
	 * @param string[] $to
	 * @return array{rows:int,changed:int}
	 */
	public static function replace_in_table($table, array $text, array $pk, $offset, $limit, array $from, array $to) {
		global $wpdb;

		$clean = str_replace('`', '', $table);
		if (empty($text)) {
			return array('rows' => 0, 'changed' => 0);
		}

		$order = $pk
			? implode(', ', array_map(function ($c) { return '`' . str_replace('`', '', $c) . '`'; }, $pk))
			: '1';

		$rows = $wpdb->get_results(
			'SELECT * FROM `' . $clean . '` ORDER BY ' . $order . ' LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset,
			ARRAY_A
		);
		if (empty($rows)) {
			return array('rows' => 0, 'changed' => 0);
		}

		$changed_rows = 0;
		foreach ($rows as $row) {
			$update = array();
			foreach ($text as $col) {
				if (!array_key_exists($col, $row) || null === $row[$col]) {
					continue;
				}
				$new = self::recursive_replace($from, $to, $row[$col]);
				if ($new !== $row[$col]) {
					$update[$col] = $new;
				}
			}

			if (!empty($update)) {
				$where = array();
				if ($pk) {
					foreach ($pk as $k) {
						$where[$k] = $row[$k];
					}
				} else {
					// No primary key: match on the original full row.
					foreach ($row as $k => $v) {
						if (null !== $v) {
							$where[$k] = $v;
						}
					}
				}
				$wpdb->update($clean, $update, $where);
				$changed_rows++;
			}
		}

		$total = count($rows);
		unset($rows);
		$wpdb->flush();
		return array('rows' => $total, 'changed' => $changed_rows);
	}

	/**
	 * Build the from/to replacement pairs for a migration given the source and
	 * destination URLs/paths. Order matters: longer/more specific strings first.
	 *
	 * @param array $source { home_url, site_url, abspath }
	 * @param array $dest   { home_url, site_url, abspath }
	 * @return array{from:string[],to:string[]}
	 */
	public static function build_url_replacements(array $source, array $dest) {
		$from = array();
		$to   = array();

		$pairs = array();

		if (!empty($source['home_url']) && !empty($dest['home_url']) && $source['home_url'] !== $dest['home_url']) {
			$pairs[$source['home_url']] = $dest['home_url'];
		}
		if (!empty($source['site_url']) && !empty($dest['site_url']) && $source['site_url'] !== $dest['site_url']) {
			$pairs[$source['site_url']] = $dest['site_url'];
		}
		// Absolute server path (some plugins store it).
		if (!empty($source['abspath']) && !empty($dest['abspath']) && $source['abspath'] !== $dest['abspath']) {
			$pairs[untrailingslashit($source['abspath'])] = untrailingslashit($dest['abspath']);
		}

		// Scheme-agnostic host replacement. The exact URL pairs above only catch
		// the home/site URL's canonical scheme (e.g. https://). Real content also
		// stores http://host, protocol-relative //host, and JSON-escaped
		// \/\/host. Without these, thousands of asset URLs (fonts, images, CSS,
		// SEO/social images) keep pointing at the source domain after a clone —
		// the browser then blocks cross-origin fonts and images break. Replacing
		// the //host token fixes every scheme in one pass.
		$hosts = array();
		foreach (array('home_url', 'site_url') as $k) {
			$sh = !empty($source[$k]) ? wp_parse_url($source[$k], PHP_URL_HOST) : '';
			$dh = !empty($dest[$k]) ? wp_parse_url($dest[$k], PHP_URL_HOST) : '';
			if ($sh && $dh && strtolower($sh) !== strtolower($dh)) {
				$hosts[$sh] = $dh;
			}
		}
		foreach ($hosts as $sh => $dh) {
			$pairs['//' . $sh]   = '//' . $dh;     // http://, https://, and protocol-relative //
			$pairs['\/\/' . $sh] = '\/\/' . $dh;   // JSON-escaped slashes (Elementor/WPBakery blocks)
		}

		// Sort by length desc so e.g. "https://source.example/blog" is handled before
		// "https://source.example", and full URLs before the bare //host token.
		uksort($pairs, function ($a, $b) {
			return strlen($b) - strlen($a);
		});

		foreach ($pairs as $f => $t) {
			$from[] = $f;
			$to[]   = $t;
		}

		return array('from' => $from, 'to' => $to);
	}
}
