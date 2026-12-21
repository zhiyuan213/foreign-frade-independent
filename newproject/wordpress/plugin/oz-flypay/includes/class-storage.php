<?php
namespace OzFly;

defined( 'ABSPATH' ) || exit;

final class Storage {
	public const DB_VERSION = '1';

	public static function install(): void {
		global $wpdb;
		$table    = self::table();
		$charset  = $wpdb->get_charset_collate();
		$sql      = "CREATE TABLE {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			origin VARCHAR(40) NOT NULL,
			source_order BIGINT UNSIGNED NOT NULL,
			wc_order BIGINT UNSIGNED NOT NULL DEFAULT 0,
			payload LONGTEXT NOT NULL,
			fingerprint VARCHAR(64) NOT NULL,
			token VARCHAR(64) NOT NULL,
			token_expires BIGINT UNSIGNED NOT NULL DEFAULT 0,
			invoice_id VARCHAR(64) NOT NULL DEFAULT '',
			tx_id VARCHAR(64) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			refunded BIGINT UNSIGNED NOT NULL DEFAULT 0,
			sync_state VARCHAR(20) NOT NULL DEFAULT 'none',
			attempts INT UNSIGNED NOT NULL DEFAULT 0,
			next_attempt BIGINT UNSIGNED NOT NULL DEFAULT 0,
			last_error TEXT NULL,
			created BIGINT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			UNIQUE KEY token (token),
			KEY origin_source (origin, source_order),
			KEY wc_order (wc_order)
		) {$charset};";
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( 'ozfly_db_version', self::DB_VERSION, false );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'ozfly_payments';
	}

	public static function insert( array $data ): object {
		global $wpdb;
		$wpdb->insert( self::table(), $data );
		return self::get( (int) $wpdb->insert_id );
	}

	public static function find( string $origin, int $sourceOrder ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE origin=%s AND source_order=%d ORDER BY id DESC LIMIT 1', $origin, $sourceOrder ) );
		return $row ? $row : null;
	}

	public static function byToken( string $token ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE token=%s LIMIT 1', $token ) );
		return $row ? $row : null;
	}

	public static function byOrder( int $wcOrder ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE wc_order=%d ORDER BY id DESC LIMIT 1', $wcOrder ) );
		return $row ? $row : null;
	}

	public static function get( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id=%d', $id ) );
		return $row ? $row : null;
	}

	public static function update( int $id, array $set ): void {
		global $wpdb;
		$wpdb->update( self::table(), $set, array( 'id' => $id ) );
	}
}
