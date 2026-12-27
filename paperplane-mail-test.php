<?php
/**
 * Plugin Name: PaperPlane Mail Test
 * Description: Monitors mail function on client sites. Requires PaperPlane Mail Test Child installed on each site.
 * Version: 1.4.3
 * Requires at least: 5.9
 * Requires PHP: 8.0
 * Author: Paper Plane Factory
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: paperplane-mail-test
 * Domain Path: /languages
 * Update URI: https://github.com/paperplanefactory/paperplane-mail-test/
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ─── Auto-aggiornamenti da GitHub ─────────────────────────────────────────────
require_once __DIR__ . '/vendor/autoload.php';

add_action(
	'init',
	function () {
		$checker = YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
			'https://github.com/paperplanefactory/paperplane-mail-test/',
			__FILE__,
			'paperplane-mail-test'
		);
		$checker->setBranch( 'main' );
		// Usa lo zip allegato alla release (cartella paperplane-mail-test/); se manca, ripiega sullo zip sorgente.
		$checker->getVcsApi()->enableReleaseAssets( '/^paperplane-mail-test\.zip$/' );
	}
);

define( 'PP_MM_OPTION_SITES', 'pp_mm_sites' );
define( 'PP_MM_OPTION_NOTIFY', 'pp_mm_notify_email' );
define( 'PP_MM_CRON_HOOK', 'pp_mm_run_checks' );
define( 'PP_MM_OPTION_WEEKLY_ENABLED', 'pp_mm_weekly_enabled' );
define( 'PP_MM_OPTION_WEEKLY_DAY', 'pp_mm_weekly_day' );
define( 'PP_MM_OPTION_WEEKLY_HOUR', 'pp_mm_weekly_hour' );
define( 'PP_MM_OPTION_WEEKLY_LAST', 'pp_mm_weekly_last_sent' );
define( 'PP_MM_OPTION_SILENT_TEST', 'pp_mm_silent_test_email' );
define( 'PP_MM_OPTION_CLIENT_REPLY_TO', 'pp_mm_client_reply_to' );
define( 'PP_MM_CLIENT_MAX_EMAILS', 5 );

// ─── Cifratura chiavi segrete ─────────────────────────────────────────────────

register_activation_hook(
	__FILE__,
	function () {
		if ( ! extension_loaded( 'openssl' ) ) {
			wp_die( esc_html__( 'PaperPlane Mail Test requires the PHP OpenSSL extension. Please enable it on your server and try again.', 'paperplane-mail-test' ) );
		}
	}
);

function pp_mm_get_encryption_key(): string {
	$salt = defined( 'AUTH_KEY' ) ? AUTH_KEY : ( defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : '' );
	// Non usare siteurl come fallback: è pubblicamente noto e renderebbe la cifratura indovinabile.
	// Se AUTH_KEY non è definita WordPress stesso è rotto; il fallback a '' è coerente col child plugin.
	return hash( 'sha256', $salt . 'pp_mm_v1', true ); // 32 bytes per AES-256
}

function pp_mm_encrypt( string $plaintext ): string {
	if ( ! extension_loaded( 'openssl' ) || $plaintext === '' ) {
		return $plaintext;
	}
	$key = pp_mm_get_encryption_key();
	$iv  = openssl_random_pseudo_bytes( 16 );
	$enc = openssl_encrypt( $plaintext, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
	if ( $enc === false ) {
		return $plaintext;
	}
	return 'enc1:' . base64_encode( $iv . $enc );
}

function pp_mm_decrypt( string $ciphertext ): string {
	if ( ! str_starts_with( $ciphertext, 'enc1:' ) ) {
		return $ciphertext; // plaintext legacy o vuoto
	}
	if ( ! extension_loaded( 'openssl' ) ) {
		return '';
	}
	$key = pp_mm_get_encryption_key();
	$raw = base64_decode( substr( $ciphertext, 5 ) );
	if ( strlen( $raw ) <= 16 ) {
		return '';
	}
	$iv  = substr( $raw, 0, 16 );
	$enc = substr( $raw, 16 );
	$dec = openssl_decrypt( $enc, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
	return $dec !== false ? $dec : '';
}

// ─── Archivio siti (tabelle dedicate) ────────────────────────────────────────
// Dalla 1.2.0 i siti sono in una tabella, una riga per sito con ID stabile. Le azioni usano l'ID
// (non la posizione in un elenco) e ogni scrittura aggiorna solo la riga e le colonne interessate:
// cron, check manuali e modifiche dall'admin non si sovrascrivono più a vicenda.
// Lo storico dei check è in una seconda tabella, conservato per PP_MM_HISTORY_DAYS giorni.
// Tutte le query usano $wpdb->prepare() / insert() / update() / delete(): nessun valore
// arriva nell'SQL senza escaping, e nomi di tabelle e colonne non dipendono mai dall'input.
// I nomi delle tabelle e i frammenti SQL da elenchi fissi sono concatenati: il segnaposto %i richiede WP 6.2.
// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

define( 'PP_MM_DB_VERSION', '3' ); // 2: colonne per gli avvisi al cliente (1.3.0). 3: elimina pp_mm_sites_backup_v1 (1.4.3)
define( 'PP_MM_OPTION_DB_VERSION', 'pp_mm_db_version' );
define( 'PP_MM_HISTORY_DAYS', 90 );

function pp_mm_sites_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'pp_mm_sites';
}

function pp_mm_checks_table(): string {
	global $wpdb;
	return $wpdb->prefix . 'pp_mm_checks';
}

function pp_mm_install_tables(): void {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	$charset = $wpdb->get_charset_collate();
	$sites   = pp_mm_sites_table();
	$checks  = pp_mm_checks_table();
	dbDelta(
		"CREATE TABLE $sites (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		label varchar(191) NOT NULL DEFAULT '',
		url varchar(255) NOT NULL DEFAULT '',
		secret text NOT NULL,
		frequency varchar(10) NOT NULL DEFAULT 'daily',
		last_check bigint(20) unsigned NOT NULL DEFAULT 0,
		last_status varchar(10) NOT NULL DEFAULT '',
		last_message text NOT NULL,
		last_detail text NOT NULL,
		last_check_token varchar(64) NOT NULL DEFAULT '',
		error_since bigint(20) unsigned NOT NULL DEFAULT 0,
		created_at bigint(20) unsigned NOT NULL DEFAULT 0,
		client_emails text NOT NULL,
		client_locale varchar(10) NOT NULL DEFAULT 'it_IT',
		client_recovery tinyint(1) unsigned NOT NULL DEFAULT 1,
		client_alert varchar(10) NOT NULL DEFAULT '',
		PRIMARY KEY  (id),
		KEY last_check (last_check),
		KEY last_status (last_status)
	) $charset;"
	);
	dbDelta(
		"CREATE TABLE $checks (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		site_id bigint(20) unsigned NOT NULL,
		checked_at bigint(20) unsigned NOT NULL,
		status varchar(10) NOT NULL DEFAULT '',
		source varchar(10) NOT NULL DEFAULT '',
		message text NOT NULL,
		detail text NOT NULL,
		PRIMARY KEY  (id),
		KEY site_time (site_id,checked_at),
		KEY checked_at (checked_at)
	) $charset;"
	);
}

function pp_mm_tables_exist(): bool {
	global $wpdb;
	foreach ( array( pp_mm_sites_table(), pp_mm_checks_table() ) as $table ) {
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return false;
		}
	}
	return true;
}

/**
 * Crea/aggiorna le tabelle e migra i dati, una sola volta per versione dello schema.
 * Gira a ogni caricamento (controllo di un'opzione già in memoria): gli aggiornamenti da GitHub
 * non eseguono l'hook di attivazione.
 */
function pp_mm_maybe_upgrade_db(): void {
	$installed = (string) get_option( PP_MM_OPTION_DB_VERSION, '' );
	if ( $installed === PP_MM_DB_VERSION ) {
		return;
	}
	// Lock atomico (add_option fallisce se l'opzione esiste): due richieste contemporanee
	// non eseguono la migrazione due volte. Un lock più vecchio di 5 minuti è considerato abbandonato.
	if ( ! add_option( 'pp_mm_db_upgrading', time(), '', false ) ) {
		if ( time() - (int) get_option( 'pp_mm_db_upgrading' ) < 5 * MINUTE_IN_SECONDS ) {
			return;
		}
		update_option( 'pp_mm_db_upgrading', time(), false );
	}
	try {
		pp_mm_install_tables();
		if ( ! pp_mm_tables_exist() ) {
			return; // Riprova alla richiesta successiva; i dati restano nell'opzione originale.
		}
		if ( pp_mm_migrate_sites_option() ) {
			// Siti già migrati da una versione precedente: la copia dell'elenco originale non serve più
			// e può contenere chiavi in chiaro o di siti eliminati nel frattempo.
			if ( $installed !== '' ) {
				delete_option( 'pp_mm_sites_backup_v1' );
			}
			update_option( PP_MM_OPTION_DB_VERSION, PP_MM_DB_VERSION );
		}
	} finally {
		delete_option( 'pp_mm_db_upgrading' );
	}
}
add_action( 'plugins_loaded', 'pp_mm_maybe_upgrade_db' );

/**
 * Copia i siti dall'opzione pp_mm_sites (≤ 1.1.x) alla tabella, in un'unica transazione.
 * L'elenco originale, con le chiavi cifrate, resta come copia di sicurezza (non caricata in memoria)
 * fino al successivo aggiornamento dello schema.
 * Restituisce false se la migrazione non è riuscita: in quel caso viene ripetuta.
 */
function pp_mm_migrate_sites_option(): bool {
	global $wpdb;
	$old = get_option( PP_MM_OPTION_SITES, null );
	if ( ! is_array( $old ) || empty( $old ) ) {
		delete_option( PP_MM_OPTION_SITES );
		return true;
	}
	// Chiavi in chiaro di installazioni molto vecchie: cifrate prima di salvarle, anche nella copia di sicurezza.
	$old = array_filter( $old, 'is_array' );
	foreach ( $old as $i => $site ) {
		$secret = (string) ( $site['secret'] ?? '' );
		if ( $secret !== '' && ! str_starts_with( $secret, 'enc1:' ) ) {
			$secret = pp_mm_encrypt( $secret );
		}
		$old[ $i ]['secret'] = $secret;
	}
	$existing = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . pp_mm_sites_table() );
	if ( $existing === 0 ) {
		$wpdb->query( 'START TRANSACTION' );
		foreach ( $old as $site ) {
			if ( ! pp_mm_insert_site( $site ) ) {
				$wpdb->query( 'ROLLBACK' );
				return false;
			}
		}
		$wpdb->query( 'COMMIT' );
	}
	add_option( 'pp_mm_sites_backup_v1', $old, '', false );
	delete_option( PP_MM_OPTION_SITES );
	return true;
}

/** Colonne scrivibili della tabella siti e relativo formato per $wpdb. */
function pp_mm_site_columns(): array {
	return array(
		'label'            => '%s',
		'url'              => '%s',
		'secret'           => '%s',
		'frequency'        => '%s',
		'last_check'       => '%d',
		'last_status'      => '%s',
		'last_message'     => '%s',
		'last_detail'      => '%s',
		'last_check_token' => '%s',
		'error_since'      => '%d',
		'created_at'       => '%d',
		'client_emails'    => '%s',
		'client_locale'    => '%s',
		'client_recovery'  => '%d',
		'client_alert'     => '%s',
	);
}

function pp_mm_row_to_site( $row ): array {
	$site = (array) $row;
	foreach ( array( 'id', 'last_check', 'error_since', 'created_at', 'client_recovery' ) as $key ) {
		$site[ $key ] = (int) ( $site[ $key ] ?? 0 );
	}
	return $site;
}

function pp_mm_get_site( int $id ): ?array {
	global $wpdb;
	$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . pp_mm_sites_table() . ' WHERE id = %d', $id ), ARRAY_A );
	return $row ? pp_mm_row_to_site( $row ) : null;
}

/** Inserisce un sito e restituisce il nuovo ID (0 in caso di errore). */
function pp_mm_insert_site( array $site ): int {
	global $wpdb;
	$defaults              = array(
		'label'            => '',
		'url'              => '',
		'secret'           => '',
		'frequency'        => 'daily',
		'last_check'       => 0,
		'last_status'      => '',
		'last_message'     => '',
		'last_detail'      => '',
		'last_check_token' => '',
		'error_since'      => 0,
		'created_at'       => time(),
		'client_emails'    => '',
		'client_locale'    => 'it_IT',
		'client_recovery'  => 1,
		'client_alert'     => '',
	);
	$data                  = array_intersect_key( array_merge( $defaults, $site ), $defaults );
	$data['frequency']     = $data['frequency'] === 'hourly' ? 'hourly' : 'daily';
	$data['client_locale'] = pp_mm_sanitize_client_locale( (string) $data['client_locale'] );
	$columns               = pp_mm_site_columns();
	$formats               = array();
	foreach ( array_keys( $data ) as $key ) {
		$formats[] = $columns[ $key ];
	}
	$ok = $wpdb->insert( pp_mm_sites_table(), $data, $formats );
	return $ok ? (int) $wpdb->insert_id : 0;
}

/**
 * Aggiorna solo le colonne indicate di un sito. $where_extra aggiunge condizioni (es. URL e chiave
 * ancora uguali a quelli controllati). Restituisce il numero di righe aggiornate (0 = nessuna).
 */
function pp_mm_update_site( int $id, array $fields, array $where_extra = array() ): int|false {
	global $wpdb;
	$columns = pp_mm_site_columns();
	$fields  = array_intersect_key( $fields, $columns );
	$where   = array_merge( array( 'id' => $id ), array_intersect_key( $where_extra, $columns ) );
	if ( empty( $fields ) ) {
		return 0;
	}
	$where_formats = array();
	foreach ( array_keys( $where ) as $key ) {
		$where_formats[] = $key === 'id' ? '%d' : $columns[ $key ];
	}
	$fields_formats = array();
	foreach ( array_keys( $fields ) as $key ) {
		$fields_formats[] = $columns[ $key ];
	}
	return $wpdb->update( pp_mm_sites_table(), $fields, $where, $fields_formats, $where_formats );
}

function pp_mm_delete_site( int $id ): void {
	global $wpdb;
	$wpdb->delete( pp_mm_sites_table(), array( 'id' => $id ), array( '%d' ) );
	$wpdb->delete( pp_mm_checks_table(), array( 'site_id' => $id ), array( '%d' ) );
}

function pp_mm_delete_all_sites(): void {
	global $wpdb;
	$wpdb->query( 'DELETE FROM ' . pp_mm_sites_table() );
	$wpdb->query( 'DELETE FROM ' . pp_mm_checks_table() );
}

/** Tutti i siti, in ordine alfabetico (export, report settimanale). */
function pp_mm_get_all_sites(): array {
	global $wpdb;
	$rows = $wpdb->get_results( 'SELECT * FROM ' . pp_mm_sites_table() . " ORDER BY COALESCE(NULLIF(label, ''), url) ASC, id ASC", ARRAY_A );
	return array_map( 'pp_mm_row_to_site', (array) $rows );
}

/**
 * Siti per la lista, con ricerca, filtro per stato, ordinamento e pagine.
 * Ordinamento e filtro accettano solo valori da elenchi fissi (nessun input nell'SQL).
 */
function pp_mm_query_sites( array $args ): array {
	global $wpdb;
	$table  = pp_mm_sites_table();
	$where  = array( '1=1' );
	$params = array();

	$search = trim( (string) ( $args['search'] ?? '' ) );
	if ( $search !== '' ) {
		$like     = '%' . $wpdb->esc_like( $search ) . '%';
		$where[]  = '(label LIKE %s OR url LIKE %s)';
		$params[] = $like;
		$params[] = $like;
	}
	$statuses = array(
		'error'   => "last_status = 'error'",
		'ok'      => "last_status = 'ok'",
		'pending' => "last_status = ''",
	);
	if ( isset( $statuses[ $args['status'] ?? '' ] ) ) {
		$where[] = $statuses[ $args['status'] ];
	}
	$orders   = array(
		'label'      => "COALESCE(NULLIF(label, ''), url)",
		'last_check' => 'last_check',
		'status'     => "FIELD(last_status, 'error', '', 'ok')",
	);
	$orderby  = $orders[ $args['orderby'] ?? '' ] ?? $orders['label'];
	$order    = ( $args['order'] ?? '' ) === 'desc' ? 'DESC' : 'ASC';
	$per_page = max( 1, (int) ( $args['per_page'] ?? 50 ) );
	$offset   = max( 0, ( (int) ( $args['paged'] ?? 1 ) - 1 ) * $per_page );

	$where_sql = implode( ' AND ', $where );
	$count_sql = "SELECT COUNT(*) FROM $table WHERE $where_sql";
	// A parità del criterio scelto, ordine per nome (poi per ID, per pagine stabili).
	$list_sql = "SELECT * FROM $table WHERE $where_sql ORDER BY $orderby $order, {$orders['label']} ASC, id ASC LIMIT %d OFFSET %d";
	$total    = (int) ( $params ? $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) ) : $wpdb->get_var( $count_sql ) );
	$rows     = $wpdb->get_results( $wpdb->prepare( $list_sql, array_merge( $params, array( $per_page, $offset ) ) ), ARRAY_A );

	return array(
		'items' => array_map( 'pp_mm_row_to_site', (array) $rows ),
		'total' => $total,
	);
}

/** Numero di siti con indirizzi del cliente (per l'avviso se manca il Reply-To). */
function pp_mm_count_sites_with_clients(): int {
	global $wpdb;
	return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . pp_mm_sites_table() . " WHERE client_emails <> ''" );
}

/** Numero di siti per stato: all, error, ok, pending. */
function pp_mm_status_counts(): array {
	global $wpdb;
	$counts = array(
		'all'     => 0,
		'error'   => 0,
		'ok'      => 0,
		'pending' => 0,
	);
	$rows   = $wpdb->get_results( 'SELECT last_status, COUNT(*) AS n FROM ' . pp_mm_sites_table() . ' GROUP BY last_status', ARRAY_A );
	foreach ( (array) $rows as $row ) {
		$key            = $row['last_status'] === '' ? 'pending' : $row['last_status'];
		$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + (int) $row['n'];
		$counts['all'] += (int) $row['n'];
	}
	return $counts;
}

/**
 * Siti da controllare, i più in ritardo per primi. Le soglie coincidono con pp_mm_check_threshold().
 */
function pp_mm_get_due_sites( int $now, int $limit ): array {
	global $wpdb;
	$ko            = PP_MM_THRESHOLD_KO;
	$hourly        = PP_MM_THRESHOLD_HOURLY;
	$daily         = PP_MM_THRESHOLD_DAILY;
	$threshold_sql = "CASE WHEN last_status = 'error' THEN %d WHEN frequency = 'hourly' THEN %d ELSE %d END";
	$rows          = $wpdb->get_results(
		$wpdb->prepare(
			'SELECT * FROM ' . pp_mm_sites_table() . "
		WHERE last_check + $threshold_sql <= %d
		ORDER BY last_check + $threshold_sql ASC, id ASC
		LIMIT %d",
			$ko,
			$hourly,
			$daily,
			$now,
			$ko,
			$hourly,
			$daily,
			$limit
		),
		ARRAY_A
	);
	return array_map( 'pp_mm_row_to_site', (array) $rows );
}

function pp_mm_log_check( int $site_id, array $result, string $source ): void {
	global $wpdb;
	$wpdb->insert(
		pp_mm_checks_table(),
		array(
			'site_id'    => $site_id,
			'checked_at' => time(),
			'status'     => $result['success'] ? 'ok' : 'error',
			'source'     => $source === 'manual' ? 'manual' : 'cron',
			// Per i check riusciti il messaggio è sempre lo stesso: non serve conservarlo.
			'message'    => $result['success'] ? '' : (string) ( $result['message'] ?? '' ),
			'detail'     => $result['success'] ? '' : (string) ( $result['detail'] ?? '' ),
		),
		array( '%d', '%d', '%s', '%s', '%s', '%s' )
	);
}

/** Rimuove lo storico più vecchio di PP_MM_HISTORY_DAYS giorni (al massimo una volta al giorno). */
function pp_mm_maybe_purge_history(): void {
	global $wpdb;
	if ( time() - (int) get_option( 'pp_mm_history_purged', 0 ) < DAY_IN_SECONDS ) {
		return;
	}
	$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . pp_mm_checks_table() . ' WHERE checked_at < %d', time() - PP_MM_HISTORY_DAYS * DAY_IN_SECONDS ) );
	update_option( 'pp_mm_history_purged', time(), false );
}

/** Storico di un sito: ultimi check e statistiche sul periodo. */
function pp_mm_get_site_history( int $site_id, int $days, int $limit ): array {
	global $wpdb;
	$table = pp_mm_checks_table();
	$since = time() - $days * DAY_IN_SECONDS;
	$stats = $wpdb->get_row(
		$wpdb->prepare(
			"SELECT COUNT(*) AS total, SUM(status = 'error') AS ko FROM $table WHERE site_id = %d AND checked_at >= %d",
			$site_id,
			$since
		),
		ARRAY_A
	);
	$rows  = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT * FROM $table WHERE site_id = %d ORDER BY checked_at DESC, id DESC LIMIT %d",
			$site_id,
			$limit
		),
		ARRAY_A
	);
	return array(
		'total' => (int) ( $stats['total'] ?? 0 ),
		'ko'    => (int) ( $stats['ko'] ?? 0 ),
		'items' => (array) $rows,
	);
}
// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

// ─── i18n ─────────────────────────────────────────────────────────────────────

add_action(
	'init',
	function () {
		load_plugin_textdomain( 'paperplane-mail-test', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
	}
);

// ─── Validazione URL siti monitorati ─────────────────────────────────────────

/**
 * Accetta solo URL https:// che non puntino a indirizzi IP privati o riservati.
 * Protezione contro SSRF (Server-Side Request Forgery).
 */
function pp_mm_is_url_allowed( string $url ): bool {
	return pp_mm_check_url( $url )['code'] === '';
}

/**
 * Restituisce il primo IPv4 pubblico dell'host, o '' se l'URL non è consentito.
 */
function pp_mm_resolve_allowed_ip( string $url ): string {
	return pp_mm_check_url( $url )['ip'];
}

/** Punycode di un dominio accentato: con intl se c'è, altrimenti con la libreria HTTP di WordPress. '' se non riesce. */
function pp_mm_idn_to_ascii( string $host ): string {
	if ( function_exists( 'idn_to_ascii' ) ) {
		return (string) idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
	}
	// Nome della classe da WordPress 6.2 in poi e nelle versioni precedenti.
	foreach ( array( 'WpOrg\\Requests\\IdnaEncoder', 'Requests_IDNAEncoder' ) as $encoder ) {
		if ( class_exists( $encoder ) ) {
			try {
				return (string) call_user_func( array( $encoder, 'encode' ), $host );
			} catch ( Exception $e ) {
				return '';
			}
		}
	}
	return '';
}

/** Nome host in minuscolo e in ASCII (punycode per i domini accentati), '' se contiene caratteri non ammessi. */
function pp_mm_ascii_host( string $host ): string {
	if ( preg_match( '/[^\x00-\x7F]/', $host ) ) {
		$host = pp_mm_idn_to_ascii( mb_strtolower( $host, 'UTF-8' ) );
	}
	$host = strtolower( $host );
	return preg_match( '/^[a-z0-9]([a-z0-9._-]*[a-z0-9])?$/D', $host ) ? $host : '';
}

/** True se WordPress userà cURL per le richieste HTTPS: serve a pp_mm_remote_post_pinned(). */
function pp_mm_can_pin_ip(): bool {
	if ( ! function_exists( 'curl_init' ) || ! function_exists( 'curl_exec' ) ) {
		return false;
	}
	$version = curl_version(); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_version -- solo verifica del supporto SSL.
	return is_array( $version ) && ( $version['features'] & CURL_VERSION_SSL );
}

/**
 * Valida l'URL e risolve l'host. Restituisce ['ip' => string, 'code' => string]:
 * code è '' se l'URL è consentito, altrimenti il motivo del rifiuto
 * ('https', 'credentials', 'host', 'dns', 'private'; testo in pp_mm_url_error_message()).
 * L'IP restituito va usato per la connessione (pp_mm_remote_post_pinned()): una seconda
 * risoluzione DNS potrebbe dare un altro indirizzo (DNS rebinding) o un IPv6 mai validato.
 */
function pp_mm_check_url( string $url ): array {
	$fail   = function ( string $code ) {
		return array(
			'ip'   => '',
			'code' => $code,
		);
	};
	$parsed = wp_parse_url( $url );
	if ( ! $parsed || ( $parsed['scheme'] ?? '' ) !== 'https' ) {
		return $fail( 'https' );
	}
	// Credenziali nell'URL (https://user:pass@host): verrebbero salvate in chiaro e inviate al sito.
	if ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) ) {
		return $fail( 'credentials' );
	}
	$host = pp_mm_ascii_host( $parsed['host'] ?? '' );
	if ( $host === '' ) {
		return $fail( 'https' );
	}
	if ( in_array( $host, array( 'localhost', '::1' ), true ) ) {
		return $fail( 'private' );
	}
	// Solo IPv4: i siti IPv6-only non sono supportati (limitazione nota).
	$ips = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ? array( $host ) : gethostbynamel( $host );
	if ( empty( $ips ) ) {
		return $fail( 'dns' );
	}
	foreach ( $ips as $ip ) {
		if ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) === false ) {
			continue;
		}
		// 100.64.0.0/10 (CGNAT, RFC 6598) non è coperto dai flag di filter_var() ma è una rete interna (es. Tailscale).
		if ( ( ip2long( $ip ) & 0xFFC00000 ) === 0x64400000 ) {
			continue;
		}
		return array(
			'ip'   => $ip,
			'code' => '',
		);
	}
	return $fail( 'private' );
}

function pp_mm_url_error_message( string $code ): string {
	switch ( $code ) {
		case 'credentials':
			return __( 'Invalid URL: credentials (user:password@) are not allowed in the address.', 'paperplane-mail-test' );
		case 'dns':
			return __( 'The domain does not resolve (DNS): check that the domain is active and its DNS records are correct.', 'paperplane-mail-test' );
		case 'private':
			return __( 'URL not allowed: the domain points to a private or reserved address. Only public sites can be monitored.', 'paperplane-mail-test' );
		default:
			return __( 'Invalid URL. Only https:// addresses pointing to public sites are accepted.', 'paperplane-mail-test' );
	}
}

/**
 * wp_remote_post() con la connessione forzata sull'IP già validato (CURLOPT_RESOLVE).
 * Hostname, SNI e verifica del certificato restano quelli dell'URL.
 */
function pp_mm_remote_post_pinned( string $url, array $args, string $ip ) {
	$parsed = wp_parse_url( $url );
	// Stesso nome host per URL e pin: con un dominio accentato cURL usa la forma punycode e il pin non varrebbe.
	$host  = pp_mm_ascii_host( $parsed['host'] );
	$url   = 'https://' . $host . substr( $url, strlen( 'https://' . $parsed['host'] ) );
	$entry = $host . ':' . ( $parsed['port'] ?? 443 ) . ':' . $ip;
	$pin   = function ( $handle, $request, $request_url ) use ( $url, $entry ) {
		if ( $request_url === $url ) {
			curl_setopt( $handle, CURLOPT_RESOLVE, array( $entry ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- pinning dell'IP validato, non esiste un equivalente WP.
		}
	};
	add_action( 'http_api_curl', $pin, 10, 3 );
	$response = wp_remote_post( $url, $args );
	remove_action( 'http_api_curl', $pin, 10 );
	return $response;
}

// ─── Cron ─────────────────────────────────────────────────────────────────────

// Cron ogni 5 minuti: ogni giro controlla i siti "dovuti", i più in ritardo per primi, entro un tempo
// massimo. Con molti siti il carico si distribuisce su più giri invece di un unico giro lungo.
define( 'PP_MM_CRON_SCHEDULE', 'pp_mm_every_5_minutes' );
define( 'PP_MM_CRON_TIME_BUDGET', 50 );  // secondi per giro (un sito può aggiungerne fino a ~35)
define( 'PP_MM_CRON_LOCK_TTL', 10 * MINUTE_IN_SECONDS );
// Le risposte dei siti controllati non sono attendibili: dimensione massima letta e lunghezza dei testi salvati.
define( 'PP_MM_MAX_RESPONSE_BYTES', 64 * 1024 );
define( 'PP_MM_MAX_MESSAGE_LEN', 700 );
define( 'PP_MM_MAX_DETAIL_LEN', 400 );
// Soglie dall'ultimo check (5 minuti di tolleranza sul giro del cron ogni 5 minuti):
// sito in KO ogni 15 minuti, qualunque sia la frequenza, così il ripristino viene rilevato presto;
// altrimenti ogni ora / ogni giorno.
define( 'PP_MM_THRESHOLD_KO', 10 * MINUTE_IN_SECONDS );
define( 'PP_MM_THRESHOLD_HOURLY', 55 * MINUTE_IN_SECONDS );
define( 'PP_MM_THRESHOLD_DAILY', DAY_IN_SECONDS - 5 * MINUTE_IN_SECONDS );

add_filter(
	'cron_schedules',
	function ( $schedules ) {
		$schedules[ PP_MM_CRON_SCHEDULE ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (PaperPlane Mail Test)', 'paperplane-mail-test' ),
		);
		return $schedules;
	}
);

add_action( 'init', 'pp_mm_schedule_cron' );

function pp_mm_schedule_cron() {
	// Le installazioni ≤ 1.1.x avevano il cron orario: viene sostituito.
	if ( wp_get_schedule( PP_MM_CRON_HOOK ) !== PP_MM_CRON_SCHEDULE ) {
		wp_clear_scheduled_hook( PP_MM_CRON_HOOK );
		wp_schedule_event( time(), PP_MM_CRON_SCHEDULE, PP_MM_CRON_HOOK );
	}
}

add_action( PP_MM_CRON_HOOK, 'pp_mm_run_checks' );

/** Lock atomico contro giri sovrapposti (add_option fallisce se l'opzione esiste già). */
function pp_mm_acquire_cron_lock(): bool {
	if ( add_option( 'pp_mm_cron_lock', time(), '', false ) ) {
		return true;
	}
	// Lock rimasto da un giro interrotto (PHP terminato): scaduto dopo PP_MM_CRON_LOCK_TTL.
	if ( time() - (int) get_option( 'pp_mm_cron_lock' ) > PP_MM_CRON_LOCK_TTL ) {
		update_option( 'pp_mm_cron_lock', time(), false );
		return true;
	}
	return false;
}

function pp_mm_run_checks() {
	// Ultimo avvio del cron: mostrato nella lista siti per accorgersi se il cron si ferma.
	update_option( 'pp_mm_last_cron_run', time(), false );

	if ( ! pp_mm_acquire_cron_lock() ) {
		return;
	}
	try {
		$start       = time();
		$silent_test = get_option( PP_MM_OPTION_SILENT_TEST, '' );
		foreach ( pp_mm_get_due_sites( $start, 500 ) as $site ) {
			if ( time() - $start >= PP_MM_CRON_TIME_BUDGET ) {
				break; // I siti rimasti sono ancora "dovuti": li prende il giro successivo.
			}
			// Il limite di esecuzione riparte per ogni sito (timeout + nuovo tentativo ≈ 35 s).
			if ( function_exists( 'set_time_limit' ) ) {
				@set_time_limit( 60 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- può essere disabilitata dall'hosting.
			}
			// Segnato prima della richiesta: se la risposta di un sito fa terminare PHP, al giro successivo
			// quel sito non è di nuovo il primo della coda e gli altri vengono controllati.
			pp_mm_update_site( (int) $site['id'], array( 'last_check' => time() ) );
			pp_mm_apply_result( $site, pp_mm_check_site( $site, $silent_test ), 'cron' );
		}
		pp_mm_maybe_send_weekly_report();
		pp_mm_maybe_self_test();
		pp_mm_maybe_purge_history();
	} finally {
		delete_option( 'pp_mm_cron_lock' );
	}
}

/**
 * Tempo minimo dall'ultimo check perché un sito sia di nuovo da controllare.
 * Il cron parte ogni 5 minuti: un sito in KO viene ricontrollato al primo giro dopo 10 minuti (cioè ogni
 * 15), un sito orario dopo 55 minuti, uno giornaliero dopo 23 ore e 55 minuti (cioè ogni ora / ogni giorno,
 * con 5 minuti di tolleranza per la durata dei check e i ritardi del cron). Le soglie coincidono con
 * pp_mm_get_due_sites().
 */
function pp_mm_check_threshold( array $site ): int {
	if ( ( $site['last_status'] ?? '' ) === 'error' ) {
		return PP_MM_THRESHOLD_KO;
	}
	return ( $site['frequency'] ?? 'daily' ) === 'hourly' ? PP_MM_THRESHOLD_HOURLY : PP_MM_THRESHOLD_DAILY;
}

function pp_mm_is_due( array $site, int $now ): bool {
	return ( $now - (int) ( $site['last_check'] ?? 0 ) ) >= pp_mm_check_threshold( $site );
}

/**
 * Salva l'esito del check sulla riga del sito, registra lo storico e invia le notifiche al cambio
 * di stato: alert al passaggio a KO (o primo KO), notifica di ripristino al ritorno da KO a OK.
 * L'esito viene scritto solo se URL e chiave sono ancora quelli controllati: se nel frattempo il
 * sito è stato modificato o eliminato, si riferisce alla configurazione vecchia e viene scartato.
 * Restituisce il sito aggiornato, o null se l'esito è stato scartato.
 */
function pp_mm_apply_result( array $site, array $result, string $source = 'cron' ): ?array {
	$prev_status = $site['last_status'] ?? '';
	$prev_since  = (int) ( $site['error_since'] ?? 0 );
	$fields      = array(
		'last_check'       => time(),
		'last_status'      => $result['success'] ? 'ok' : 'error',
		'last_message'     => (string) ( $result['message'] ?? '' ),
		'last_detail'      => (string) ( $result['detail'] ?? '' ),
		'last_check_token' => (string) ( $result['token'] ?? '' ),
	);
	if ( ! $result['success'] ) {
		$fields['error_since'] = $prev_status === 'error' && $prev_since ? $prev_since : $fields['last_check'];
	} else {
		$fields['error_since'] = 0;
	}

	$unchanged = array(
		'url'    => $site['url'],
		'secret' => $site['secret'],
	);
	$updated   = pp_mm_update_site( (int) $site['id'], $fields, $unchanged );
	if ( $updated === false ) {
		// Il database ha rifiutato i testi ricevuti dal sito (es. caratteri non ammessi): l'esito va salvato
		// comunque, altrimenti non partirebbe l'avviso e il sito resterebbe primo nella coda.
		$result['message']      = $result['success'] ? '' : __( 'Check failed. The error text returned by the site could not be saved.', 'paperplane-mail-test' );
		$result['detail']       = '';
		$fields['last_message'] = $result['message'];
		$fields['last_detail']  = '';
		$updated                = pp_mm_update_site( (int) $site['id'], $fields, $unchanged );
	}
	if ( ! $updated ) {
		return null;
	}
	$site = array_merge( $site, $fields );
	pp_mm_log_check( (int) $site['id'], $result, $source );

	// Avviso al cliente: una volta per episodio di KO, al primo KO che lo riguarda (mail non inviata o sito
	// irraggiungibile), solo dai check automatici (un "Controlla ora" fallito durante un intervento non lo avvisa).
	// Il tipo di KO comunicato resta in client_alert fino al ritorno a OK, per la notifica di ripristino.
	$client_notified = '';
	if ( ! $result['success'] && $source === 'cron' && ( $site['client_alert'] ?? '' ) === '' && ( $result['kind'] ?? '' ) !== '' ) {
		if ( pp_mm_send_client_alert( $site, $result ) ) {
			$client_notified      = $result['kind'];
			$site['client_alert'] = $client_notified;
			pp_mm_update_site( (int) $site['id'], array( 'client_alert' => $client_notified ) );
		}
	}

	if ( ! $result['success'] && $prev_status !== 'error' ) {
		pp_mm_send_alert( $site, $fields['last_message'], $client_notified !== '' );
	} elseif ( $result['success'] && $prev_status === 'error' ) {
		$site['error_since'] = $prev_since; // per "KO dal" nella notifica
		pp_mm_send_recovery( $site );
		$site['error_since'] = 0;
	}

	// Ripristino al cliente (se era stato avvisato del KO), da qualunque check riuscito.
	if ( $result['success'] && ( $site['client_alert'] ?? '' ) !== '' ) {
		if ( ! empty( $site['client_recovery'] ) ) {
			pp_mm_send_client_recovery( $site, $prev_since );
		}
		$site['client_alert'] = '';
		pp_mm_update_site( (int) $site['id'], array( 'client_alert' => '' ) );
	}
	return $site;
}

function pp_mm_missing_key_message(): string {
	return __( 'No secret key saved for this site: enter it with Edit.', 'paperplane-mail-test' );
}

/**
 * Testo firmato con HMAC-SHA256: deve coincidere con pp_mt_signature_payload() del child.
 */
function pp_mm_signature_payload( string $ts, string $nonce, string $token, string $test_email ): string {
	return implode( "\n", array( 'pp-mail-test-v1', $ts, $nonce, $token, $test_email ) );
}

/**
 * Body della richiesta firmata (child ≥ 1.4.11): la chiave segreta non viene inviata.
 * Timestamp e nonce monouso impediscono di ripetere una richiesta intercettata (replay).
 */
function pp_mm_signed_body( string $secret, string $token, string $test_email ): array {
	$ts    = (string) time();
	$nonce = wp_generate_password( 32, false );
	$body  = array(
		'pp_ts'          => $ts,
		'pp_nonce'       => $nonce,
		'pp_check_token' => $token,
		'pp_sig'         => hash_hmac( 'sha256', pp_mm_signature_payload( $ts, $nonce, $token, $test_email ), $secret ),
	);
	if ( $test_email !== '' ) {
		$body['test_email'] = $test_email;
	}
	return $body;
}

/** Testo ricevuto da un sito controllato: UTF-8 valido, senza caratteri di controllo, su una riga e di lunghezza limitata. */
function pp_mm_clean_remote_text( string $text, int $max ): string {
	$text = mb_scrub( $text, 'UTF-8' );
	$text = trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/', ' ', $text ) );
	return mb_strimwidth( $text, 0, $max, '…', 'UTF-8' );
}

/** Header di una risposta, ripulito. Se è ripetuto WordPress restituisce un array: si usa il primo valore. */
function pp_mm_remote_header( $response, string $name, int $max = 200 ): string {
	$value = wp_remote_retrieve_header( $response, $name );
	if ( is_array( $value ) ) {
		$value = reset( $value );
	}
	return pp_mm_clean_remote_text( (string) $value, $max );
}

/**
 * Chiama l'endpoint del sito e restituisce array ['success', 'message', 'detail', 'token'].
 * message: causa leggibile; detail: informazioni tecniche (header server, estratto della risposta).
 */
function pp_mm_check_site( array $site, string $test_email = '' ): array {
	$url   = trailingslashit( $site['url'] ) . 'wp-json/pp-mail-test/v1/check';
	$token = wp_generate_password( 16, false );
	// kind: tipo di KO che riguarda il cliente ('mail' = il sito non invia email, 'site' = sito irraggiungibile
	// o in errore), '' per i problemi del monitoraggio (chiave, REST API bloccata, plugin child...).
	// client_detail: dettaglio tecnico da mostrare al cliente.
	$result = function ( bool $success, string $message, string $detail = '', string $kind = '', string $client_detail = '' ) use ( $token ) {
		return array(
			'success'       => $success,
			'message'       => pp_mm_clean_remote_text( $message, PP_MM_MAX_MESSAGE_LEN ),
			'detail'        => pp_mm_clean_remote_text( $detail, PP_MM_MAX_DETAIL_LEN ),
			'token'         => $token,
			'kind'          => $kind,
			'client_detail' => $client_detail,
		);
	};

	// Senza cURL non si può fissare l'IP validato: meglio non controllare che connettersi a un indirizzo non verificato.
	if ( ! pp_mm_can_pin_ip() ) {
		return $result( false, __( 'This server cannot run checks: the PHP cURL extension with SSL support is required.', 'paperplane-mail-test' ) );
	}

	// Ri-valida l'URL al momento della richiesta (il DNS potrebbe essere cambiato dopo il salvataggio)
	// e connette proprio all'IP validato.
	$url_check = pp_mm_check_url( $site['url'] );
	if ( $url_check['code'] !== '' ) {
		$message = pp_mm_url_error_message( $url_check['code'] );
		// Dominio che non risolve (es. scaduto): il sito non è raggiungibile anche per i visitatori.
		return $url_check['code'] === 'dns'
			? $result( false, $message, '', 'site', $message )
			: $result( false, $message );
	}

	// Nessuna chiave (es. import senza chiavi): inutile chiamare il sito.
	$stored = $site['secret'] ?? '';
	if ( $stored === '' ) {
		return $result( false, pp_mm_missing_key_message() );
	}
	// Chiave salvata ma non più decifrabile: le chiavi di sicurezza di WordPress (AUTH_KEY) di questo sito sono cambiate.
	$secret = pp_mm_decrypt( $stored );
	if ( $secret === '' ) {
		return $result( false, __( 'The secret key saved here can no longer be decrypted (the WordPress security keys of this site have changed). Re-enter the key with Edit.', 'paperplane-mail-test' ) );
	}

	// Nessun redirect: un 3xx porterebbe la richiesta verso URL non validati da pp_mm_check_url() (SSRF).
	// Il body è firmato a ogni tentativo (nonce nuovo): il child rifiuterebbe un nonce già usato.
	$args = array(
		'timeout'             => 15,
		'redirection'         => 0,
		'limit_response_size' => PP_MM_MAX_RESPONSE_BYTES,
		'body'                => pp_mm_signed_body( $secret, $token, $test_email ),
	);

	$response = pp_mm_remote_post_pinned( $url, $args, $url_check['ip'] );
	// Un nuovo tentativo per gli errori probabilmente temporanei (rete, timeout, 502/503/504),
	// così un singolo problema di rete passeggero non genera un alert.
	if ( is_wp_error( $response ) || in_array( wp_remote_retrieve_response_code( $response ), array( 502, 503, 504 ), true ) ) {
		sleep( 5 );
		$args['body'] = pp_mm_signed_body( $secret, $token, $test_email );
		$response     = pp_mm_remote_post_pinned( $url, $args, $url_check['ip'] );
	}

	if ( is_wp_error( $response ) ) {
		return $result( false, sprintf( /* translators: %s: error message */ __( 'Site not reachable: %s', 'paperplane-mail-test' ), $response->get_error_message() ), '', 'site', $response->get_error_message() );
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$raw  = wp_remote_retrieve_body( $response );
	$json = json_decode( $raw, true );

	if ( $code !== 200 ) {
		$detail = pp_mm_response_detail( $response );
		// Errore del server (5xx): il sito è in errore anche per i visitatori.
		if ( $code >= 500 ) {
			return $result( false, pp_mm_describe_http_error( $code, $response, is_array( $json ) ? $json : array() ), $detail, 'site', trim( 'HTTP ' . $code . ( $detail !== '' ? ' · ' . $detail : '' ) ) );
		}
		return $result( false, pp_mm_describe_http_error( $code, $response, is_array( $json ) ? $json : array() ), $detail );
	}
	if ( ! is_array( $json ) ) {
		return $result( false, __( 'Invalid response: HTTP 200 but not the expected data (cache plugin, maintenance page or PHP output).', 'paperplane-mail-test' ), pp_mm_response_detail( $response ) );
	}
	if ( empty( $json['success'] ) ) {
		// Dal child 1.4.15 'error' contiene l'errore reale dell'invio (es. "SMTP Error: Could not authenticate.").
		$error = is_string( $json['error'] ?? null ) && $json['error'] !== '' ? $json['error'] : (string) ( $json['message'] ?? '' );
		$error = mb_substr( sanitize_text_field( $error ), 0, 300 );
		return $result( false, sprintf( /* translators: %s: error reported by the client site */ __( 'wp_mail() failed on the client site: check its mail/SMTP configuration. (%s)', 'paperplane-mail-test' ), $error ), '', 'mail', $error );
	}
	return $result( true, (string) ( $json['message'] ?? '' ) );
}

/**
 * Causa leggibile di una risposta HTTP diversa da 200.
 */
function pp_mm_describe_http_error( int $code, $response, array $json ): string {
	$rest_code = (string) ( $json['code'] ?? '' );

	if ( $rest_code === 'pp_mt_unauthorized' ) {
		$text = __( 'The secret key is wrong: copy it again from Tools → PaperPlane Mail Test on the client site and update it here with Edit.', 'paperplane-mail-test' );
	} elseif ( $rest_code === 'pp_mt_not_configured' ) {
		$text = __( 'The child plugin has no secret key yet: open Tools → PaperPlane Mail Test on the client site, copy the key and enter it here with Edit.', 'paperplane-mail-test' );
	} elseif ( $rest_code === 'pp_mt_rate_limited' ) {
		$text = __( 'Too many checks in a short time: the client site accepts up to 20 every 5 minutes. Wait a few minutes.', 'paperplane-mail-test' );
	} elseif ( $rest_code === 'pp_mt_clock_skew' ) {
		$text = __( 'The clocks of this server and the client site differ by more than 5 minutes: check the time (NTP) on both servers.', 'paperplane-mail-test' );
	} elseif ( $rest_code === 'pp_mt_replay' ) {
		$text = __( 'Request rejected as already received (replay protection). If it happens again, check the server clocks.', 'paperplane-mail-test' );
	} elseif ( $rest_code === 'pp_mt_key_unreadable' ) {
		$text = __( 'The secret key on the client site can no longer be decrypted (its WordPress security keys have changed). Generate a new key on the client site and update it here with Edit.', 'paperplane-mail-test' );
	} elseif ( $code >= 300 && $code < 400 ) {
		$location = pp_mm_remote_header( $response, 'location' );
		$text     = sprintf( /* translators: %s: redirect target URL */ __( 'The site redirects to %s: update the site URL with Edit.', 'paperplane-mail-test' ), $location !== '' ? $location : '?' );
	} elseif ( $code === 401 && $rest_code === 'rest_forbidden' ) {
		// Dal child 1.4.15 una chiave errata ha il codice pp_mt_unauthorized: rest_forbidden viene
		// da chi blocca la REST API prima del child (tema o plugin), o da un child precedente.
		$text = __( 'Authentication refused by the site, not by the child plugin: the theme or another plugin is blocking the REST API (see the details below). With a child older than 1.4.15 it can also be a wrong secret key or too many calls in a short time.', 'paperplane-mail-test' );
	} elseif ( $code === 401 || $code === 403 ) {
		$text = __( 'Access denied: a firewall or security plugin is blocking the REST API.', 'paperplane-mail-test' );
	} elseif ( $code === 404 && $rest_code === 'rest_no_route' ) {
		$text = __( 'Endpoint not found: the PaperPlane Mail Test Child plugin is not active on the site.', 'paperplane-mail-test' );
	} elseif ( $code === 404 ) {
		$text = __( 'REST API not reachable: disabled or blocked on the site.', 'paperplane-mail-test' );
	} elseif ( $code === 503 ) {
		$text = __( 'Site unavailable: maintenance mode or overloaded server.', 'paperplane-mail-test' );
	} elseif ( $code === 502 || $code === 504 ) {
		$text = __( 'Gateway error: the server or proxy in front of the site is not responding.', 'paperplane-mail-test' );
	} elseif ( $code >= 500 ) {
		$text = __( 'Server error on the client site (for example a PHP error).', 'paperplane-mail-test' );
	} else {
		$text = __( 'Unexpected response.', 'paperplane-mail-test' );
	}
	return 'HTTP ' . $code . ' — ' . $text;
}

/**
 * Dettaglio tecnico della risposta: header Server e un breve estratto del contenuto.
 */
function pp_mm_response_detail( $response ): string {
	$parts  = array();
	$server = pp_mm_remote_header( $response, 'server', 100 );
	if ( $server !== '' ) {
		$parts[] = 'Server: ' . $server;
	}
	$text = pp_mm_clean_remote_text( wp_strip_all_tags( mb_scrub( (string) wp_remote_retrieve_body( $response ), 'UTF-8' ) ), 160 );
	if ( $text !== '' ) {
		$parts[] = $text;
	}
	return implode( ' · ', $parts );
}

function pp_mm_alert_recipients(): array {
	$notify = get_option( PP_MM_OPTION_NOTIFY, '' );
	return $notify ? array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $notify ) ) ) ) : array();
}

function pp_mm_send_alert( array $site, string $message, bool $client_notified = false ) {
	$recipients = pp_mm_alert_recipients();
	if ( empty( $recipients ) ) {
		return;
	}
	$label = $site['label'] ? $site['label'] : $site['url'];
	$rows  = array(
		__( 'URL', 'paperplane-mail-test' )   => esc_html( $site['url'] ),
		__( 'Error', 'paperplane-mail-test' ) => esc_html( $message ),
	);
	if ( ! empty( $site['last_detail'] ) ) {
		$rows[ __( 'Details', 'paperplane-mail-test' ) ] = esc_html( $site['last_detail'] );
	}
	$rows[ __( 'Date', 'paperplane-mail-test' ) ] = esc_html( wp_date( 'Y/m/d H:i' ) );
	if ( $client_notified ) {
		$rows[ __( 'Client notified', 'paperplane-mail-test' ) ] = esc_html( implode( ', ', pp_mm_parse_client_emails( $site['client_emails'] ?? '' )['valid'] ) );
	}
	pp_mm_send_mail(
		$recipients,
		sprintf( /* translators: %s: site name */ __( '[PaperPlane Mail Test issue] Mail KO: %s', 'paperplane-mail-test' ), $label ),
		array(
			'intro'  => '<p>' . sprintf( /* translators: %s: site name */ esc_html__( 'The mail function test on %s failed.', 'paperplane-mail-test' ), '<strong>' . esc_html( $label ) . '</strong>' ) . '</p>',
			'rows'   => $rows,
			'footer' => pp_mm_history_link( $site ),
		),
		array(
			'type'     => 'alert',
			'audience' => 'agency',
			'site'     => $site,
		)
	);
}

/**
 * Notifica di ripristino: il sito torna OK dopo un KO.
 */
function pp_mm_send_recovery( array $site ) {
	$recipients = pp_mm_alert_recipients();
	if ( empty( $recipients ) ) {
		return;
	}
	$label = $site['label'] ? $site['label'] : $site['url'];
	$since = (int) ( $site['error_since'] ?? 0 );
	$rows  = array( __( 'URL', 'paperplane-mail-test' ) => esc_html( $site['url'] ) );
	if ( $since ) {
		$rows[ __( 'KO since', 'paperplane-mail-test' ) ] = esc_html( wp_date( 'Y/m/d H:i', $since ) . ' (' . human_time_diff( $since, time() ) . ')' );
	}
	$rows[ __( 'Date', 'paperplane-mail-test' ) ] = esc_html( wp_date( 'Y/m/d H:i' ) );
	pp_mm_send_mail(
		$recipients,
		sprintf( /* translators: %s: site name */ __( '[PaperPlane Mail Test resolved] Mail OK: %s', 'paperplane-mail-test' ), $label ),
		array(
			'intro'  => '<p>' . sprintf( /* translators: %s: site name */ esc_html__( 'The mail function on %s works again.', 'paperplane-mail-test' ), '<strong>' . esc_html( $label ) . '</strong>' ) . '</p>',
			'rows'   => $rows,
			'footer' => pp_mm_history_link( $site ),
		),
		array(
			'type'     => 'recovery',
			'audience' => 'agency',
			'site'     => $site,
		)
	);
}

function pp_mm_history_link( array $site ): string {
	$url = add_query_arg(
		array(
			'page' => 'pp-mail-monitor',
			'view' => 'history',
			'site' => (int) ( $site['id'] ?? 0 ),
		),
		admin_url( 'admin.php' )
	);
	return '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Open the history of the site', 'paperplane-mail-test' ) . '</a>';
}

// ─── Composizione e invio delle mail ──────────────────────────────────────────

/**
 * HTML di una mail del plugin, composto dalle sue parti:
 * - locale    lingua della mail (es. it_IT, en_US)
 * - title     titolo (testo, facoltativo)
 * - intro     introduzione (HTML, uno o più paragrafi)
 * - rows      righe "etichetta => valore" (etichetta in testo; valore HTML già sicuro)
 * - content   blocco aggiuntivo (HTML, es. la tabella del report settimanale)
 * - footer    chiusura (HTML, es. link o invito a rispondere)
 * - signature firma (testo, facoltativa)
 *
 * Il filtro pp_mm_email_html permette di sostituire l'HTML con un template grafico (es. un mu-plugin
 * del sito della dashboard). Riceve l'HTML predefinito, le parti e il contesto: type (alert, recovery,
 * weekly, client_alert, client_recovery), audience (agency o client) e site (senza la chiave segreta).
 */
function pp_mm_email_html( array $parts, array $context ): string {
	$parts += array(
		'locale'    => determine_locale(),
		'title'     => '',
		'intro'     => '',
		'rows'      => array(),
		'content'   => '',
		'footer'    => '',
		'signature' => '',
	);
	$html   = '<div style="font-family:sans-serif;max-width:700px;color:#1d2327">'
		. ( $parts['title'] !== '' ? '<h2>' . esc_html( $parts['title'] ) . '</h2>' : '' )
		. $parts['intro'];
	foreach ( $parts['rows'] as $label => $value ) {
		$html .= '<p><strong>' . esc_html( $label ) . ':</strong> ' . $value . '</p>';
	}
	$html .= $parts['content']
		. ( $parts['footer'] !== '' ? '<p>' . $parts['footer'] . '</p>' : '' )
		. ( $parts['signature'] !== '' ? '<p>' . esc_html( $parts['signature'] ) . '</p>' : '' )
		. '</div>';

	if ( isset( $context['site'] ) && is_array( $context['site'] ) ) {
		unset( $context['site']['secret'] );
	}
	$filtered = apply_filters( 'pp_mm_email_html', $html, $parts, $context );
	return is_string( $filtered ) && trim( $filtered ) !== '' ? $filtered : $html;
}

/**
 * Compone (vedi pp_mm_email_html()) e invia una mail HTML.
 * Se l'invio fallisce, un avviso o un ripristino destinato all'agenzia viene inoltrato su Telegram/Slack.
 */
function pp_mm_send_mail( array $recipients, string $subject, array $parts, array $context, array $headers = array() ): bool {
	$body = pp_mm_email_html( $parts, $context );
	pp_mm_last_mail_error( '' );
	$sent = (bool) wp_mail( $recipients, $subject, $body, array_merge( array( 'Content-Type: text/html; charset=UTF-8' ), $headers ) );
	pp_mm_track_own_mail( $sent );
	if ( ! $sent && in_array( $context['type'] ?? '', array( 'alert', 'recovery' ), true ) ) {
		pp_mm_notify_channels( pp_mm_parts_to_text( $subject, $parts ) );
	}
	return $sent;
}

// ─── Canali di riserva: Telegram e Slack ──────────────────────────────────────
// Se il sito centrale non riesce a inviare le proprie mail, gli avvisi arrivano su Telegram e/o Slack:
// un messaggio al primo fallimento (uno per episodio), l'inoltro degli avvisi e dei ripristini persi e
// un messaggio quando le mail ripartono. Un'autoverifica giornaliera scopre il guasto anche quando non ci
// sono avvisi da inviare. Token e webhook sono salvati cifrati e non vengono mai mostrati.

define( 'PP_MM_OPTION_TELEGRAM_TOKEN', 'pp_mm_telegram_token' );
define( 'PP_MM_OPTION_TELEGRAM_CHAT', 'pp_mm_telegram_chat_id' );
define( 'PP_MM_OPTION_SLACK_WEBHOOK', 'pp_mm_slack_webhook' );
define( 'PP_MM_OPTION_CHANNEL_STATUS', 'pp_mm_channel_status' );
define( 'PP_MM_OPTION_OWN_MAIL_KO', 'pp_mm_own_mail_ko' );
define( 'PP_MM_OPTION_SELF_TEST_LAST', 'pp_mm_self_test_last' );
define( 'PP_MM_CHANNEL_TIMEOUT', 10 );

/** Ultimo errore di wp_mail() (dall'azione wp_mail_failed): lo legge e, se $set non è null, lo imposta. */
function pp_mm_last_mail_error( ?string $set = null ): string {
	static $error = '';
	if ( $set !== null ) {
		$error = $set;
	}
	return $error;
}

add_action(
	'wp_mail_failed',
	function ( $wp_error ) {
		if ( $wp_error instanceof WP_Error ) {
			pp_mm_last_mail_error( pp_mm_client_detail( $wp_error->get_error_message() ) );
		}
	}
);

// Qualsiasi mail inviata con successo da questo sito (anche di altri plugin, es. "Email Test" di
// WP Mail SMTP) dimostra che l'invio funziona di nuovo: chiude subito l'episodio di KO. Gli avvisi
// di KO restano legati alle sole mail del plugin, per non scattare su errori di altri plugin
// (es. un modulo con un indirizzo sbagliato).
add_action( 'wp_mail_succeeded', 'pp_mm_on_mail_succeeded' );

function pp_mm_on_mail_succeeded(): void {
	$ko = get_option( PP_MM_OPTION_OWN_MAIL_KO, array() );
	if ( is_array( $ko ) && ! empty( $ko['since'] ) ) {
		pp_mm_track_own_mail( true );
	}
}

function pp_mm_telegram_token(): string {
	return pp_mm_decrypt( (string) get_option( PP_MM_OPTION_TELEGRAM_TOKEN, '' ) );
}

function pp_mm_slack_webhook(): string {
	return pp_mm_decrypt( (string) get_option( PP_MM_OPTION_SLACK_WEBHOOK, '' ) );
}

/** Canali configurati (nome => true). */
function pp_mm_configured_channels(): array {
	$channels = array();
	if ( pp_mm_telegram_token() !== '' && (string) get_option( PP_MM_OPTION_TELEGRAM_CHAT, '' ) !== '' ) {
		$channels['telegram'] = true;
	}
	if ( pp_mm_slack_webhook() !== '' ) {
		$channels['slack'] = true;
	}
	return $channels;
}

function pp_mm_is_valid_telegram_token( string $token ): bool {
	return (bool) preg_match( '/^\d{5,15}:[A-Za-z0-9_-]{30,60}$/', $token );
}

/** ID di una chat Telegram: numerico (anche negativo per i gruppi) o @nomecanale. */
function pp_mm_sanitize_telegram_chat( string $chat ): string {
	$chat = trim( $chat );
	return preg_match( '/^(-?\d{1,20}|@[A-Za-z][A-Za-z0-9_]{4,31})$/', $chat ) ? $chat : '';
}

function pp_mm_is_valid_slack_webhook( string $url ): bool {
	return (bool) preg_match( '#^https://hooks\.slack\.com/services/[A-Za-z0-9_/-]+$#', $url );
}

/**
 * Testo semplice di una mail del plugin (per Telegram/Slack): oggetto, introduzione, righe e chiusura.
 * I link diventano "testo: URL".
 */
function pp_mm_parts_to_text( string $subject, array $parts ): string {
	$plain = static function ( string $html ): string {
		$html = preg_replace( '#<a\s[^>]*href="([^"]*)"[^>]*>(.*?)</a>#is', '$2: $1', $html );
		$text = html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' );
		return trim( preg_replace( '/[ \t]+/', ' ', $text ) );
	};
	$lines = array( $subject, '' );
	if ( ! empty( $parts['intro'] ) ) {
		$lines[] = $plain( $parts['intro'] );
	}
	foreach ( $parts['rows'] ?? array() as $label => $value ) {
		$lines[] = $label . ': ' . $plain( (string) $value );
	}
	if ( ! empty( $parts['footer'] ) ) {
		$lines[] = '';
		$lines[] = $plain( $parts['footer'] );
	}
	return trim( implode( "\n", $lines ) );
}

/**
 * Invia un messaggio su un canale. Restituisce '' se è andato a buon fine, altrimenti l'errore
 * (senza token né URL del webhook). L'esito resta nelle impostazioni.
 */
function pp_mm_channel_send( string $channel, string $text ): string {
	$text   = mb_strimwidth( $text, 0, 3500, '…' ); // Telegram accetta al massimo 4096 caratteri.
	$secret = '';
	$args   = array(
		'timeout'     => PP_MM_CHANNEL_TIMEOUT,
		'redirection' => 0,
	);
	if ( $channel === 'telegram' ) {
		$secret = pp_mm_telegram_token();
		$chat   = (string) get_option( PP_MM_OPTION_TELEGRAM_CHAT, '' );
		if ( $secret === '' || $chat === '' ) {
			return __( 'Telegram is not configured.', 'paperplane-mail-test' );
		}
		$url          = 'https://api.telegram.org/bot' . $secret . '/sendMessage';
		$args['body'] = array(
			'chat_id'                  => $chat,
			'text'                     => $text,
			'disable_web_page_preview' => 'true',
		);
	} elseif ( $channel === 'slack' ) {
		$secret = pp_mm_slack_webhook();
		if ( $secret === '' ) {
			return __( 'Slack is not configured.', 'paperplane-mail-test' );
		}
		$url             = $secret;
		$args['headers'] = array( 'Content-Type' => 'application/json; charset=utf-8' );
		// Slack interpreta &, < e > come markup: vanno sostituiti con le entità.
		$args['body'] = (string) wp_json_encode( array( 'text' => str_replace( array( '&', '<', '>' ), array( '&amp;', '&lt;', '&gt;' ), $text ) ) );
	} else {
		return 'Unknown channel.';
	}

	$response = wp_remote_post( $url, $args );
	$error    = '';
	if ( is_wp_error( $response ) ) {
		$error = $response->get_error_message();
	} else {
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		if ( $channel === 'telegram' ) {
			$json = json_decode( $body, true );
			if ( $code !== 200 || empty( $json['ok'] ) ) {
				$error = 'HTTP ' . $code . ( isset( $json['description'] ) ? ' — ' . $json['description'] : '' );
			}
		} elseif ( $code !== 200 ) {
			$error = 'HTTP ' . $code . ( $body !== '' ? ' — ' . mb_strimwidth( $body, 0, 120, '…' ) : '' );
		}
	}
	// Il token di Telegram è nell'URL e il webhook di Slack è esso stesso il segreto: mai negli errori.
	$error = trim( str_replace( array( $secret, rawurlencode( $secret ) ), '***', sanitize_text_field( $error ) ) );

	$status             = (array) get_option( PP_MM_OPTION_CHANNEL_STATUS, array() );
	$status[ $channel ] = array(
		'time'  => time(),
		'error' => $error,
	);
	update_option( PP_MM_OPTION_CHANNEL_STATUS, $status, false );
	return $error;
}

/** Invia un messaggio su tutti i canali configurati. Restituisce il numero di canali che l'hanno ricevuto. */
function pp_mm_notify_channels( string $text ): int {
	$delivered = 0;
	foreach ( array_keys( pp_mm_configured_channels() ) as $channel ) {
		if ( pp_mm_channel_send( $channel, $text ) === '' ) {
			++$delivered;
		}
	}
	return $delivered;
}

/** Nome del sito centrale nei messaggi: il dominio. */
function pp_mm_own_site_name(): string {
	$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
	return $host !== '' ? $host : home_url();
}

/**
 * Registra l'esito di una mail inviata dal sito centrale. Al primo fallimento avvisa i canali (una volta
 * per episodio); alla prima mail riuscita dopo un fallimento comunica il ripristino.
 */
function pp_mm_track_own_mail( bool $sent ): void {
	$ko = get_option( PP_MM_OPTION_OWN_MAIL_KO, array() );
	if ( ! $sent ) {
		if ( is_array( $ko ) && ! empty( $ko['since'] ) ) {
			return;
		}
		$error = pp_mm_last_mail_error();
		update_option(
			PP_MM_OPTION_OWN_MAIL_KO,
			array(
				'since' => time(),
				'error' => $error,
			),
			false
		);
		$text = sprintf( /* translators: %s: domain of the central site */ __( '[PaperPlane Mail Test issue] The central site %s cannot send emails', 'paperplane-mail-test' ), pp_mm_own_site_name() )
			. "\n\n" . __( 'Alerts and recoveries of the monitored sites will be sent here until the problem is solved. Check the mail/SMTP configuration of the central site.', 'paperplane-mail-test' )
			. ( $error !== '' ? "\n" . __( 'Error', 'paperplane-mail-test' ) . ': ' . $error : '' )
			. "\n" . __( 'Date', 'paperplane-mail-test' ) . ': ' . wp_date( 'Y/m/d H:i' );
		pp_mm_notify_channels( $text );
		return;
	}
	if ( is_array( $ko ) && ! empty( $ko['since'] ) ) {
		delete_option( PP_MM_OPTION_OWN_MAIL_KO );
		$since = (int) $ko['since'];
		pp_mm_notify_channels(
			sprintf( /* translators: %s: domain of the central site */ __( '[PaperPlane Mail Test resolved] The central site %s sends emails again', 'paperplane-mail-test' ), pp_mm_own_site_name() )
			. "\n\n" . __( 'KO since', 'paperplane-mail-test' ) . ': ' . wp_date( 'Y/m/d H:i', $since ) . ' (' . human_time_diff( $since, time() ) . ')'
		);
	}
}

/**
 * Autoverifica delle mail del sito centrale, dal cron: una al giorno verso l'indirizzo di test silenzioso
 * (ogni ora mentre le mail non partono, per accorgersi presto del ripristino). Solo se c'è un canale
 * configurato: senza canali non ci sarebbe modo di avvisare.
 */
function pp_mm_maybe_self_test(): void {
	$address = (string) get_option( PP_MM_OPTION_SILENT_TEST, '' );
	if ( $address === '' || ! pp_mm_configured_channels() ) {
		return;
	}
	$ko       = get_option( PP_MM_OPTION_OWN_MAIL_KO, array() );
	$interval = ( is_array( $ko ) && ! empty( $ko['since'] ) ) ? HOUR_IN_SECONDS - 5 * MINUTE_IN_SECONDS : DAY_IN_SECONDS - 5 * MINUTE_IN_SECONDS;
	if ( time() - (int) get_option( PP_MM_OPTION_SELF_TEST_LAST, 0 ) < $interval ) {
		return;
	}
	update_option( PP_MM_OPTION_SELF_TEST_LAST, time(), false );
	pp_mm_last_mail_error( '' );
	$sent = (bool) wp_mail(
		$address,
		sprintf( /* translators: %s: domain of the central site */ __( '[PaperPlane Mail Test] Self-test of the central site %s', 'paperplane-mail-test' ), pp_mm_own_site_name() ),
		__( 'Automatic test of the mail function of the central site. No action needed.', 'paperplane-mail-test' )
	);
	pp_mm_track_own_mail( $sent );
}

// ─── Avvisi al cliente ────────────────────────────────────────────────────────
// Mail separate da quelle dell'agenzia, con un testo per il cliente nella lingua scelta per il sito.
// Partono solo se è impostato il Reply-To (Impostazioni), così il cliente può rispondere a una persona.

/** Lingue disponibili per le comunicazioni al cliente (locale WordPress => nome). */
function pp_mm_client_locales(): array {
	return array(
		'it_IT' => 'Italiano',
		'en_US' => 'English',
	);
}

function pp_mm_sanitize_client_locale( string $locale ): string {
	return isset( pp_mm_client_locales()[ $locale ] ) ? $locale : 'it_IT';
}

/**
 * Indirizzi del cliente da un elenco separato da virgole: validi (al massimo PP_MM_CLIENT_MAX_EMAILS,
 * senza duplicati) e numero di voci scartate (non valide o oltre il limite).
 */
function pp_mm_parse_client_emails( string $raw ): array {
	$valid   = array();
	$skipped = 0;
	foreach ( array_filter( array_map( 'trim', explode( ',', $raw ) ), static fn( $v ) => $v !== '' ) as $item ) {
		$email = sanitize_email( $item );
		if ( isset( $valid[ strtolower( $email ) ] ) ) {
			continue; // Duplicato: resta la prima grafia.
		}
		if ( ! is_email( $email ) || count( $valid ) >= PP_MM_CLIENT_MAX_EMAILS ) {
			++$skipped;
			continue;
		}
		$valid[ strtolower( $email ) ] = $email;
	}
	return array(
		'valid'   => array_values( $valid ),
		'skipped' => $skipped,
	);
}

function pp_mm_client_reply_to(): string {
	return (string) get_option( PP_MM_OPTION_CLIENT_REPLY_TO, '' );
}

/** Nome del sito per il cliente: il dominio (l'etichetta è un nome interno). */
function pp_mm_client_site_name( array $site ): string {
	$host = (string) wp_parse_url( $site['url'] ?? '', PHP_URL_HOST );
	return $host !== '' ? preg_replace( '/^www\./i', '', $host ) : (string) ( $site['url'] ?? '' );
}

/**
 * Dettaglio tecnico per le mail ai clienti: senza link né domini. Il testo arriva dal sito controllato,
 * che se è compromesso potrebbe usarlo per far recapitare un link malevolo a nome dell'agenzia.
 */
function pp_mm_client_mail_detail( string $detail ): string {
	$detail = pp_mm_clean_remote_text( $detail, 2000 );
	$detail = preg_replace( '/[^\s<>@]+@[^\s<>@]+/u', '[…]', $detail );
	$detail = preg_replace( '~\b[a-z][a-z0-9+.-]*://\S*|\bwww\.\S+~iu', '[…]', $detail );
	$detail = preg_replace( '~(?:[\p{L}\p{N}_-]+\.)+(?:xn--[a-z0-9-]+|\p{L}{2,})\b(?::\d+)?(?:[/?#]\S*)?~iu', '[…]', $detail );
	$detail = preg_replace( '~\b\d{1,3}(?:\.\d{1,3}){3}\b(?::\d+)?(?:[/?#]\S*)?~', '[…]', $detail );
	return pp_mm_client_detail( $detail );
}

/** Dettaglio tecnico per il cliente, senza indirizzi email (es. l'indirizzo di test nell'errore SMTP). */
function pp_mm_client_detail( string $detail ): string {
	$detail = preg_replace( '/[^\s<>@]+@[^\s<>@]+\.[a-z]{2,}/i', '[…]', $detail );
	return mb_strimwidth( trim( $detail ), 0, 300, '…' );
}

/**
 * Invia una mail al cliente nella lingua del sito. Restituisce true se è stata inviata.
 * $build riceve il nome del sito e restituisce array( oggetto, corpo HTML ) già tradotti.
 */
function pp_mm_send_client_mail( array $site, string $type, callable $build ): bool {
	$recipients = pp_mm_parse_client_emails( $site['client_emails'] ?? '' )['valid'];
	$reply_to   = pp_mm_client_reply_to();
	if ( empty( $recipients ) || $reply_to === '' ) {
		return false;
	}
	// Traduzioni del plugin nella lingua del cliente, caricate direttamente dai file del plugin:
	// switch_to_locale() cambierebbe lingua solo se la traduzione di WordPress per quella lingua
	// è installata sul sito della dashboard.
	$locale    = pp_mm_sanitize_client_locale( (string) ( $site['client_locale'] ?? '' ) );
	$site_lang = determine_locale();
	$swapped   = $locale !== $site_lang;
	if ( $swapped ) {
		pp_mm_load_translations( $locale );
	}
	// La mail viene composta con la lingua del cliente attiva: anche un template (filtro pp_mm_email_html)
	// può usare le traduzioni.
	try {
		[ $subject, $parts ] = $build( pp_mm_client_site_name( $site ) );
		$parts              += array(
			'locale'    => $locale,
			'footer'    => esc_html__( 'For any questions, just reply to this email.', 'paperplane-mail-test' ),
			'signature' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		);
		$body                = pp_mm_email_html(
			$parts,
			array(
				'type'     => $type,
				'audience' => 'client',
				'site'     => $site,
			)
		);
	} finally {
		if ( $swapped ) {
			pp_mm_load_translations( $site_lang );
		}
	}
	pp_mm_last_mail_error( '' );
	$sent = (bool) wp_mail( $recipients, $subject, $body, array( 'Content-Type: text/html; charset=UTF-8', 'Reply-To: ' . $reply_to ) );
	pp_mm_track_own_mail( $sent );
	return $sent;
}

/**
 * Sostituisce le traduzioni del plugin con quelle di $locale, lette dai file del plugin.
 * unload con false: WordPress non le ricarica da solo nella lingua del sito alla prima stringa
 * (caricamento "just in time"); per l'inglese, o una lingua senza file, restano le stringhe del codice.
 * load_textdomain() con il percorso del file: load_plugin_textdomain() dopo uno unload non le ricarica.
 */
function pp_mm_load_translations( string $locale ): void {
	unload_textdomain( 'paperplane-mail-test', false );
	$file = __DIR__ . '/languages/paperplane-mail-test-' . $locale . '.mo';
	if ( $locale !== 'en_US' && ( is_readable( $file ) || is_readable( substr( $file, 0, -3 ) . '.l10n.php' ) ) ) {
		load_textdomain( 'paperplane-mail-test', $file, $locale );
	}
}

/** Data e ora nel formato della lingua del cliente (chiamata con la lingua già impostata). */
function pp_mm_client_date( int $timestamp ): string {
	/* translators: date format for client emails, see https://www.php.net/manual/en/datetime.format.php */
	return wp_date( __( 'Y-m-d H:i', 'paperplane-mail-test' ), $timestamp );
}

function pp_mm_send_client_alert( array $site, array $result ): bool {
	$kind   = $result['kind'] ?? '';
	$detail = pp_mm_client_mail_detail( (string) ( $result['client_detail'] ?? '' ) );
	return pp_mm_send_client_mail(
		$site,
		'client_alert',
		function ( string $name ) use ( $site, $kind, $detail ) {
			if ( $kind === 'mail' ) {
				$subject = sprintf( /* translators: %s: site domain */ __( 'Problem sending emails from %s', 'paperplane-mail-test' ), $name );
				$intro   = /* translators: %s: site domain */ __( 'We have detected a problem on the website %s: it cannot send emails, so messages from its forms (for example contact requests) may not be delivered.', 'paperplane-mail-test' );
			} else {
				$subject = sprintf( /* translators: %s: site domain */ __( 'The website %s is not reachable', 'paperplane-mail-test' ), $name );
				$intro   = /* translators: %s: site domain */ __( 'We have detected a problem on the website %s: it is not reachable or responds with an error, so its pages and forms may not work.', 'paperplane-mail-test' );
			}
			$since = (int) ( $site['error_since'] ?? 0 );
			$since = $since ? $since : time();
			$rows  = array( __( 'Detected on', 'paperplane-mail-test' ) => esc_html( pp_mm_client_date( $since ) ) );
			if ( $detail !== '' ) {
				$rows[ __( 'Technical details', 'paperplane-mail-test' ) ] = esc_html( $detail );
			}
			return array(
				$subject,
				array(
					'intro' => '<p>' . sprintf( esc_html( $intro ), '<strong>' . esc_html( $name ) . '</strong>' ) . '</p>'
					. '<p>' . esc_html__( 'We have already been notified and are working on it.', 'paperplane-mail-test' )
					. ( ! empty( $site['client_recovery'] ) ? ' ' . esc_html__( 'We will send you another email as soon as the problem is solved.', 'paperplane-mail-test' ) : '' ) . '</p>',
					'rows'  => $rows,
				),
			);
		}
	);
}

function pp_mm_send_client_recovery( array $site, int $since ): bool {
	$kind = $site['client_alert'] ?? '';
	return pp_mm_send_client_mail(
		$site,
		'client_recovery',
		function ( string $name ) use ( $kind, $since ) {
			$subject = $kind === 'mail'
			? sprintf( /* translators: %s: site domain */ __( 'Emails from %s are working again', 'paperplane-mail-test' ), $name )
			: sprintf( /* translators: %s: site domain */ __( 'The website %s is working again', 'paperplane-mail-test' ), $name );
			return array(
				$subject,
				array(
					'intro' => '<p>' . sprintf( /* translators: %s: site domain */ esc_html__( 'The problem on the website %s has been solved: everything works normally again.', 'paperplane-mail-test' ), '<strong>' . esc_html( $name ) . '</strong>' ) . '</p>',
					'rows'  => $since ? array(
						/* translators: %1$s start date, %2$s end date */
						__( 'Duration of the problem', 'paperplane-mail-test' ) => esc_html( sprintf( __( 'from %1$s to %2$s', 'paperplane-mail-test' ), pp_mm_client_date( $since ), pp_mm_client_date( time() ) ) ),
					) : array(),
				),
			);
		}
	);
}

// ─── Report settimanale ───────────────────────────────────────────────────────

function pp_mm_maybe_send_weekly_report() {
	if ( ! get_option( PP_MM_OPTION_WEEKLY_ENABLED, 0 ) ) {
		return;
	}

	$day  = (int) get_option( PP_MM_OPTION_WEEKLY_DAY, 1 );
	$hour = (int) get_option( PP_MM_OPTION_WEEKLY_HOUR, 8 );
	$last = (int) get_option( PP_MM_OPTION_WEEKLY_LAST, 0 );

	if ( ( time() - $last ) < 6 * DAY_IN_SECONDS ) {
		return;
	}

	$tz       = wp_timezone();
	$now_dt   = new DateTime( 'now', $tz );
	$cur_day  = (int) $now_dt->format( 'N' ); // 1=lunedì … 7=domenica
	$cur_hour = (int) $now_dt->format( 'G' ); // 0–23

	if ( $cur_day !== $day || $cur_hour !== $hour ) {
		return;
	}

	pp_mm_send_weekly_report();
	update_option( PP_MM_OPTION_WEEKLY_LAST, time() );
}

function pp_mm_send_weekly_report() {
	$notify = get_option( PP_MM_OPTION_NOTIFY, '' );
	if ( ! $notify ) {
		return;
	}
	$recipients = array_filter( array_map( 'sanitize_email', array_map( 'trim', explode( ',', $notify ) ) ) );
	if ( empty( $recipients ) ) {
		return;
	}

	$sites = pp_mm_get_all_sites();

	$ok_count = 0;
	$ko_count = 0;
	$rows     = '';

	foreach ( $sites as $site ) {
		$label      = $site['label'] ? $site['label'] : $site['url'];
		$status     = $site['last_status'] ?? '';
		$last_check = $site['last_check'] ? wp_date( 'Y/m/d H:i', $site['last_check'] ) : '—';
		$freq       = $site['frequency'] === 'hourly'
			? __( 'Every hour', 'paperplane-mail-test' )
			: __( 'Every day', 'paperplane-mail-test' );

		if ( $status === 'ok' ) {
			++$ok_count;
			$status_html = '<span style="color:#007017;font-weight:bold">&#10004; OK</span>';
		} elseif ( $status === 'error' ) {
			++$ko_count;
			$status_html = '<span style="color:#b32d2e;font-weight:bold">&#10006; KO</span>';
			if ( $site['last_message'] ) {
				$status_html .= '<br><span style="font-size:.9em;font-weight:normal">' . esc_html( $site['last_message'] ) . '</span>';
			}
		} else {
			$status_html = '<span style="color:#646970">—</span>';
		}

		$rows .= '<tr>'
			. '<td style="padding:8px 12px;border-bottom:1px solid #eee"><strong>' . esc_html( $label ) . '</strong><br>'
			. '<span style="color:#646970;font-size:.9em">' . esc_html( $site['url'] ) . '</span></td>'
			. '<td style="padding:8px 12px;border-bottom:1px solid #eee">' . esc_html( $freq ) . '</td>'
			. '<td style="padding:8px 12px;border-bottom:1px solid #eee">' . esc_html( $last_check ) . '</td>'
			. '<td style="padding:8px 12px;border-bottom:1px solid #eee">' . $status_html . '</td>'
			. '</tr>';
	}

	$total   = count( $sites );
	$summary = sprintf(
		/* translators: 1: total sites, 2: OK count, 3: KO count */
		__( '%1$d sites monitored — %2$d OK, %3$d KO', 'paperplane-mail-test' ),
		$total,
		$ok_count,
		$ko_count
	);

	$subject = sprintf(
		/* translators: %s: date */        __( '[PaperPlane Mail Test Weekly Report] PaperPlane Mail Monitor — %s', 'paperplane-mail-test' ),
		wp_date( 'Y/m/d' )
	);

	$table = '<table style="width:100%;border-collapse:collapse;border:1px solid #eee">'
		. '<thead><tr style="background:#f6f7f7">'
		. '<th style="padding:8px 12px;text-align:left">' . esc_html__( 'Site', 'paperplane-mail-test' ) . '</th>'
		. '<th style="padding:8px 12px;text-align:left">' . esc_html__( 'Frequency', 'paperplane-mail-test' ) . '</th>'
		. '<th style="padding:8px 12px;text-align:left">' . esc_html__( 'Last check', 'paperplane-mail-test' ) . '</th>'
		. '<th style="padding:8px 12px;text-align:left">' . esc_html__( 'Status', 'paperplane-mail-test' ) . '</th>'
		. '</tr></thead>'
		. '<tbody>' . $rows . '</tbody>'
		. '</table>';

	pp_mm_send_mail(
		$recipients,
		$subject,
		array(
			'title'   => __( 'Weekly Mail Monitor Report', 'paperplane-mail-test' ),
			'intro'   => '<p>' . esc_html( $summary ) . '</p>',
			'content' => $table,
			'footer'  => '<span style="color:#646970;font-size:.85em">' . esc_html( wp_date( 'Y/m/d H:i' ) ) . '</span>',
		),
		array(
			'type'     => 'weekly',
			'audience' => 'agency',
			'site'     => null,
		)
	);
}

// ─── Admin menu ───────────────────────────────────────────────────────────────

add_action( 'admin_menu', 'pp_mm_register_page' );

function pp_mm_register_page() {
	add_menu_page(
		__( 'Mail Monitor', 'paperplane-mail-test' ),
		__( 'Mail Monitor', 'paperplane-mail-test' ),
		'manage_options',
		'pp-mail-monitor',
		'pp_mm_render_sites_page',
		'dashicons-email-alt',
		30
	);
	add_submenu_page(
		'pp-mail-monitor',
		__( 'Monitored Sites', 'paperplane-mail-test' ),
		__( 'Monitored Sites', 'paperplane-mail-test' ),
		'manage_options',
		'pp-mail-monitor',
		'pp_mm_render_sites_page'
	);
	add_submenu_page(
		'pp-mail-monitor',
		__( 'Settings', 'paperplane-mail-test' ),
		__( 'Settings', 'paperplane-mail-test' ),
		'manage_options',
		'pp-mail-monitor-settings',
		'pp_mm_render_settings_page'
	);
}

add_action( 'admin_init', 'pp_mm_register_settings' );

function pp_mm_register_settings() {
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_NOTIFY,
		array(
			'sanitize_callback' => 'sanitize_text_field',
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_SILENT_TEST,
		array(
			'sanitize_callback' => 'sanitize_email',
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_CLIENT_REPLY_TO,
		array(
			'sanitize_callback' => function ( $value ) {
				$email = sanitize_email( (string) $value );
				return is_email( $email ) ? $email : '';
			},
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_WEEKLY_ENABLED,
		array(
			'sanitize_callback' => 'absint',
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_WEEKLY_DAY,
		array(
			'sanitize_callback' => function ( $v ) {
				$v = (int) $v;
				return ( $v >= 1 && $v <= 7 ) ? $v : 1;
			},
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_WEEKLY_HOUR,
		array(
			'sanitize_callback' => function ( $v ) {
				$v = (int) $v;
				return ( $v >= 0 && $v <= 23 ) ? $v : 8;
			},
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_TELEGRAM_TOKEN,
		array(
			'sanitize_callback' => function ( $v ) {
				return pp_mm_sanitize_channel_secret( PP_MM_OPTION_TELEGRAM_TOKEN, (string) $v, 'pp_mm_telegram_token_remove', 'pp_mm_is_valid_telegram_token', __( 'The Telegram bot token is not valid: the previous one has been kept.', 'paperplane-mail-test' ) );
			},
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_TELEGRAM_CHAT,
		array(
			'sanitize_callback' => function ( $v ) {
				$chat = pp_mm_sanitize_telegram_chat( (string) $v );
				if ( $chat === '' && trim( (string) $v ) !== '' ) {
					add_settings_error( PP_MM_OPTION_TELEGRAM_CHAT, 'invalid', __( 'The Telegram chat ID is not valid: use the numeric ID (negative for groups) or @channelname.', 'paperplane-mail-test' ) );
					return (string) get_option( PP_MM_OPTION_TELEGRAM_CHAT, '' );
				}
				return $chat;
			},
		)
	);
	register_setting(
		'pp_mm_settings',
		PP_MM_OPTION_SLACK_WEBHOOK,
		array(
			'sanitize_callback' => function ( $v ) {
				return pp_mm_sanitize_channel_secret( PP_MM_OPTION_SLACK_WEBHOOK, (string) $v, 'pp_mm_slack_webhook_remove', 'pp_mm_is_valid_slack_webhook', __( 'The Slack webhook URL is not valid (it must start with https://hooks.slack.com/services/): the previous one has been kept.', 'paperplane-mail-test' ) );
			},
		)
	);
}

/**
 * Token o webhook di un canale dal modulo delle impostazioni: vuoto = resta quello salvato, casella
 * "Rimuovi" = cancellato, valore nuovo = validato e salvato cifrato. Il valore salvato non viene mai
 * mostrato nel modulo.
 */
function pp_mm_sanitize_channel_secret( string $option, string $value, string $remove_field, callable $is_valid, string $invalid_message ): string {
	$value = trim( $value );
	// Alla prima scrittura WordPress sanifica due volte (update_option → add_option): un valore già cifrato resta com'è.
	if ( str_starts_with( $value, 'enc1:' ) ) {
		return $value;
	}
	// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verificato da options.php.
	if ( ! empty( $_POST[ $remove_field ] ) ) {
		return '';
	}
	$stored = (string) get_option( $option, '' );
	if ( $value === '' ) {
		return $stored;
	}
	if ( ! $is_valid( $value ) ) {
		add_settings_error( $option, 'invalid', $invalid_message );
		return $stored;
	}
	return pp_mm_encrypt( $value );
}

// ─── Export cifrato ──────────────────────────────────────────────────────────
// Le chiavi segrete nell'export sono cifrate con una password scelta da chi esporta:
// AES-256-GCM con chiave derivata dalla password (PBKDF2-SHA256, salt casuale).

define( 'PP_MM_EXPORT_KDF_ITERATIONS', 600000 );
define( 'PP_MM_EXPORT_MIN_PASSWORD', 12 );

function pp_mm_export_key( string $password, string $salt, int $iterations ): string {
	return hash_pbkdf2( 'sha256', $password, $salt, $iterations, 32, true );
}

function pp_mm_export_encrypt( string $plaintext, string $key ): string {
	$iv  = random_bytes( 12 );
	$tag = '';
	$ct  = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
	return base64_encode( $iv . $tag . $ct );
}

/**
 * Restituisce il testo in chiaro, o false se password errata o dati alterati (tag GCM non valido).
 */
function pp_mm_export_decrypt( string $blob, string $key ) {
	$raw = base64_decode( $blob, true );
	if ( $raw === false || strlen( $raw ) < 28 ) {
		return false;
	}
	return openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
}

// ─── Gestione azioni POST ─────────────────────────────────────────────────────

/**
 * Check manuale ("Controlla ora", "Salva e verifica", "Aggiungi e verifica"): il test va ai
 * destinatari degli alert. Restituisce il sito aggiornato, o null se non esiste più.
 */
function pp_mm_manual_check( int $id ): ?array {
	$site = pp_mm_get_site( $id );
	if ( ! $site ) {
		return null;
	}
	return pp_mm_apply_result( $site, pp_mm_check_site( $site, get_option( PP_MM_OPTION_NOTIFY, '' ) ), 'manual' );
}

/** Campi "Avvisi al cliente" dal form Aggiungi/Modifica. 'skipped': indirizzi scartati. */
function pp_mm_client_fields_from_post(): array {
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- chiamata solo dopo check_admin_referer().
	$raw    = is_string( $_POST['pp_mm_client_emails'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['pp_mm_client_emails'] ) ) : '';
	$locale = is_string( $_POST['pp_mm_client_locale'] ?? null ) ? sanitize_text_field( wp_unslash( $_POST['pp_mm_client_locale'] ) ) : '';
	$parsed = pp_mm_parse_client_emails( $raw );
	return array(
		'fields'  => array(
			'client_emails'   => implode( ', ', $parsed['valid'] ),
			'client_locale'   => pp_mm_sanitize_client_locale( $locale ),
			'client_recovery' => empty( $_POST['pp_mm_client_recovery'] ) ? 0 : 1,
		),
		'skipped' => $parsed['skipped'],
	);
	// phpcs:enable WordPress.Security.NonceVerification.Missing
}

add_action( 'admin_init', 'pp_mm_handle_actions' );

function pp_mm_handle_actions() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$action = sanitize_key( wp_unslash( $_POST['pp_mm_action'] ?? '' ) );

	$page_url = admin_url( 'admin.php?page=pp-mail-monitor' );
	// ID del sito: le azioni usano l'ID stabile della riga, mai la posizione nella lista.
	$site_id = absint( $_POST['pp_mm_site_id'] ?? 0 );

	// ── Messaggio di prova su Telegram / Slack ────────────────────────────────
	if ( $action === 'test_channel' && check_admin_referer( 'pp_mm_channel_test' ) ) {
		$channel = sanitize_key( wp_unslash( $_POST['pp_mm_channel'] ?? '' ) );
		if ( in_array( $channel, array( 'telegram', 'slack' ), true ) ) {
			pp_mm_channel_send(
				$channel,
				sprintf( /* translators: %s: domain of the central site */ __( '[PaperPlane Mail Test] Test message from %s', 'paperplane-mail-test' ), pp_mm_own_site_name() )
				. "\n\n" . __( 'If you read this, alerts will reach this chat when the central site cannot send emails.', 'paperplane-mail-test' )
			);
		}
		wp_safe_redirect( add_query_arg( 'pp_mm_channel_tested', $channel, admin_url( 'admin.php?page=pp-mail-monitor-settings' ) ) . '#pp-mm-channels' );
		exit;
	}

	// ── Aggiungi sito ──────────────────────────────────────────────────────────
	if ( $action === 'add_site' && check_admin_referer( 'pp_mm_add' ) ) {
		$raw_url   = trim( (string) wp_unslash( is_string( $_POST['pp_mm_url'] ?? null ) ? $_POST['pp_mm_url'] : '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validato da pp_mm_check_url(), salvato con esc_url_raw().
		$url_error = pp_mm_check_url( $raw_url )['code'];
		if ( $url_error !== '' ) {
			wp_safe_redirect( add_query_arg( 'pp_mm_url_error', $url_error, $page_url ) );
			exit;
		}
		$client = pp_mm_client_fields_from_post();
		$new_id = pp_mm_insert_site(
			array(
				'label'     => sanitize_text_field( wp_unslash( $_POST['pp_mm_label'] ?? '' ) ),
				'url'       => esc_url_raw( $raw_url ),
				'secret'    => pp_mm_encrypt( sanitize_text_field( wp_unslash( $_POST['pp_mm_secret'] ?? '' ) ) ),
				'frequency' => sanitize_key( wp_unslash( $_POST['pp_mm_frequency'] ?? '' ) ) === 'hourly' ? 'hourly' : 'daily',
			) + $client['fields']
		);
		$args   = array(
			'pp_mm_saved'          => '1',
			'pp_mm_skipped_emails' => $client['skipped'] ? $client['skipped'] : null,
		);
		if ( $new_id && ! empty( $_POST['pp_mm_verify'] ) ) {
			pp_mm_manual_check( $new_id );
			$args['pp_mm_checked'] = $new_id;
		}
		wp_safe_redirect( add_query_arg( $args, $page_url ) );
		exit;
	}

	// ── Elimina sito ───────────────────────────────────────────────────────────
	if ( $action === 'delete_site' && check_admin_referer( 'pp_mm_delete' ) ) {
		if ( $site_id > 0 ) {
			pp_mm_delete_site( $site_id );
		}
		wp_safe_redirect( $page_url );
		exit;
	}

	// ── Controlla ora ──────────────────────────────────────────────────────────
	if ( $action === 'check_now' && check_admin_referer( 'pp_mm_check' ) ) {
		pp_mm_manual_check( $site_id );
		// Dallo Storico si torna allo Storico dello stesso sito; altrimenti alla lista.
		$back = sanitize_key( wp_unslash( $_POST['pp_mm_return'] ?? '' ) ) === 'history'
			? add_query_arg(
				array(
					'view' => 'history',
					'site' => $site_id,
				),
				$page_url
			)
			: $page_url;
		wp_safe_redirect( add_query_arg( 'pp_mm_checked', $site_id, $back ) );
		exit;
	}

	// ── Modifica sito ─────────────────────────────────────────────────────────
	if ( $action === 'edit_site' && check_admin_referer( 'pp_mm_edit' ) ) {
		$site = pp_mm_get_site( $site_id );
		if ( ! $site ) {
			wp_safe_redirect( $page_url );
			exit;
		}

		// URL: validato come in fase di inserimento (SSRF). Campo vuoto = URL invariato.
		$raw_url   = trim( (string) wp_unslash( is_string( $_POST['pp_mm_url'] ?? null ) ? $_POST['pp_mm_url'] : '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validato da pp_mm_check_url(), salvato con esc_url_raw().
		$new_url   = $raw_url !== '' ? esc_url_raw( $raw_url ) : $site['url'];
		$url_error = $new_url !== $site['url'] ? pp_mm_check_url( $new_url )['code'] : '';
		if ( $url_error !== '' ) {
			wp_safe_redirect( add_query_arg( 'pp_mm_url_error', $url_error, $page_url ) );
			exit;
		}

		// Chiave: mai mostrata nel form. Campo vuoto = chiave invariata.
		$new_secret = sanitize_text_field( wp_unslash( $_POST['pp_mm_new_secret'] ?? '' ) );

		// Solo le colonne modificate dal form: lo stato del sito (scritto dal cron) resta com'è.
		$client    = pp_mm_client_fields_from_post();
		$frequency = sanitize_key( wp_unslash( $_POST['pp_mm_frequency'] ?? '' ) );
		$fields    = array(
			'label'     => sanitize_text_field( wp_unslash( $_POST['pp_mm_label'] ?? '' ) ),
			'frequency' => in_array( $frequency, array( 'hourly', 'daily' ), true ) ? $frequency : $site['frequency'],
		) + $client['fields'];
		if ( $new_url !== $site['url'] || $new_secret !== '' ) {
			$fields['url'] = $new_url;
			if ( $new_secret !== '' ) {
				$fields['secret'] = pp_mm_encrypt( $new_secret );
			}
			// Stato azzerato: un sito già in KO non rimanderebbe l'alert se la nuova configurazione fosse errata.
			$fields += array(
				'last_check'       => 0,
				'last_status'      => '',
				'last_message'     => '',
				'last_detail'      => '',
				'last_check_token' => '',
				'error_since'      => 0,
			);
		}
		pp_mm_update_site( $site_id, $fields );

		$args = array(
			'pp_mm_updated'        => '1',
			'pp_mm_skipped_emails' => $client['skipped'] ? $client['skipped'] : null,
		);
		if ( ! empty( $_POST['pp_mm_verify'] ) ) {
			pp_mm_manual_check( $site_id );
			$args['pp_mm_checked'] = $site_id;
		}
		wp_safe_redirect( add_query_arg( $args, $page_url ) );
		exit;
	}

	// ── Export siti ────────────────────────────────────────────────────────────
	// Due modalità: chiavi cifrate con password (predefinita) oppure senza chiavi.
	if ( $action === 'export_sites' && check_admin_referer( 'pp_mm_export' ) ) {
		$settings_url = admin_url( 'admin.php?page=pp-mail-monitor-settings' );
		$with_keys    = sanitize_key( wp_unslash( $_POST['pp_mm_export_mode'] ?? 'password' ) ) !== 'nokeys';

		if ( $with_keys ) {
			// Password non sanitizzata: è usata solo per derivare la chiave, mai salvata o mostrata.
			// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			$password = is_string( $_POST['pp_mm_export_password'] ?? null ) ? wp_unslash( $_POST['pp_mm_export_password'] ) : '';
			$confirm  = is_string( $_POST['pp_mm_export_password2'] ?? null ) ? wp_unslash( $_POST['pp_mm_export_password2'] ) : '';
			// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
			if ( mb_strlen( $password ) < PP_MM_EXPORT_MIN_PASSWORD ) {
				wp_safe_redirect( add_query_arg( 'pp_mm_export_error', 'short', $settings_url ) );
				exit;
			}
			if ( ! hash_equals( $password, $confirm ) ) {
				wp_safe_redirect( add_query_arg( 'pp_mm_export_error', 'mismatch', $settings_url ) );
				exit;
			}
			$salt = random_bytes( 16 );
			$key  = pp_mm_export_key( $password, $salt, PP_MM_EXPORT_KDF_ITERATIONS );
		}

		$export_sites = array_map(
			function ( $site ) use ( $with_keys, &$key ) {
				$row = array(
					'label'           => $site['label'] ?? '',
					'url'             => $site['url'] ?? '',
					'frequency'       => $site['frequency'] ?? 'daily',
					'client_emails'   => $site['client_emails'] ?? '',
					'client_locale'   => $site['client_locale'] ?? 'it_IT',
					'client_recovery' => empty( $site['client_recovery'] ) ? '0' : '1',
				);
				if ( $with_keys ) {
					$row['secret_enc'] = pp_mm_export_encrypt( pp_mm_decrypt( $site['secret'] ?? '' ), $key );
				}
				return $row;
			},
			pp_mm_get_all_sites()
		);

		$export = array(
			'version'     => '2.0',
			'exported_at' => wp_date( 'c' ),
			'plugin'      => 'paperplane-mail-test',
			'keys'        => $with_keys ? 'encrypted' : 'none',
		);
		if ( $with_keys ) {
			$export['cipher'] = 'aes-256-gcm';
			$export['kdf']    = array(
				'alg'        => 'pbkdf2-sha256',
				'iterations' => PP_MM_EXPORT_KDF_ITERATIONS,
				'salt'       => base64_encode( $salt ),
			);
		}
		$export['sites'] = $export_sites;

		$filename = 'pp-mail-monitor-export-' . wp_date( 'Y-m-d' ) . ( $with_keys ? '' : '-senza-chiavi' ) . '.json';
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Cache-Control: no-cache, no-store, must-revalidate' );
		header( 'Pragma: no-cache' );
		echo wp_json_encode( $export, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		exit;
	}

	// ── Import siti ────────────────────────────────────────────────────────────
	if ( $action === 'import_sites' && check_admin_referer( 'pp_mm_import' ) ) {
		$settings_url = admin_url( 'admin.php?page=pp-mail-monitor-settings' );
		$file         = $_FILES['pp_mm_import_file'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- errore, dimensione ed estensione verificati qui sotto; si legge solo tmp_name.

		if ( ! $file || $file['error'] !== UPLOAD_ERR_OK ) {
			wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'upload', $settings_url ) );
			exit;
		}
		if ( $file['size'] > 256 * 1024 ) {
			wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'size', $settings_url ) );
			exit;
		}
		if ( strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) ) !== 'json' ) {
			wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'type', $settings_url ) );
			exit;
		}

		$content = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- file caricato in locale, non un URL.
		$data    = json_decode( $content, true );

		if (
			! is_array( $data ) ||
			( $data['plugin'] ?? '' ) !== 'paperplane-mail-test' ||
			! isset( $data['sites'] ) ||
			! is_array( $data['sites'] )
		) {
			wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'format', $settings_url ) );
			exit;
		}

		$mode     = sanitize_key( wp_unslash( $_POST['pp_mm_import_mode'] ?? '' ) );
		$mode     = in_array( $mode, array( 'replace', 'merge' ), true ) ? $mode : 'replace';
		$imported = array();

		// Chiavi nel file: 'encrypted' (password), 'none' (senza chiavi), 'plain' (export ≤ 1.1.9, in chiaro).
		$keys = $data['keys'] ?? 'plain';
		if ( ! in_array( $keys, array( 'encrypted', 'none', 'plain' ), true ) ) {
			wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'format', $settings_url ) );
			exit;
		}
		if ( $keys === 'encrypted' ) {
			$kdf        = is_array( $data['kdf'] ?? null ) ? $data['kdf'] : array();
			$salt       = base64_decode( (string) ( $kdf['salt'] ?? '' ), true );
			$iterations = (int) ( $kdf['iterations'] ?? 0 );
			// Limiti sulle iterazioni: un file costruito ad arte non deve bloccare il server.
			if ( ( $kdf['alg'] ?? '' ) !== 'pbkdf2-sha256' || ( $data['cipher'] ?? '' ) !== 'aes-256-gcm'
				|| $salt === false || strlen( $salt ) < 16 || $iterations < 100000 || $iterations > 5000000 ) {
				wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'format', $settings_url ) );
				exit;
			}
			$password = is_string( $_POST['pp_mm_import_password'] ?? null ) ? wp_unslash( $_POST['pp_mm_import_password'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- usata solo per derivare la chiave.
			if ( $password === '' ) {
				wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'nopassword', $settings_url ) );
				exit;
			}
			$import_key = pp_mm_export_key( $password, $salt, $iterations );
		}

		foreach ( $data['sites'] as $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			// Il JSON può contenere qualsiasi tipo: i campi non stringa diventano '' (un array in trim() è un fatal error).
			$raw = array_map(
				function ( $v ) {
					return is_string( $v ) ? $v : '';
				},
				$raw
			);
			$url = esc_url_raw( trim( $raw['url'] ?? '' ) );
			if ( ! pp_mm_is_url_allowed( $url ) ) {
				continue;
			}
			$freq = $raw['frequency'] ?? 'daily';
			if ( ! in_array( $freq, array( 'hourly', 'daily' ), true ) ) {
				$freq = 'daily';
			}
			if ( $keys === 'encrypted' ) {
				$secret = pp_mm_export_decrypt( $raw['secret_enc'] ?? '', $import_key );
				// Password errata o file alterato: si annulla tutto l'import, nessun sito viene salvato.
				if ( $secret === false ) {
					wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'password', $settings_url ) );
					exit;
				}
			} else {
				$secret = $keys === 'plain' ? ( $raw['secret'] ?? '' ) : '';
			}
			$site = array(
				'label'           => sanitize_text_field( $raw['label'] ?? '' ),
				'url'             => $url,
				'secret'          => pp_mm_encrypt( sanitize_text_field( $secret ) ),
				'frequency'       => $freq,
				'last_check'      => 0,
				'last_status'     => '',
				'last_message'    => '',
				// Export precedenti alla 1.3.0: nessun cliente, italiano, ripristino attivo.
				'client_emails'   => implode( ', ', pp_mm_parse_client_emails( $raw['client_emails'] ?? '' )['valid'] ),
				'client_locale'   => pp_mm_sanitize_client_locale( $raw['client_locale'] ?? '' ),
				'client_recovery' => ( $raw['client_recovery'] ?? '1' ) === '0' ? 0 : 1,
			);
			// Sito senza chiave: già in KO con la causa, così il cron non manda un alert per ogni sito importato.
			if ( $site['secret'] === '' ) {
				$site['last_status']  = 'error';
				$site['last_message'] = pp_mm_missing_key_message();
				$site['error_since']  = time();
			}
			$imported[] = $site;
		}

		if ( empty( $imported ) ) {
			wp_safe_redirect( add_query_arg( 'pp_mm_import_error', 'empty', $settings_url ) );
			exit;
		}

		if ( $mode === 'replace' ) {
			pp_mm_delete_all_sites();
		}
		foreach ( $imported as $site ) {
			pp_mm_insert_site( $site );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'pp_mm_imported'        => count( $imported ),
					'pp_mm_imported_nokeys' => $keys === 'none' ? 1 : null,
				),
				admin_url( 'admin.php?page=pp-mail-monitor' )
			)
		);
		exit;
	}
}

// ─── Pulizia alla disattivazione ──────────────────────────────────────────────

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( PP_MM_CRON_HOOK );
	}
);

// ─── Pagina: Siti monitorati ──────────────────────────────────────────────────

/** Campi "Avvisi al cliente" nel form Modifica (riga a tutta larghezza sotto gli altri campi). */
function pp_mm_render_client_fields_inline( array $site ): void {
	$id = (int) $site['id'];
	?>
	<fieldset style="flex-basis:100%;display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:0;padding:0;border:0">
		<legend style="float:left;margin-right:4px;font-weight:600"><?php esc_html_e( 'Client notifications', 'paperplane-mail-test' ); ?></legend>
		<label style="display:flex;align-items:center;gap:6px">
			<?php esc_html_e( 'Addresses', 'paperplane-mail-test' ); ?>
			<input type="text" name="pp_mm_client_emails" class="regular-text" value="<?php echo esc_attr( $site['client_emails'] ); ?>" placeholder="cliente@esempio.it" aria-describedby="pp-mm-client-desc-<?php echo (int) $id; ?>">
		</label>
		<label style="display:flex;align-items:center;gap:6px">
			<?php esc_html_e( 'Language', 'paperplane-mail-test' ); ?>
			<select name="pp_mm_client_locale">
				<?php foreach ( pp_mm_client_locales() as $locale => $language ) : ?>
					<option value="<?php echo esc_attr( $locale ); ?>" lang="<?php echo esc_attr( substr( $locale, 0, 2 ) ); ?>" <?php selected( $site['client_locale'], $locale ); ?>><?php echo esc_html( $language ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label style="display:flex;align-items:center;gap:6px">
			<input type="checkbox" name="pp_mm_client_recovery" value="1" <?php checked( (int) $site['client_recovery'], 1 ); ?>>
			<?php esc_html_e( 'Also tell the client when the problem is solved', 'paperplane-mail-test' ); ?>
		</label>
		<span id="pp-mm-client-desc-<?php echo (int) $id; ?>" style="flex-basis:100%;color:#646970;font-size:.9em"><?php echo esc_html( sprintf( /* translators: %d: maximum number of addresses */ __( 'Optional. Up to %d addresses separated by comma: they receive an email when the site cannot send emails or is not reachable.', 'paperplane-mail-test' ), PP_MM_CLIENT_MAX_EMAILS ) ); ?></span>
	</fieldset>
	<?php
}

function pp_mm_render_sites_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'paperplane-mail-test' ) );
	}
	if ( sanitize_key( wp_unslash( $_GET['view'] ?? '' ) ) === 'history' ) {
		pp_mm_render_history_page( absint( $_GET['site'] ?? 0 ) );
		return;
	}

	$page_url = admin_url( 'admin.php?page=pp-mail-monitor' );
	// Parametri della lista: solo valori da elenchi fissi o numeri (nessun input libero nell'SQL).
	$search   = sanitize_text_field( wp_unslash( $_GET['s'] ?? '' ) );
	$status   = sanitize_key( wp_unslash( $_GET['status'] ?? '' ) );
	$status   = in_array( $status, array( 'error', 'ok', 'pending' ), true ) ? $status : '';
	$orderby  = sanitize_key( wp_unslash( $_GET['orderby'] ?? '' ) );
	$orderby  = in_array( $orderby, array( 'label', 'last_check', 'status' ), true ) ? $orderby : 'label';
	$order    = sanitize_key( wp_unslash( $_GET['order'] ?? '' ) ) === 'desc' ? 'desc' : 'asc';
	$paged    = max( 1, absint( $_GET['paged'] ?? 1 ) );
	$per_page = 50;
	$list     = pp_mm_query_sites( compact( 'search', 'status', 'orderby', 'order', 'paged', 'per_page' ) );
	$sites    = $list['items'];
	$counts   = pp_mm_status_counts();
	$checked  = isset( $_GET['pp_mm_checked'] ) ? pp_mm_get_site( absint( $_GET['pp_mm_checked'] ) ) : null;
	// Link della lista che conservano ricerca, filtro e ordinamento correnti.
	$list_url = function ( array $changes ) use ( $page_url, $search, $status, $orderby, $order ) {
		$args = array_merge(
			array(
				's'       => $search,
				'status'  => $status,
				'orderby' => $orderby,
				'order'   => $order,
			),
			$changes
		);
		return add_query_arg( array_map( 'rawurlencode', array_filter( $args, static fn( $v ) => (string) $v !== '' ) ), $page_url );
	};
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Monitored Sites', 'paperplane-mail-test' ); ?></h1>
		<?php // Marcatore standard di WordPress: gli avvisi (di sistema e del plugin) vanno subito dopo il titolo. ?>
		<hr class="wp-header-end">

		<?php
		// Il cron gira ogni 5 minuti: se è fermo da più di 15 i check non partono (es. sito senza visite e senza cron di sistema).
		$last_cron = (int) get_option( 'pp_mm_last_cron_run', 0 );
		if ( $counts['all'] > 0 && ( ! $last_cron || time() - $last_cron > 15 * MINUTE_IN_SECONDS ) ) :
			?>
			<div class="notice notice-warning"><p>
				<?php
				echo $last_cron
					? esc_html( sprintf( /* translators: %s: time since the last run (e.g. "2 hours") */ __( 'The checks have not run for %s: WP-Cron is not running regularly. Configure a system cron that calls wp-cron.php every 5 minutes (see the README).', 'paperplane-mail-test' ), human_time_diff( $last_cron, time() ) ) )
					: esc_html__( 'The checks have not run yet: WP-Cron is not running regularly. Configure a system cron that calls wp-cron.php every 5 minutes (see the README).', 'paperplane-mail-test' );
				?>
			</p></div>
		<?php endif; ?>

		<?php pp_mm_render_own_mail_notice(); ?>

		<?php if ( pp_mm_client_reply_to() === '' && pp_mm_count_sites_with_clients() > 0 ) : ?>
			<div class="notice notice-warning"><p>
				<?php
				printf(
					/* translators: %s link to the settings page */
					esc_html__( 'Some sites have client addresses, but no email is sent to clients until you enter the Reply-To address in %s.', 'paperplane-mail-test' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=pp-mail-monitor-settings' ) ) . '">' . esc_html__( 'Settings', 'paperplane-mail-test' ) . '</a>'
				);
				?>
			</p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['pp_mm_skipped_emails'] ) ) : ?>
			<div class="notice notice-warning is-dismissible"><p><?php echo esc_html( sprintf( /* translators: %d: maximum number of addresses per site */ __( 'Some client addresses were not saved because they are not valid or exceed the limit of %d per site.', 'paperplane-mail-test' ), PP_MM_CLIENT_MAX_EMAILS ) ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['pp_mm_saved'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Site added.', 'paperplane-mail-test' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['pp_mm_updated'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Site updated.', 'paperplane-mail-test' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['pp_mm_url_error'] ) ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( pp_mm_url_error_message( sanitize_key( wp_unslash( $_GET['pp_mm_url_error'] ) ) ) ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['pp_mm_imported_nokeys'] ) ) : ?>
			<div class="notice notice-warning is-dismissible"><p><?php esc_html_e( 'The sites were imported without secret keys: enter the key of each site with Edit (copy it from Tools → PaperPlane Mail Test on the client site, or generate a new one there).', 'paperplane-mail-test' ); ?></p></div>
		<?php endif; ?>
		<?php if ( isset( $_GET['pp_mm_imported'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p>
				<?php
				printf(
					/* translators: %d number of imported sites */
					esc_html__( '%d sites imported successfully.', 'paperplane-mail-test' ),
					absint( $_GET['pp_mm_imported'] )
				);
				?>
			</p></div>
		<?php endif; ?>
		<?php if ( $checked ) : ?>
			<div class="notice notice-<?php echo $checked['last_status'] === 'ok' ? 'success' : 'error'; ?> is-dismissible">
				<p>Check <strong><?php echo esc_html( $checked['label'] ? $checked['label'] : $checked['url'] ); ?></strong>:
				<?php echo $checked['last_status'] === 'ok' ? '✔ OK' : '✖ KO — ' . esc_html( $checked['last_message'] ); ?></p>
			</div>
		<?php endif; ?>

		<p><?php printf( /* translators: %s: name of the child plugin */ esc_html__( 'Periodically checks that the mail function works on each site. Requires the %s plugin installed on each monitored site.', 'paperplane-mail-test' ), '<strong>PaperPlane Mail Test Child</strong>' ); ?></p>

		<h2><?php esc_html_e( 'Sites', 'paperplane-mail-test' ); ?> <span style="font-weight:normal;color:#646970">(<?php echo (int) $counts['all']; ?>)</span></h2>

		<?php if ( $counts['all'] > 0 ) : ?>
		<ul class="subsubsub" style="float:none;margin:0 0 8px">
			<?php
			$filters = array(
				''        => __( 'All', 'paperplane-mail-test' ),
				'error'   => __( 'KO', 'paperplane-mail-test' ),
				'ok'      => __( 'OK', 'paperplane-mail-test' ),
				'pending' => __( 'Never checked', 'paperplane-mail-test' ),
			);
			$last    = array_key_last( $filters );
			foreach ( $filters as $key => $label ) {
				$n       = $counts[ $key === '' ? 'all' : $key ];
				$current = $status === $key;
				// Il separatore "|" sta dentro <li>, come nell'admin di WordPress (una <ul> può contenere solo <li>).
				echo '<li><a href="' . esc_url(
					$list_url(
						array(
							'status' => $key,
							'paged'  => '',
						)
					)
				) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>'
					. esc_html( $label ) . ' <span class="count">(' . (int) $n . ')</span></a>' . ( $key === $last ? '' : ' |' ) . '</li>';
			}
			?>
		</ul>
		<form method="get" class="search-form" style="margin:0 0 12px">
			<input type="hidden" name="page" value="pp-mail-monitor">
			<?php
			if ( $status !== '' ) :
				?>
				<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>"><?php endif; ?>
			<label class="screen-reader-text" for="pp-mm-search"><?php esc_html_e( 'Search sites', 'paperplane-mail-test' ); ?></label>
			<input type="search" id="pp-mm-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Name or URL', 'paperplane-mail-test' ); ?>">
			<button type="submit" class="button"><?php esc_html_e( 'Search sites', 'paperplane-mail-test' ); ?></button>
			<?php if ( $search !== '' ) : ?>
				<a href="
				<?php
				echo esc_url(
					$list_url(
						array(
							's'     => '',
							'paged' => '',
						)
					)
				);
				?>
				"><?php esc_html_e( 'Clear search', 'paperplane-mail-test' ); ?></a>
			<?php endif; ?>
		</form>
		<?php endif; ?>

		<?php if ( ! empty( $sites ) ) : ?>
		<style>
			/* Righe alternate per sito (non per <tr>: ogni sito ha anche la riga nascosta del form Modifica). */
			.pp-mm-sites tbody tr.pp-mm-row-even { background: #fff; }
			.pp-mm-sites tbody tr.pp-mm-row-odd { background: #f6f7f7; }
			.pp-mm-sites tbody tr.pp-mm-site > td,
			.pp-mm-sites tbody tr.pp-mm-edit-row > td { border-bottom: 1px solid #dcdcde; }
			/* Form Modifica aperto: il bordo va sotto il form, sito e form restano un unico blocco. */
			.pp-mm-sites tbody tr.pp-mm-site.pp-mm-editing > td { border-bottom: 0; }
		</style>
			<?php
			// Intestazione ordinabile: link con aria-sort sulla colonna ordinata.
			$sortable = function ( string $key, string $label ) use ( $orderby, $order, $list_url ) {
				$is_current = $orderby === $key;
				$next       = $is_current && $order === 'asc' ? 'desc' : 'asc';
				$aria       = $is_current ? ' aria-sort="' . ( $order === 'asc' ? 'ascending' : 'descending' ) . '"' : '';
				$arrow      = $is_current ? ( $order === 'asc' ? ' ▲' : ' ▼' ) : '';
				return '<th scope="col"' . $aria . '><a href="' . esc_url(
					$list_url(
						array(
							'orderby' => $key,
							'order'   => $next,
							'paged'   => '',
						)
					)
				) . '">' . esc_html( $label ) . '<span aria-hidden="true">' . $arrow . '</span></a></th>';
			};
	?>
		<table class="widefat pp-mm-sites" style="margin-bottom:12px">
			<caption class="screen-reader-text"><?php esc_html_e( 'Monitored Sites', 'paperplane-mail-test' ); ?></caption>
			<thead>
				<tr>
					<?php echo $sortable( 'label', __( 'Site', 'paperplane-mail-test' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML costruito con esc_url() ed esc_html(). ?>
					<th scope="col"><?php esc_html_e( 'Frequency', 'paperplane-mail-test' ); ?></th>
					<?php echo $sortable( 'last_check', __( 'Last check', 'paperplane-mail-test' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML costruito con esc_url() ed esc_html(). ?>
					<th scope="col"><?php esc_html_e( 'Next check', 'paperplane-mail-test' ); ?></th>
					<?php echo $sortable( 'status', __( 'Status', 'paperplane-mail-test' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML costruito con esc_url() ed esc_html(). ?>
					<th scope="col"><?php esc_html_e( 'Actions', 'paperplane-mail-test' ); ?></th>
				</tr>
			</thead>
			<tbody>
			<?php
			$row_n = 0;
			foreach ( $sites as $site ) :
				$row_class = ( 0 === $row_n % 2 ) ? 'pp-mm-row-even' : 'pp-mm-row-odd';
				++$row_n;
				$site_name  = $site['label'] ? $site['label'] : $site['url'];
				$edit_id    = 'pp-mm-edit-' . (int) $site['id'];
				$status_st  = $site['last_status'];
				$last_check = $site['last_check'] ? wp_date( 'Y/m/d H:i', $site['last_check'] ) : '—';
				$color      = $status_st === 'ok' ? '#007017' : ( $status_st === 'error' ? '#b32d2e' : '#646970' );
				$label_st   = $status_st === 'ok' ? '✔ OK' : ( $status_st === 'error' ? '✖ KO' : '—' );

				$last_ts = (int) $site['last_check'];
				if ( ! $last_ts ) {
					$next_check = esc_html__( 'Pending', 'paperplane-mail-test' );
				} elseif ( pp_mm_is_due( $site, time() ) ) {
					$next_check = esc_html__( 'Soon', 'paperplane-mail-test' );
				} else {
					// Orario indicativo: primo giro del cron (ogni 5 minuti) dopo la soglia di pp_mm_is_due().
					$next_check = wp_date( 'Y/m/d H:i', $last_ts + pp_mm_check_threshold( $site ) );
				}
				$history_url = add_query_arg(
					array(
						'view' => 'history',
						'site' => (int) $site['id'],
					),
					$page_url
				);
				?>
				<tr class="pp-mm-site <?php echo esc_attr( $row_class ); ?>">
					<td>
						<strong><?php echo esc_html( $site_name ); ?></strong><br>
						<span style="color:#646970;font-size:.9em"><?php echo esc_html( $site['url'] ); ?></span>
						<?php if ( $site['client_emails'] !== '' ) : ?>
							<br><span style="color:#646970;font-size:.85em"><?php echo esc_html( sprintf( /* translators: %s: client email addresses */ __( 'Client: %s', 'paperplane-mail-test' ), $site['client_emails'] ) ); ?></span>
						<?php endif; ?>
					</td>
					<td><?php echo $site['frequency'] === 'hourly' ? esc_html__( 'Every hour', 'paperplane-mail-test' ) : esc_html__( 'Every day', 'paperplane-mail-test' ); ?></td>
					<td><?php echo esc_html( $last_check ); ?></td>
					<td><?php echo esc_html( $next_check ); ?></td>
					<td style="color:<?php echo esc_attr( $color ); ?>;font-weight:bold">
						<?php echo esc_html( $label_st ); ?>
						<?php if ( $status_st === 'error' ) : ?>
							<?php if ( $site['last_message'] ) : ?>
								<br><span style="font-weight:normal;font-size:.85em"><?php echo esc_html( $site['last_message'] ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $site['last_detail'] ) ) : ?>
								<br><span style="font-weight:normal;font-size:.8em;color:#646970"><?php echo esc_html( $site['last_detail'] ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $site['error_since'] ) ) : ?>
								<br><span style="font-weight:normal;font-size:.8em;color:#646970"><?php printf( /* translators: %1$s: date and time, %2$s: elapsed time (e.g. "2 hours") */ esc_html__( 'KO since %1$s (%2$s)', 'paperplane-mail-test' ), esc_html( wp_date( 'Y/m/d H:i', (int) $site['error_since'] ) ), esc_html( human_time_diff( (int) $site['error_since'], time() ) ) ); ?></span>
							<?php endif; ?>
							<?php if ( $site['client_alert'] !== '' ) : ?>
								<br><span style="font-weight:normal;font-size:.8em;color:#646970"><?php esc_html_e( 'Client notified', 'paperplane-mail-test' ); ?></span>
							<?php endif; ?>
						<?php endif; ?>
					</td>
					<td>
						<form method="post" style="display:inline">
							<?php wp_nonce_field( 'pp_mm_check' ); ?>
							<input type="hidden" name="pp_mm_action" value="check_now">
							<input type="hidden" name="pp_mm_site_id" value="<?php echo (int) $site['id']; ?>">
							<button type="submit" class="button button-secondary" aria-label="<?php echo esc_attr( __( 'Check now', 'paperplane-mail-test' ) . ': ' . $site_name ); ?>"><?php esc_html_e( 'Check now', 'paperplane-mail-test' ); ?></button>
						</form>
						&nbsp;
						<button type="button" class="button button-secondary pp-mm-edit-btn" data-row="<?php echo esc_attr( $edit_id ); ?>" aria-expanded="false" aria-controls="<?php echo esc_attr( $edit_id ); ?>" aria-label="<?php echo esc_attr( __( 'Edit', 'paperplane-mail-test' ) . ': ' . $site_name ); ?>"><?php esc_html_e( 'Edit', 'paperplane-mail-test' ); ?></button>
						&nbsp;
						<a class="button button-secondary" href="<?php echo esc_url( $history_url ); ?>" aria-label="<?php echo esc_attr( __( 'History', 'paperplane-mail-test' ) . ': ' . $site_name ); ?>"><?php esc_html_e( 'History', 'paperplane-mail-test' ); ?></a>
						&nbsp;
						<form method="post" style="display:inline" onsubmit="return confirm('<?php echo esc_js( __( 'Remove this site?', 'paperplane-mail-test' ) ); ?>')">
							<?php wp_nonce_field( 'pp_mm_delete' ); ?>
							<input type="hidden" name="pp_mm_action" value="delete_site">
							<input type="hidden" name="pp_mm_site_id" value="<?php echo (int) $site['id']; ?>">
							<button type="submit" class="button button-link-delete" aria-label="<?php echo esc_attr( __( 'Remove', 'paperplane-mail-test' ) . ': ' . $site_name ); ?>"><?php esc_html_e( 'Remove', 'paperplane-mail-test' ); ?></button>
						</form>
					</td>
				</tr>
				<tr id="<?php echo esc_attr( $edit_id ); ?>" class="pp-mm-edit-row <?php echo esc_attr( $row_class ); ?>" style="display:none">
					<td colspan="6" style="padding:12px 16px">
						<form method="post" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
							<?php wp_nonce_field( 'pp_mm_edit' ); ?>
							<input type="hidden" name="pp_mm_action" value="edit_site">
							<input type="hidden" name="pp_mm_site_id" value="<?php echo (int) $site['id']; ?>">
							<label style="display:flex;align-items:center;gap:6px">
								<strong><?php esc_html_e( 'Name / label', 'paperplane-mail-test' ); ?></strong>
								<input type="text" name="pp_mm_label" class="regular-text" value="<?php echo esc_attr( $site['label'] ); ?>">
							</label>
							<label style="display:flex;align-items:center;gap:6px">
								<strong><?php esc_html_e( 'Site URL', 'paperplane-mail-test' ); ?></strong>
								<input type="url" name="pp_mm_url" class="regular-text" value="<?php echo esc_attr( $site['url'] ); ?>" required>
							</label>
							<label style="display:flex;align-items:center;gap:6px">
								<strong><?php esc_html_e( 'New secret key', 'paperplane-mail-test' ); ?></strong>
								<input type="password" name="pp_mm_new_secret" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo esc_attr__( 'Leave empty to keep the current key', 'paperplane-mail-test' ); ?>">
							</label>
							<label style="display:flex;align-items:center;gap:6px">
								<strong><?php esc_html_e( 'Frequency', 'paperplane-mail-test' ); ?></strong>
								<select name="pp_mm_frequency">
									<option value="daily" <?php selected( $site['frequency'], 'daily' ); ?>><?php esc_html_e( 'Every day', 'paperplane-mail-test' ); ?></option>
									<option value="hourly" <?php selected( $site['frequency'], 'hourly' ); ?>><?php esc_html_e( 'Every hour', 'paperplane-mail-test' ); ?></option>
								</select>
							</label>
							<?php pp_mm_render_client_fields_inline( $site ); ?>
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Save changes', 'paperplane-mail-test' ); ?></button>
							<button type="submit" name="pp_mm_verify" value="1" class="button button-secondary"><?php esc_html_e( 'Save and verify', 'paperplane-mail-test' ); ?></button>
							<button type="button" class="button button-secondary pp-mm-cancel-btn" data-row="<?php echo esc_attr( $edit_id ); ?>"><?php esc_html_e( 'Cancel', 'paperplane-mail-test' ); ?></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
			<?php
			$pages = (int) ceil( $list['total'] / $per_page );
			if ( $pages > 1 ) :
				?>
			<nav class="tablenav" aria-label="<?php esc_attr_e( 'Sites pagination', 'paperplane-mail-test' ); ?>" style="margin-bottom:24px">
				<div class="tablenav-pages">
					<span class="displaying-num"><?php echo esc_html( sprintf( /* translators: %s: number of sites */ _n( '%s site', '%s sites', $list['total'], 'paperplane-mail-test' ), number_format_i18n( $list['total'] ) ) ); ?></span>
						<?php
						echo paginate_links( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- HTML di core; testi passati già escapati.
							array(
								'base'      => add_query_arg( 'paged', '%#%', $list_url( array( 'paged' => '' ) ) ),
								'format'    => '',
								'current'   => $paged,
								'total'     => $pages,
								'prev_text' => '&laquo;<span class="screen-reader-text"> ' . esc_html__( 'Previous page', 'paperplane-mail-test' ) . '</span>',
								'next_text' => '<span class="screen-reader-text">' . esc_html__( 'Next page', 'paperplane-mail-test' ) . ' </span>&raquo;',
							)
						);
						?>
				</div>
			</nav>
			<?php endif; ?>
		<script>
		document.querySelectorAll('.pp-mm-edit-btn').forEach(function(btn) {
			btn.addEventListener('click', function() {
				var row = document.getElementById(btn.dataset.row);
				var open = row.style.display === 'none';
				row.style.display = open ? '' : 'none';
				btn.setAttribute('aria-expanded', open ? 'true' : 'false');
				btn.closest('tr').classList.toggle('pp-mm-editing', open);
				// Focus sul primo campo del form appena aperto (utenti tastiera e screen reader).
				if ( open ) {
					row.querySelector('input:not([type=hidden])').focus();
				}
			});
		});
		document.querySelectorAll('.pp-mm-cancel-btn').forEach(function(btn) {
			btn.addEventListener('click', function() {
				var row     = document.getElementById(btn.dataset.row);
				var editBtn = row.previousElementSibling.querySelector('.pp-mm-edit-btn');
				row.style.display = 'none';
				row.previousElementSibling.classList.remove('pp-mm-editing');
				// Il focus torna al pulsante Modifica che ha aperto il form.
				editBtn.setAttribute('aria-expanded', 'false');
				editBtn.focus();
			});
		});
		</script>
		<?php elseif ( $counts['all'] > 0 ) : ?>
			<p><?php esc_html_e( 'No sites match the search or filter.', 'paperplane-mail-test' ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'No sites configured.', 'paperplane-mail-test' ); ?></p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Add site', 'paperplane-mail-test' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'pp_mm_add' ); ?>
			<input type="hidden" name="pp_mm_action" value="add_site">
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="pp_mm_label"><?php esc_html_e( 'Name / label', 'paperplane-mail-test' ); ?></label></th>
					<td><input type="text" id="pp_mm_label" name="pp_mm_label" class="regular-text" placeholder="Es. Client Site"></td>
				</tr>
				<tr>
					<th><label for="pp_mm_url"><?php esc_html_e( 'Site URL', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="url" id="pp_mm_url" name="pp_mm_url" class="regular-text" placeholder="https://esempio.it">
						<p class="description"><?php esc_html_e( 'Must start with https://.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_secret"><?php esc_html_e( 'Secret key', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="text" id="pp_mm_secret" name="pp_mm_secret" class="regular-text" placeholder="<?php echo esc_attr__( 'Copy from Tools → Mail Test on the site', 'paperplane-mail-test' ); ?>">
						<p class="description"><?php printf( /* translators: %s: admin menu path */ esc_html__( 'Available in %s on the site to monitor.', 'paperplane-mail-test' ), '<strong>Tools → Mail Test</strong>' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_frequency"><?php esc_html_e( 'Check frequency', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<select id="pp_mm_frequency" name="pp_mm_frequency">
							<option value="daily"><?php esc_html_e( 'Every day', 'paperplane-mail-test' ); ?></option>
							<option value="hourly"><?php esc_html_e( 'Every hour', 'paperplane-mail-test' ); ?></option>
						</select>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_client_emails"><?php esc_html_e( 'Client notifications', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="text" id="pp_mm_client_emails" name="pp_mm_client_emails" class="regular-text" placeholder="cliente@esempio.it" aria-describedby="pp_mm_client_emails_desc">
						<p class="description" id="pp_mm_client_emails_desc"><?php echo esc_html( sprintf( /* translators: %d: maximum number of addresses */ __( 'Optional. Up to %d addresses separated by comma: they receive an email when the site cannot send emails or is not reachable.', 'paperplane-mail-test' ), PP_MM_CLIENT_MAX_EMAILS ) ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_client_locale"><?php esc_html_e( 'Client language', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<select id="pp_mm_client_locale" name="pp_mm_client_locale">
							<?php foreach ( pp_mm_client_locales() as $locale => $language ) : ?>
								<option value="<?php echo esc_attr( $locale ); ?>" lang="<?php echo esc_attr( substr( $locale, 0, 2 ) ); ?>"><?php echo esc_html( $language ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Recovery email', 'paperplane-mail-test' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="pp_mm_client_recovery" value="1" checked>
							<?php esc_html_e( 'Also tell the client when the problem is solved', 'paperplane-mail-test' ); ?>
						</label>
					</td>
				</tr>
			</table>
			<p class="submit">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Add site', 'paperplane-mail-test' ); ?></button>
				<button type="submit" name="pp_mm_verify" value="1" class="button button-secondary"><?php esc_html_e( 'Add and verify', 'paperplane-mail-test' ); ?></button>
			</p>
		</form>
	</div>
	<?php
}

// ─── Pagina: Storico di un sito ──────────────────────────────────────────────

function pp_mm_render_history_page( int $site_id ) {
	$page_url = admin_url( 'admin.php?page=pp-mail-monitor' );
	$site     = pp_mm_get_site( $site_id );
	echo '<div class="wrap">';
	if ( ! $site ) {
		echo '<h1>' . esc_html__( 'History', 'paperplane-mail-test' ) . '</h1><hr class="wp-header-end"><p>' . esc_html__( 'Site not found.', 'paperplane-mail-test' ) . '</p>';
		echo '<p><a href="' . esc_url( $page_url ) . '">&larr; ' . esc_html__( 'Back to the sites', 'paperplane-mail-test' ) . '</a></p></div>';
		return;
	}
	$name    = $site['label'] ? $site['label'] : $site['url'];
	$history = pp_mm_get_site_history( $site_id, 30, 200 );
	$avail   = $history['total'] ? round( 100 * ( $history['total'] - $history['ko'] ) / $history['total'], 1 ) : null;
	?>
		<h1><?php echo esc_html( sprintf( /* translators: %s: site name */ __( 'History: %s', 'paperplane-mail-test' ), $name ) ); ?></h1>
		<hr class="wp-header-end">
		<?php if ( absint( $_GET['pp_mm_checked'] ?? 0 ) === $site_id ) : ?>
			<div class="notice notice-<?php echo $site['last_status'] === 'ok' ? 'success' : 'error'; ?> is-dismissible">
				<p>Check <strong><?php echo esc_html( $name ); ?></strong>:
				<?php echo $site['last_status'] === 'ok' ? '✔ OK' : '✖ KO — ' . esc_html( $site['last_message'] ); ?></p>
			</div>
		<?php endif; ?>
		<p><a href="<?php echo esc_url( $page_url ); ?>">&larr; <?php esc_html_e( 'Back to the sites', 'paperplane-mail-test' ); ?></a></p>

		<?php
		$status = $site['last_status'];
		$color  = $status === 'ok' ? '#007017' : ( $status === 'error' ? '#b32d2e' : '#646970' );
		if ( $status === 'ok' ) {
			$status_text = '✔ OK';
		} elseif ( $status === 'error' ) {
			$status_text = $site['error_since']
				? sprintf( /* translators: %1$s: date and time, %2$s: elapsed time (e.g. "2 hours") */ __( '✖ KO since %1$s (%2$s)', 'paperplane-mail-test' ), wp_date( 'Y/m/d H:i', $site['error_since'] ), human_time_diff( $site['error_since'], time() ) )
				: '✖ KO';
		} else {
			$status_text = __( 'Never checked', 'paperplane-mail-test' );
		}
		?>
		<table class="form-table" role="presentation" style="max-width:1000px">
			<tr>
				<th scope="row"><?php esc_html_e( 'Name', 'paperplane-mail-test' ); ?></th>
				<td><?php echo $site['label'] !== '' ? esc_html( $site['label'] ) : '<span style="color:#646970">' . esc_html__( '(no name)', 'paperplane-mail-test' ) . '</span>'; ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'URL', 'paperplane-mail-test' ); ?></th>
				<td><a href="<?php echo esc_url( $site['url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $site['url'] ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'paperplane-mail-test' ); ?></span></a></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Frequency', 'paperplane-mail-test' ); ?></th>
				<td><?php echo $site['frequency'] === 'hourly' ? esc_html__( 'Every hour', 'paperplane-mail-test' ) : esc_html__( 'Every day', 'paperplane-mail-test' ); ?></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Current status', 'paperplane-mail-test' ); ?></th>
				<td style="font-weight:bold;color:<?php echo esc_attr( $color ); ?>">
					<?php echo esc_html( $status_text ); ?>
					<?php if ( $status === 'error' && $site['last_message'] !== '' ) : ?>
						<br><span style="font-weight:normal"><?php echo esc_html( $site['last_message'] ); ?></span>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Last check', 'paperplane-mail-test' ); ?></th>
				<td>
					<p style="margin-top:0"><?php echo $site['last_check'] ? esc_html( wp_date( 'Y/m/d H:i', $site['last_check'] ) ) : '—'; ?></p>
					<form method="post">
						<?php wp_nonce_field( 'pp_mm_check' ); ?>
						<input type="hidden" name="pp_mm_action" value="check_now">
						<input type="hidden" name="pp_mm_site_id" value="<?php echo (int) $site_id; ?>">
						<input type="hidden" name="pp_mm_return" value="history">
						<button type="submit" class="button button-secondary" aria-label="<?php echo esc_attr( __( 'Check now', 'paperplane-mail-test' ) . ': ' . $name ); ?>"><?php esc_html_e( 'Check now', 'paperplane-mail-test' ); ?></button>
					</form>
					<p class="description"><?php esc_html_e( 'The test email goes to the alert recipients.', 'paperplane-mail-test' ); ?></p>
				</td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Last 30 days', 'paperplane-mail-test' ); ?></h2>
		<?php if ( $history['total'] ) : ?>
			<p>
			<?php
			echo esc_html(
				sprintf(
				/* translators: 1: checks, 2: KO checks, 3: percentage */
					__( '%1$d checks, %2$d KO — %3$s%% successful', 'paperplane-mail-test' ),
					$history['total'],
					$history['ko'],
					number_format_i18n( $avail, 1 )
				)
			);
			?>
			</p>
		<?php else : ?>
			<p><?php esc_html_e( 'No checks in the last 30 days.', 'paperplane-mail-test' ); ?></p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Recent checks', 'paperplane-mail-test' ); ?></h2>
		<?php if ( $history['items'] ) : ?>
		<table class="widefat striped" style="max-width:1000px">
			<caption class="screen-reader-text"><?php esc_html_e( 'Recent checks', 'paperplane-mail-test' ); ?></caption>
			<thead><tr>
				<th scope="col"><?php esc_html_e( 'Date', 'paperplane-mail-test' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'paperplane-mail-test' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Type', 'paperplane-mail-test' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Cause', 'paperplane-mail-test' ); ?></th>
			</tr></thead>
			<tbody>
			<?php foreach ( $history['items'] as $row ) : ?>
				<tr>
					<td><?php echo esc_html( wp_date( 'Y/m/d H:i', (int) $row['checked_at'] ) ); ?></td>
					<td style="font-weight:bold;color:<?php echo $row['status'] === 'ok' ? '#007017' : '#b32d2e'; ?>"><?php echo $row['status'] === 'ok' ? '✔ OK' : '✖ KO'; ?></td>
					<td><?php echo $row['source'] === 'manual' ? esc_html__( 'Manual', 'paperplane-mail-test' ) : esc_html__( 'Automatic', 'paperplane-mail-test' ); ?></td>
					<td>
						<?php echo esc_html( $row['message'] ); ?>
						<?php
						if ( $row['detail'] !== '' ) :
							?>
							<br><span style="font-size:.85em;color:#646970"><?php echo esc_html( $row['detail'] ); ?></span><?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<p class="description"><?php echo esc_html( sprintf( /* translators: %d: number of days */ __( 'The history is kept for %d days.', 'paperplane-mail-test' ), PP_MM_HISTORY_DAYS ) ); ?></p>
		<?php else : ?>
			<p><?php esc_html_e( 'No checks recorded yet.', 'paperplane-mail-test' ); ?></p>
		<?php endif; ?>
	</div>
	<?php
}

// ─── Pagina: Impostazioni ─────────────────────────────────────────────────────

/** Esito dell'ultimo invio su un canale e pulsante "Invia messaggio di prova". */
function pp_mm_render_channel_status( string $channel, bool $configured ): void {
	if ( ! $configured ) {
		return;
	}
	$status = ( (array) get_option( PP_MM_OPTION_CHANNEL_STATUS, array() ) )[ $channel ] ?? null;
	echo '<p>';
	if ( is_array( $status ) && ! empty( $status['time'] ) ) {
		$when = wp_date( 'Y/m/d H:i', (int) $status['time'] );
		if ( ( $status['error'] ?? '' ) === '' ) {
			/* translators: %s: date and time */
			echo '<span style="color:#00a32a">' . esc_html( sprintf( __( 'Last message delivered on %s.', 'paperplane-mail-test' ), $when ) ) . '</span> ';
		} else {
			/* translators: 1: date and time, 2: error */
			echo '<span style="color:#b32d2e">' . esc_html( sprintf( __( 'Last message failed on %1$s: %2$s', 'paperplane-mail-test' ), $when, $status['error'] ) ) . '</span> ';
		}
	}
	echo '<button type="submit" class="button" form="pp_mm_channel_test_form" name="pp_mm_channel" value="' . esc_attr( $channel ) . '">'
		. esc_html__( 'Send a test message', 'paperplane-mail-test' ) . '</button>';
	echo '</p>';
}

/** Avviso dopo un messaggio di prova. */
function pp_mm_render_channel_test_notice( string $channel ): void {
	$names  = array(
		'telegram' => 'Telegram',
		'slack'    => 'Slack',
	);
	$status = ( (array) get_option( PP_MM_OPTION_CHANNEL_STATUS, array() ) )[ $channel ] ?? null;
	if ( ! isset( $names[ $channel ] ) || ! is_array( $status ) ) {
		return;
	}
	if ( ( $status['error'] ?? '' ) === '' ) {
		/* translators: %s: Telegram or Slack */
		echo '<div class="notice notice-success inline is-dismissible"><p>' . esc_html( sprintf( __( 'Test message sent to %s.', 'paperplane-mail-test' ), $names[ $channel ] ) ) . '</p></div>';
	} else {
		/* translators: 1: Telegram or Slack, 2: error */
		echo '<div class="notice notice-error inline is-dismissible"><p>' . esc_html( sprintf( __( 'The test message to %1$s was not delivered: %2$s', 'paperplane-mail-test' ), $names[ $channel ], $status['error'] ) ) . '</p></div>';
	}
}

/** Avviso nelle pagine del plugin quando il sito centrale non riesce a inviare email. */
function pp_mm_render_own_mail_notice(): void {
	$ko = get_option( PP_MM_OPTION_OWN_MAIL_KO, array() );
	if ( ! is_array( $ko ) || empty( $ko['since'] ) ) {
		return;
	}
	$since = (int) $ko['since'];
	$text  = sprintf(
		/* translators: 1: date and time, 2: time elapsed (e.g. "2 hours") */
		__( 'This site cannot send emails since %1$s (%2$s): alerts do not reach the alert recipients. Check its mail/SMTP configuration.', 'paperplane-mail-test' ),
		wp_date( 'Y/m/d H:i', $since ),
		human_time_diff( $since, time() )
	);
	if ( ! empty( $ko['error'] ) ) {
		$text .= ' ' . __( 'Error', 'paperplane-mail-test' ) . ': ' . $ko['error'];
	}
	$text .= ' ' . ( pp_mm_configured_channels()
		? __( 'Alerts are sent to Telegram/Slack in the meantime.', 'paperplane-mail-test' )
		: __( 'Configure Telegram or Slack in the settings to receive alerts in the meantime.', 'paperplane-mail-test' ) );
	echo '<div class="notice notice-error"><p>' . esc_html( $text ) . '</p></div>';
}

/** Parametri dell'URL con l'esito dell'ultima operazione nella pagina Impostazioni: valgono una sola volta. */
function pp_mm_settings_notice_args(): array {
	return array( 'pp_mm_import_error', 'pp_mm_export_error', 'pp_mm_channel_tested' );
}

// WordPress li toglie dalla barra degli indirizzi dopo il caricamento: ricaricando la pagina l'avviso non torna.
add_filter( 'removable_query_args', fn( $args ) => array_merge( (array) $args, pp_mm_settings_notice_args() ) );

/**
 * Esito da mostrare nella pagina Impostazioni, '' se non c'è. Dopo un salvataggio options.php torna
 * all'URL di partenza, che può contenere ancora l'esito di un'operazione precedente: in quel caso va ignorato.
 */
function pp_mm_settings_notice_arg( string $name ): string {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- sola lettura, sceglie quale avviso mostrare.
	if ( isset( $_GET['settings-updated'] ) || ! isset( $_GET[ $name ] ) ) {
		return '';
	}
	return sanitize_key( wp_unslash( $_GET[ $name ] ) );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
}

function pp_mm_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have sufficient permissions to access this page.', 'paperplane-mail-test' ) );
	}

	$notify         = get_option( PP_MM_OPTION_NOTIFY, '' );
	$silent_test    = get_option( PP_MM_OPTION_SILENT_TEST, '' );
	$client_reply   = pp_mm_client_reply_to();
	$weekly_enabled = (int) get_option( PP_MM_OPTION_WEEKLY_ENABLED, 0 );
	$weekly_day     = (int) get_option( PP_MM_OPTION_WEEKLY_DAY, 1 );
	$weekly_hour    = (int) get_option( PP_MM_OPTION_WEEKLY_HOUR, 8 );
	$has_tg_token   = (string) get_option( PP_MM_OPTION_TELEGRAM_TOKEN, '' ) !== '';
	$tg_chat        = (string) get_option( PP_MM_OPTION_TELEGRAM_CHAT, '' );
	$has_slack      = (string) get_option( PP_MM_OPTION_SLACK_WEBHOOK, '' ) !== '';
	$channels       = pp_mm_configured_channels();
	$tested         = pp_mm_settings_notice_arg( 'pp_mm_channel_tested' );

	$import_errors    = array(
		'upload'     => __( 'Upload error. Please try again.', 'paperplane-mail-test' ),
		'size'       => __( 'File too large. Maximum size is 256 KB.', 'paperplane-mail-test' ),
		'type'       => __( 'Invalid file type. Please upload a .json file.', 'paperplane-mail-test' ),
		'format'     => __( 'Invalid file format. The file does not appear to be a valid PaperPlane Mail Monitor export.', 'paperplane-mail-test' ),
		'empty'      => __( 'No valid sites found in the file.', 'paperplane-mail-test' ),
		'nopassword' => __( 'This export is password-protected: enter its password to import it.', 'paperplane-mail-test' ),
		'password'   => __( 'Wrong password, or the file has been modified. No sites were imported.', 'paperplane-mail-test' ),
	);
	$import_error_key = pp_mm_settings_notice_arg( 'pp_mm_import_error' );
	$export_errors    = array(
		'short'    => sprintf( /* translators: %d: minimum password length */ __( 'The export password must be at least %d characters long.', 'paperplane-mail-test' ), PP_MM_EXPORT_MIN_PASSWORD ),
		'mismatch' => __( 'The two passwords do not match.', 'paperplane-mail-test' ),
	);
	$export_error_key = pp_mm_settings_notice_arg( 'pp_mm_export_error' );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Mail Monitor — Settings', 'paperplane-mail-test' ); ?></h1>
		<hr class="wp-header-end">
		<?php settings_errors(); ?>
		<?php pp_mm_render_own_mail_notice(); ?>

		<?php if ( $import_error_key && isset( $import_errors[ $import_error_key ] ) ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $import_errors[ $import_error_key ] ); ?></p></div>
		<?php endif; ?>
		<?php if ( $export_error_key && isset( $export_errors[ $export_error_key ] ) ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php echo esc_html( $export_errors[ $export_error_key ] ); ?></p></div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'KO notification email', 'paperplane-mail-test' ); ?></h2>
		<form method="post" action="options.php">
			<?php settings_fields( 'pp_mm_settings' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="pp_mm_notify"><?php esc_html_e( 'Alert recipient', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="text" id="pp_mm_notify"
							name="<?php echo esc_attr( PP_MM_OPTION_NOTIFY ); ?>"
							value="<?php echo esc_attr( $notify ); ?>"
							class="regular-text"
							placeholder="uno@esempio.it, due@esempio.it">
						<p class="description"><?php esc_html_e( 'Multiple addresses separated by comma.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_silent_test"><?php esc_html_e( 'Silent test address', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="email" id="pp_mm_silent_test"
							name="<?php echo esc_attr( PP_MM_OPTION_SILENT_TEST ); ?>"
							value="<?php echo esc_attr( $silent_test ); ?>"
							class="regular-text"
							placeholder="paperplane-mail-test@example.com">
						<p class="description"><?php esc_html_e( 'Optional. Address that receives automatic cron test emails. If empty, each monitored site sends the test to its own admin email (Settings → General). A dedicated mailbox with a delete-all rule is recommended to avoid inbox noise.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Client notifications', 'paperplane-mail-test' ); ?></h2>
			<p><?php esc_html_e( 'For each site you can enter the client addresses (Edit): the client receives an email, in the language chosen for the site, when the site cannot send emails or is not reachable, and another one when the problem is solved. Problems of the monitoring itself (secret key, REST API blocked, child plugin) are sent only to the alert recipients above.', 'paperplane-mail-test' ); ?></p>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="pp_mm_client_reply_to"><?php esc_html_e( 'Reply-To address', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="email" id="pp_mm_client_reply_to"
							name="<?php echo esc_attr( PP_MM_OPTION_CLIENT_REPLY_TO ); ?>"
							value="<?php echo esc_attr( $client_reply ); ?>"
							class="regular-text"
							aria-describedby="pp_mm_client_reply_to_desc"
							placeholder="assistenza@esempio.it">
						<p class="description" id="pp_mm_client_reply_to_desc"><?php esc_html_e( 'Required to send emails to clients: their replies go to this address. While it is empty, no email is sent to clients.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
			</table>

			<h2><?php esc_html_e( 'Weekly report', 'paperplane-mail-test' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th><?php esc_html_e( 'Enable', 'paperplane-mail-test' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( PP_MM_OPTION_WEEKLY_ENABLED ); ?>" value="1" <?php checked( $weekly_enabled, 1 ); ?>>
							<?php esc_html_e( 'Send a weekly summary email to alert recipients', 'paperplane-mail-test' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_weekly_day"><?php esc_html_e( 'Day of the week', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<select id="pp_mm_weekly_day" name="<?php echo esc_attr( PP_MM_OPTION_WEEKLY_DAY ); ?>">
							<?php
							$days = array(
								1 => __( 'Monday', 'paperplane-mail-test' ),
								2 => __( 'Tuesday', 'paperplane-mail-test' ),
								3 => __( 'Wednesday', 'paperplane-mail-test' ),
								4 => __( 'Thursday', 'paperplane-mail-test' ),
								5 => __( 'Friday', 'paperplane-mail-test' ),
								6 => __( 'Saturday', 'paperplane-mail-test' ),
								7 => __( 'Sunday', 'paperplane-mail-test' ),
							);
							foreach ( $days as $num => $name ) :
								?>
								<option value="<?php echo (int) $num; ?>" <?php selected( $weekly_day, $num ); ?>><?php echo esc_html( $name ); ?></option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_weekly_hour"><?php esc_html_e( 'Time', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<select id="pp_mm_weekly_hour" name="<?php echo esc_attr( PP_MM_OPTION_WEEKLY_HOUR ); ?>">
							<?php for ( $h = 0; $h <= 23; $h++ ) : ?>
								<option value="<?php echo (int) $h; ?>" <?php selected( $weekly_hour, $h ); ?>><?php echo esc_html( sprintf( '%02d:00', $h ) ); ?></option>
							<?php endfor; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Based on the timezone set in Settings → General.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
			</table>

			<h2 id="pp-mm-channels"><?php esc_html_e( 'Telegram and Slack alerts', 'paperplane-mail-test' ); ?></h2>
			<p><?php esc_html_e( 'Optional. If this site cannot send its own emails, the alerts and recoveries of the monitored sites are sent to Telegram and/or Slack, with a message when the problem starts and one when it is solved. Once a day this site also tests its own emails, sending one to the silent test address.', 'paperplane-mail-test' ); ?></p>
			<?php if ( $tested !== '' ) : ?>
				<?php pp_mm_render_channel_test_notice( $tested ); ?>
			<?php endif; ?>
			<?php if ( $channels && (string) get_option( PP_MM_OPTION_SILENT_TEST, '' ) === '' ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'The daily self-test is off until you enter the silent test address above: a broken mail configuration would be noticed only when an alert has to be sent.', 'paperplane-mail-test' ); ?></p></div>
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="pp_mm_telegram_token"><?php esc_html_e( 'Telegram bot token', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="password" id="pp_mm_telegram_token"
							name="<?php echo esc_attr( PP_MM_OPTION_TELEGRAM_TOKEN ); ?>"
							value="" class="regular-text" autocomplete="off"
							aria-describedby="pp_mm_telegram_token_desc"
							placeholder="<?php echo $has_tg_token ? esc_attr__( 'Saved — leave empty to keep it', 'paperplane-mail-test' ) : '123456789:AA…'; ?>">
						<?php if ( $has_tg_token ) : ?>
							<label style="margin-left:8px"><input type="checkbox" name="pp_mm_telegram_token_remove" value="1"> <?php esc_html_e( 'Remove', 'paperplane-mail-test' ); ?></label>
						<?php endif; ?>
						<p class="description" id="pp_mm_telegram_token_desc"><?php esc_html_e( 'Create a bot with @BotFather on Telegram and paste the token here. It is stored encrypted and never shown again.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_telegram_chat"><?php esc_html_e( 'Telegram chat ID', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="text" id="pp_mm_telegram_chat"
							name="<?php echo esc_attr( PP_MM_OPTION_TELEGRAM_CHAT ); ?>"
							value="<?php echo esc_attr( $tg_chat ); ?>"
							class="regular-text" aria-describedby="pp_mm_telegram_chat_desc"
							placeholder="-1001234567890">
						<p class="description" id="pp_mm_telegram_chat_desc"><?php esc_html_e( 'Numeric ID of the chat or group (groups start with a minus sign), or @channelname for a public channel. Add the bot to the group, or send it a message, before testing.', 'paperplane-mail-test' ); ?></p>
						<?php pp_mm_render_channel_status( 'telegram', isset( $channels['telegram'] ) ); ?>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_slack_webhook"><?php esc_html_e( 'Slack webhook URL', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="password" id="pp_mm_slack_webhook"
							name="<?php echo esc_attr( PP_MM_OPTION_SLACK_WEBHOOK ); ?>"
							value="" class="regular-text" autocomplete="off"
							aria-describedby="pp_mm_slack_webhook_desc"
							placeholder="<?php echo $has_slack ? esc_attr__( 'Saved — leave empty to keep it', 'paperplane-mail-test' ) : 'https://hooks.slack.com/services/…'; ?>">
						<?php if ( $has_slack ) : ?>
							<label style="margin-left:8px"><input type="checkbox" name="pp_mm_slack_webhook_remove" value="1"> <?php esc_html_e( 'Remove', 'paperplane-mail-test' ); ?></label>
						<?php endif; ?>
						<p class="description" id="pp_mm_slack_webhook_desc"><?php esc_html_e( 'An Incoming Webhook of a Slack app, linked to the channel that should receive the alerts. It is stored encrypted and never shown again.', 'paperplane-mail-test' ); ?></p>
						<?php pp_mm_render_channel_status( 'slack', isset( $channels['slack'] ) ); ?>
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save', 'paperplane-mail-test' ) ); ?>
		</form>
		<?php // Modulo dei pulsanti "Invia messaggio di prova" (attributo form): fuori dal modulo delle impostazioni. ?>
		<form method="post" id="pp_mm_channel_test_form">
			<?php wp_nonce_field( 'pp_mm_channel_test' ); ?>
			<input type="hidden" name="pp_mm_action" value="test_channel">
		</form>

		<hr>
		<h2><?php esc_html_e( 'Export / Import', 'paperplane-mail-test' ); ?></h2>
		<p><?php esc_html_e( 'Use export and import to move the list of monitored sites to another installation.', 'paperplane-mail-test' ); ?></p>

		<h3><?php esc_html_e( 'Export', 'paperplane-mail-test' ); ?></h3>
		<p><?php esc_html_e( 'Downloads a JSON file with all monitored sites. Secret keys are never exported in clear.', 'paperplane-mail-test' ); ?></p>
		<form method="post">
			<?php wp_nonce_field( 'pp_mm_export' ); ?>
			<input type="hidden" name="pp_mm_action" value="export_sites">
			<table class="form-table" role="presentation">
				<tr>
					<th><?php esc_html_e( 'Secret keys', 'paperplane-mail-test' ); ?></th>
					<td>
						<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Secret keys', 'paperplane-mail-test' ); ?></legend>
						<label style="display:block;margin-bottom:6px">
							<input type="radio" name="pp_mm_export_mode" value="password" checked>
							<?php esc_html_e( 'Protect with a password (recommended)', 'paperplane-mail-test' ); ?>
						</label>
						<label>
							<input type="radio" name="pp_mm_export_mode" value="nokeys">
							<?php esc_html_e( 'Do not export the keys', 'paperplane-mail-test' ); ?>
						</label>
						</fieldset>
						<p class="description"><?php esc_html_e( 'Without keys, after importing you will have to enter the key of each site with Edit.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_export_password"><?php esc_html_e( 'Password', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="password" id="pp_mm_export_password" name="pp_mm_export_password" class="regular-text" autocomplete="new-password">
						<p class="description"><?php printf( /* translators: %d: minimum password length */ esc_html__( 'At least %d characters. It will be asked when importing: keep it separate from the file (for example in a password manager), it cannot be recovered.', 'paperplane-mail-test' ), (int) PP_MM_EXPORT_MIN_PASSWORD ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="pp_mm_export_password2"><?php esc_html_e( 'Confirm password', 'paperplane-mail-test' ); ?></label></th>
					<td><input type="password" id="pp_mm_export_password2" name="pp_mm_export_password2" class="regular-text" autocomplete="new-password"></td>
				</tr>
			</table>
			<?php submit_button( __( 'Download export file', 'paperplane-mail-test' ), 'secondary' ); ?>
		</form>

		<h3><?php esc_html_e( 'Import', 'paperplane-mail-test' ); ?></h3>
		<p><?php esc_html_e( 'Upload an export file generated by this plugin. The secret keys in the file must still be the ones active on the respective client sites.', 'paperplane-mail-test' ); ?></p>
		<form method="post" enctype="multipart/form-data">
			<?php wp_nonce_field( 'pp_mm_import' ); ?>
			<input type="hidden" name="pp_mm_action" value="import_sites">
			<table class="form-table" role="presentation">
				<tr>
					<th><label for="pp_mm_import_file"><?php esc_html_e( 'Export file (.json)', 'paperplane-mail-test' ); ?></label></th>
					<td><input type="file" id="pp_mm_import_file" name="pp_mm_import_file" accept=".json" required></td>
				</tr>
				<tr>
					<th><label for="pp_mm_import_password"><?php esc_html_e( 'Export password', 'paperplane-mail-test' ); ?></label></th>
					<td>
						<input type="password" id="pp_mm_import_password" name="pp_mm_import_password" class="regular-text" autocomplete="off">
						<p class="description"><?php esc_html_e( 'Only for password-protected exports.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><?php esc_html_e( 'Import mode', 'paperplane-mail-test' ); ?></th>
					<td>
						<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Import mode', 'paperplane-mail-test' ); ?></legend>
						<label style="display:block;margin-bottom:6px">
							<input type="radio" name="pp_mm_import_mode" value="replace" checked>
							<?php esc_html_e( 'Replace all existing sites', 'paperplane-mail-test' ); ?>
						</label>
						<label>
							<input type="radio" name="pp_mm_import_mode" value="merge">
							<?php esc_html_e( 'Add to existing sites', 'paperplane-mail-test' ); ?>
						</label>
						</fieldset>
						<p class="description" style="color:#b32d2e"><?php esc_html_e( '"Replace" will permanently delete all currently monitored sites.', 'paperplane-mail-test' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Import', 'paperplane-mail-test' ), 'secondary' ); ?>
		</form>
	</div>
	<?php
}
