<?php
/**
 * Append-only ZIP writer.
 *
 * ZipArchive rewrites the entire archive every time it is opened and closed,
 * which makes incremental (multi-request) backups quadratic: each batch gets
 * slower as the archive grows, eventually exceeding the web-server timeout.
 *
 * This writer instead APPENDS each entry exactly once (stored / no
 * compression) and records the central-directory data to a side file, writing
 * the central directory + end-of-central-directory only at the very end. Build
 * time is therefore linear and every step is bounded by the bytes added in
 * that step. ZIP64 structures are emitted when sizes/offsets exceed 4 GB so it
 * works on large sites. The output is a standard .zip readable by unzip and by
 * PHP's ZipArchive (used on restore).
 *
 * @package WP_Clone_Backup
 */

if (!defined('ABSPATH')) {
	die('No direct access allowed');
}

class WPCB_Zip_Writer {

	/** Values >= this need ZIP64. Lowered only by tests to exercise the path. */
	public static $zip64_threshold = 4294967295; // 0xFFFFFFFF
	public static $count_threshold  = 65535;       // 0xFFFF

	const UINT32_MAX = 4294967295;

	private static function needs64($v) {
		return $v >= self::$zip64_threshold;
	}

	/**
	 * Little-endian uint32, computed without integer math so it is correct even
	 * on 32-bit PHP where values >= 2^31 become floats (which pack('V') would
	 * mangle). This is what makes large (>2 GB) archives valid on 32-bit hosts.
	 *
	 * @param int|float $v
	 * @return string 4 bytes
	 */
	private static function u32($v) {
		$v  = (float) $v;
		$b0 = (int) fmod($v, 256); $v = floor($v / 256);
		$b1 = (int) fmod($v, 256); $v = floor($v / 256);
		$b2 = (int) fmod($v, 256); $v = floor($v / 256);
		$b3 = (int) fmod($v, 256);
		return chr($b0) . chr($b1) . chr($b2) . chr($b3);
	}

	/**
	 * Little-endian uint64 (32-bit safe), as low 32 bits followed by high 32 bits.
	 *
	 * @param int|float $v
	 * @return string 8 bytes
	 */
	private static function u64($v) {
		$v  = (float) $v;
		$lo = fmod($v, 4294967296.0);
		$hi = floor($v / 4294967296.0);
		return self::u32($lo) . self::u32($hi);
	}

	/**
	 * DOS date/time for a timestamp.
	 *
	 * @return array{0:int,1:int} [dos_time, dos_date]
	 */
	private static function dos_time($ts) {
		$ts = (int) $ts;
		$y  = (int) gmdate('Y', $ts);
		if ($y < 1980) {
			return array(0, 0x21); // 1980-01-01
		}
		$dt = ((int) gmdate('H', $ts) << 11) | ((int) gmdate('i', $ts) << 5) | ((int) gmdate('s', $ts) >> 1);
		$dd = (($y - 1980) << 9) | ((int) gmdate('n', $ts) << 5) | (int) gmdate('j', $ts);
		return array($dt & 0xFFFF, $dd & 0xFFFF);
	}

	/**
	 * Append one stored entry whose data comes from a file.
	 *
	 * @param resource $zip_fh   Append handle on the archive.
	 * @param resource $cdir_fh  Append handle on the central-directory side file.
	 * @param int      $offset   Current archive offset (start of this entry).
	 * @param string   $abs      Absolute source path.
	 * @param string   $name     Entry name inside the archive.
	 * @return int New archive offset, or the unchanged offset if unreadable.
	 */
	public static function append_file($zip_fh, $cdir_fh, $offset, $abs, $name) {
		if (!is_file($abs) || !is_readable($abs)) {
			return $offset;
		}
		// Float-safe size: (int) filesize() sign-flips on a >2 GB file under 32-bit
		// PHP, which would both mis-declare the header and skip ZIP64.
		$size = (float) sprintf('%u', (int) @filesize($abs));
		$mt   = self::dos_time(@filemtime($abs) ?: time());

		// Can we seek back into the archive to patch the header after writing? Only
		// on a seekable handle AND 64-bit PHP (so every byte offset fits in an int
		// that fseek can address). When true we compute the CRC over the bytes we
		// ACTUALLY write and patch it into the header afterwards — so a live file
		// that grows/shrinks mid-copy can never leave a header CRC that disagrees
		// with the stored bytes (a silently corrupt entry that "verified" fine).
		$meta     = stream_get_meta_data($zip_fh);
		$seekable = !empty($meta['seekable']) && PHP_INT_SIZE >= 8;

		if (!$seekable) {
			// Legacy path (non-seekable / 32-bit): CRC from a full pre-read, then
			// the copy is zero-padded/truncated to EXACTLY $size so later offsets
			// never shift. Worst case is one stale-CRC entry, never a broken zip.
			$crc     = hexdec(hash_file('crc32b', $abs));
			$written = self::write_local_header($zip_fh, $name, $crc, $size, $mt, $offset);
			self::stream_exact($zip_fh, $abs, $size, $name, null);
			self::write_cdir_record($cdir_fh, $name, $crc, $size, $mt, $offset);
			return $offset + $written + $size;
		}

		// Header first with a placeholder CRC (patched below).
		$written = self::write_local_header($zip_fh, $name, 0, $size, $mt, $offset);

		// Stream EXACTLY $size bytes, hashing what we write.
		$ctx = hash_init('crc32b');
		self::stream_exact($zip_fh, $abs, $size, $name, $ctx);
		$crc = hexdec(hash_final($ctx));

		// Patch the 4-byte CRC field (14 bytes into the local header), then return
		// to the archive tail to keep appending.
		fseek($zip_fh, (int) $offset + 14);
		fwrite($zip_fh, self::u32($crc));
		fseek($zip_fh, 0, SEEK_END);

		self::write_cdir_record($cdir_fh, $name, $crc, $size, $mt, $offset);
		return $offset + $written + $size;
	}

	/**
	 * Copy EXACTLY $size bytes of $abs into the archive handle: extra growth is
	 * ignored and a shrunken file is zero-padded, so the bytes written always
	 * match the size declared in the header (later offsets never shift). When a
	 * hash context is given, every written byte (data + padding) is fed into it.
	 */
	private static function stream_exact($zip_fh, $abs, $size, $name, $ctx) {
		$remaining = (float) $size;
		$in = fopen($abs, 'rb');
		if ($in) {
			while ($remaining > 0 && !feof($in)) {
				$buf = fread($in, (int) min(1024 * 512, $remaining));
				if (false === $buf || '' === $buf) {
					break;
				}
				fwrite($zip_fh, $buf);
				if ($ctx) {
					hash_update($ctx, $buf);
				}
				$remaining -= strlen($buf);
			}
			fclose($in);
		}
		if ($remaining > 0) {
			if (class_exists('WPCB_Logger')) {
				WPCB_Logger::write('ZIP: dosya kopya sırasında küçüldü, ' . sprintf('%.0f', $remaining) . ' bayt sıfırla dolduruldu: ' . $name);
			}
			while ($remaining > 0) {
				$pad = (int) min(1024 * 512, $remaining);
				$z   = str_repeat("\0", $pad);
				fwrite($zip_fh, $z);
				if ($ctx) {
					hash_update($ctx, $z);
				}
				$remaining -= $pad;
			}
		}
	}

	/**
	 * Append one stored entry whose data is an in-memory string.
	 *
	 * @return int New archive offset.
	 */
	public static function append_string($zip_fh, $cdir_fh, $offset, $name, $contents) {
		$size = strlen($contents);
		$crc  = hexdec(hash('crc32b', $contents));
		$mt   = self::dos_time(time());

		$written = self::write_local_header($zip_fh, $name, $crc, $size, $mt, $offset);
		fwrite($zip_fh, $contents);

		self::write_cdir_record($cdir_fh, $name, $crc, $size, $mt, $offset);
		return $offset + $written + $size;
	}

	/**
	 * Write a local file header, returning its byte length.
	 *
	 * @return int
	 */
	private static function write_local_header($zip_fh, $name, $crc, $size, array $mt, $offset) {
		$size64 = self::needs64($size);

		$extra = '';
		if ($size64) {
			// ZIP64 extra: uncompressed (8) + compressed (8).
			$extra = pack('vv', 0x0001, 16) . self::u64($size) . self::u64($size);
		}

		$ver       = $size64 ? 45 : 20;
		$store_sz  = $size64 ? self::UINT32_MAX : $size;

		$header  = pack('V', 0x04034b50);  // local file header signature
		$header .= pack('v', $ver);        // version needed
		$header .= pack('v', 0x0800);      // flags: UTF-8 filename
		$header .= pack('v', 0);           // method: stored
		$header .= pack('v', $mt[0]);      // mod time
		$header .= pack('v', $mt[1]);      // mod date
		$header .= self::u32($crc);        // crc-32
		$header .= self::u32($store_sz);   // compressed size
		$header .= self::u32($store_sz);   // uncompressed size
		$header .= pack('v', strlen($name));
		$header .= pack('v', strlen($extra));
		$header .= $name;
		$header .= $extra;

		fwrite($zip_fh, $header);
		return strlen($header);
	}

	/**
	 * Append a central-directory record for an entry to the side file.
	 */
	private static function write_cdir_record($cdir_fh, $name, $crc, $size, array $mt, $offset) {
		$size64   = self::needs64($size);
		$offset64 = self::needs64($offset);

		$z64 = '';
		if ($size64) {
			$z64 .= self::u64($size) . self::u64($size);
		}
		if ($offset64) {
			$z64 .= self::u64($offset);
		}
		$extra = '';
		if ('' !== $z64) {
			$extra = pack('vv', 0x0001, strlen($z64)) . $z64;
		}

		$ver        = ($size64 || $offset64) ? 45 : 20;
		$store_sz   = $size64 ? self::UINT32_MAX : $size;
		$store_off  = $offset64 ? self::UINT32_MAX : $offset;

		$rec  = pack('V', 0x02014b50);   // central file header signature
		$rec .= pack('v', 45);           // version made by
		$rec .= pack('v', $ver);         // version needed
		$rec .= pack('v', 0x0800);       // flags: UTF-8
		$rec .= pack('v', 0);            // method: stored
		$rec .= pack('v', $mt[0]);
		$rec .= pack('v', $mt[1]);
		$rec .= self::u32($crc);
		$rec .= self::u32($store_sz);    // compressed size
		$rec .= self::u32($store_sz);    // uncompressed size
		$rec .= pack('v', strlen($name));
		$rec .= pack('v', strlen($extra));
		$rec .= pack('v', 0);            // comment length
		$rec .= pack('v', 0);            // disk number start
		$rec .= pack('v', 0);            // internal attrs
		$rec .= pack('V', 0);            // external attrs
		$rec .= self::u32($store_off);   // relative offset of local header
		$rec .= $name;
		$rec .= $extra;

		fwrite($cdir_fh, $rec);
	}

	/**
	 * Append the central directory (from the side file) and the
	 * end-of-central-directory records to the archive.
	 *
	 * @param resource $zip_fh    Append handle on the archive.
	 * @param string   $cdir_path Path of the central-directory side file.
	 * @param int      $cd_offset Archive offset where the central directory begins.
	 * @param int      $count     Number of entries.
	 */
	public static function finish($zip_fh, $cdir_path, $cd_offset, $count) {
		$cd_size = (int) filesize($cdir_path);

		// Copy the central directory records into the archive.
		$in = fopen($cdir_path, 'rb');
		if ($in) {
			while (!feof($in)) {
				$buf = fread($in, 1024 * 512);
				if (false === $buf) {
					break;
				}
				fwrite($zip_fh, $buf);
			}
			fclose($in);
		}

		$need_zip64 = self::needs64($cd_offset) || self::needs64($cd_size) || $count >= self::$count_threshold;

		if ($need_zip64) {
			$z64_eocd_offset = $cd_offset + $cd_size;

			// ZIP64 end of central directory record.
			$rec  = pack('V', 0x06064b50);
			$rec .= self::u64(44);            // size of remaining record
			$rec .= pack('v', 45);            // version made by
			$rec .= pack('v', 45);            // version needed
			$rec .= pack('V', 0);             // this disk
			$rec .= pack('V', 0);             // disk with CD start
			$rec .= self::u64($count);        // entries on this disk
			$rec .= self::u64($count);        // total entries
			$rec .= self::u64($cd_size);      // CD size
			$rec .= self::u64($cd_offset);    // CD offset
			fwrite($zip_fh, $rec);

			// ZIP64 EOCD locator.
			$loc  = pack('V', 0x07064b50);
			$loc .= pack('V', 0);             // disk with zip64 eocd
			$loc .= self::u64($z64_eocd_offset);
			$loc .= pack('V', 1);             // total disks
			fwrite($zip_fh, $loc);
		}

		// Regular end of central directory record.
		$eocd_count   = (int) min($count, 0xFFFF);
		$eocd_cd_size = min($cd_size, self::UINT32_MAX);
		$eocd_cd_off  = min($cd_offset, self::UINT32_MAX);

		$eocd  = pack('V', 0x06054b50);
		$eocd .= pack('v', 0);            // this disk
		$eocd .= pack('v', 0);            // disk with CD
		$eocd .= pack('v', $eocd_count);  // entries this disk
		$eocd .= pack('v', $eocd_count);  // total entries
		$eocd .= self::u32($eocd_cd_size);
		$eocd .= self::u32($eocd_cd_off);
		$eocd .= pack('v', 0);            // comment length
		fwrite($zip_fh, $eocd);
	}
}
