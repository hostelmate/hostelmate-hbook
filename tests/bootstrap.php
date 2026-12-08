<?php
/**
 * Unit-test bootstrap: tiny in-memory stand-ins for the WordPress functions the
 * core classes call, so tests can see exactly what the code sends and stores.
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOSTELMATE_HBOOK_FILE', dirname( __DIR__ ) . '/hostelmate-hbook.php' );
define( 'DB_NAME', 'test' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'AUTH_KEY', str_repeat( 'a1B2', 16 ) );
define( 'SECURE_AUTH_KEY', str_repeat( 'c3D4', 16 ) );

if ( ! extension_loaded( 'sodium' ) ) {
	require dirname( __DIR__ ) . '/tools/vendor/sodium/autoload.php';
}
require dirname( __DIR__ ) . '/src/autoload.php';
require __DIR__ . '/Unit/TestCase.php';

/** Everything the stand-ins record, reset before each test. */
final class WpStub {
	/** @var array<string, mixed> */
	public static array $options = array();
	/** @var array<string, string> */
	public static array $salts = array();
	/** @var list<array{url: string, args: array<string, mixed>}> */
	public static array $requests = array();
	/** @var mixed Next answer from wp_remote_request (array or WP_Error). */
	public static $next_response = null;
	/** @var list<mixed> Answers to give in order (used before $next_response). */
	public static array $queue = array();
	/** @var list<array{to: string, subject: string, body: string}> */
	public static array $mails = array();
	/** wp_doing_cron() answer. */
	public static bool $cron = false;
	/** The site's time zone (wp_timezone()). */
	public static string $zone = 'UTC';
	/** current_user_can() answer. */
	public static bool $can = true;
	/** @var list<mixed> What deactivate_plugins() was given. */
	public static array $deactivated = array();
	/** @var array<string, array<string, string>> get_plugins() answer: plugin file → header data. */
	public static array $plugins = array();

	public static function reset(): void {
		self::$options       = array( 'admin_email' => 'owner@example.com' );
		self::$salts         = array(
			'auth'        => 'salt-auth-1',
			'secure_auth' => 'salt-secure-1',
		);
		self::$requests      = array();
		self::$next_response = null;
		self::$queue         = array();
		self::$mails         = array();
		self::$cron          = false;
		self::$zone          = 'UTC';
		self::$can           = true;
		self::$deactivated   = array();
		self::$plugins       = array();
		$GLOBALS['wpdb']     = new FakeWpdb();
	}
}

/**
 * Records inserts; can be told to fail. Also a tiny server for Db::install(): which tables and
 * columns exist, and what dbDelta() may do (a database user without CREATE or ALTER).
 */
final class FakeWpdb {
	public string $prefix = 'wp_';
	public bool $fail     = false;
	/** @var list<array{table: string, row: array<string, mixed>}> */
	public array $inserted = array();
	/** @var array<string, list<string>> Table, as the server names it → its columns. */
	public array $tables = array();
	public bool $can_create = true;
	public bool $can_alter  = true;
	/** The server keeps table names in lower case and compares them without case (Windows, macOS). */
	public bool $lower_names = false;
	/** wpdb's own flag: true when WP_DEBUG and WP_DEBUG_DISPLAY are on. */
	public bool $show_errors = false;
	/** @var list<string> What each dbDelta() call was given. */
	public array $delta_runs = array();

	/**
	 * @param array<string, mixed> $row
	 * @param list<string>         $formats
	 */
	public function insert( string $table, array $row, array $formats = array() ) {
		if ( $this->fail ) {
			return false;
		}
		$this->inserted[] = array(
			'table' => $table,
			'row'   => $row,
		);
		return 1;
	}

	public function hide_errors(): bool {
		$shown             = $this->show_errors;
		$this->show_errors = false;
		return $shown;
	}

	public function show_errors( bool $show = true ): bool {
		$shown             = $this->show_errors;
		$this->show_errors = $show;
		return $shown;
	}

	public function get_charset_collate(): string {
		return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci';
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/** %s → quoted, %i → backticked, in order. */
	public function prepare( string $query, ...$args ): string {
		foreach ( $args as $arg ) {
			$query = (string) preg_replace_callback( '/%[si]/', static fn( array $m ): string => '%i' === $m[0] ? '`' . $arg . '`' : "'" . $arg . "'", $query, 1 );
		}
		return $query;
	}

	/** Answers SHOW TABLES LIKE, as MySQL does. */
	public function get_var( string $query ) {
		if ( 1 !== preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $query, $m ) ) {
			throw new LogicException( 'Unexpected query: ' . $query );
		}
		$name = stripslashes( $m[1] );
		foreach ( array_keys( $this->tables ) as $table ) {
			if ( $this->lower_names ? 0 === strcasecmp( $table, $name ) : $table === $name ) {
				return $table;
			}
		}
		return null;
	}

	/** Answers SHOW COLUMNS FROM (the Field column). */
	public function get_col( string $query ): array {
		if ( 1 !== preg_match( '/^SHOW COLUMNS FROM `(.+)`$/', $query, $m ) ) {
			throw new LogicException( 'Unexpected query: ' . $query );
		}
		return $this->tables[ $m[1] ] ?? array();
	}

	/**
	 * What dbDelta() does with CREATE TABLE statements: creates a missing table, adds missing
	 * columns. A refused statement prints like wpdb::print_error() when errors are shown.
	 */
	public function delta( string $queries ): void {
		$this->delta_runs[] = $queries;
		foreach ( preg_split( '/;\s*/', trim( $queries ), -1, PREG_SPLIT_NO_EMPTY ) as $create ) {
			$lines   = array_map( 'trim', explode( "\n", $create ) );
			$name    = explode( ' ', $lines[0] )[2];
			$columns = array();
			foreach ( array_slice( $lines, 1 ) as $line ) {
				$word = explode( ' ', $line )[0];
				if ( ! in_array( $word, array( 'PRIMARY', 'UNIQUE', 'KEY', ')' ), true ) ) {
					$columns[] = $word;
				}
			}
			$stored = $this->lower_names ? strtolower( $name ) : $name;
			if ( ! isset( $this->tables[ $stored ] ) ) {
				if ( $this->can_create ) {
					$this->tables[ $stored ] = $columns;
				} else {
					$this->error( 'CREATE command denied to user for table ' . $name );
				}
				continue;
			}
			foreach ( array_diff( $columns, $this->tables[ $stored ] ) as $column ) {
				if ( $this->can_alter ) {
					$this->tables[ $stored ][] = $column;
				} else {
					$this->error( 'ALTER command denied to user for table ' . $name );
				}
			}
		}
	}

	private function error( string $text ): void {
		if ( $this->show_errors ) {
			echo '<div id="error"><p class="wpdberror"><strong>WordPress database error:</strong> [' . $text . ']</p></div>';
		}
	}
}

/** wp_die() stand-in: stops the code under test the way wp_die() ends the request. */
final class WpDie extends RuntimeException {
	/** @param array<string, mixed> $args */
	public function __construct( string $message, public string $title = '', public array $args = array() ) {
		parent::__construct( $message );
	}
}

class WP_Error {
	public function __construct( public string $code = '', public string $message = '' ) {}
}

function __( string $text, string $domain = 'default' ): string {
	return $text;
}
function get_option( string $name, $fallback = false ) {
	return array_key_exists( $name, WpStub::$options ) ? WpStub::$options[ $name ] : $fallback;
}
function update_option( string $name, $value, $autoload = null ): bool {
	WpStub::$options[ $name ] = $value;
	return true;
}
function delete_option( string $name ): bool {
	unset( WpStub::$options[ $name ] );
	return true;
}
function wp_salt( string $scheme = 'auth' ): string {
	return WpStub::$salts[ $scheme ] ?? 'none';
}
function wp_json_encode( $data, int $flags = 0, int $depth = 512 ) {
	return json_encode( $data, $flags, $depth );
}
function is_wp_error( $thing ): bool {
	return $thing instanceof WP_Error;
}
function wp_remote_request( string $url, array $args = array() ) {
	WpStub::$requests[] = array(
		'url'  => $url,
		'args' => $args,
	);
	if ( array() !== WpStub::$queue ) {
		return array_shift( WpStub::$queue );
	}
	return WpStub::$next_response ?? array(
		'response' => array( 'code' => 200 ),
		'body'     => '{}',
	);
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['response']['code'] ?? '';
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'] ?? '';
}
function wp_timezone(): DateTimeZone {
	return new DateTimeZone( WpStub::$zone );
}
function wp_timezone_string(): string {
	return WpStub::$zone;
}
function get_bloginfo( string $show = '' ): string {
	return 'version' === $show ? '7.1.5' : 'Test Hostel';
}
function admin_url( string $path = '' ): string {
	return 'https://example.com/wp-admin/' . $path;
}
function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}
function wp_doing_cron(): bool {
	return WpStub::$cron;
}
function wp_mail( $to, string $subject, string $body ): bool {
	WpStub::$mails[] = array(
		'to'      => (string) $to,
		'subject' => $subject,
		'body'    => $body,
	);
	return true;
}
function remove_accents( string $text ): string {
	$t = iconv( 'UTF-8', 'ASCII//TRANSLIT//IGNORE', $text );
	return false === $t ? $text : $t;
}
function get_current_user_id(): int {
	return 1;
}
// WordPress 7.1.5's sanitize_email() (wp-includes/formatting.php), line for line, without its filter.
function sanitize_email( $email ) {
	if ( strlen( $email ) < 6 ) {
		return '';
	}
	if ( false === strpos( $email, '@', 1 ) ) {
		return '';
	}
	list( $local, $domain ) = explode( '@', $email, 2 );
	$local                  = preg_replace( '/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local );
	if ( '' === $local ) {
		return '';
	}
	$domain = preg_replace( '/\.{2,}/', '', $domain );
	if ( '' === $domain ) {
		return '';
	}
	$domain = trim( $domain, " \t\n\r\0\x0B." );
	if ( '' === $domain ) {
		return '';
	}
	$subs = explode( '.', $domain );
	if ( 2 > count( $subs ) ) {
		return '';
	}
	$new_subs = array();
	foreach ( $subs as $sub ) {
		$sub = trim( $sub, " \t\n\r\0\x0B-" );
		$sub = preg_replace( '/[^a-z0-9-]+/i', '', $sub );
		if ( '' !== $sub ) {
			$new_subs[] = $sub;
		}
	}
	if ( 2 > count( $new_subs ) ) {
		return '';
	}
	return $local . '@' . implode( '.', $new_subs );
}
function current_user_can( string $capability ): bool {
	return WpStub::$can;
}
function plugin_basename( string $file ): string {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function deactivate_plugins( $plugins ): void {
	WpStub::$deactivated[] = $plugins;
}
function wp_die( $message = '', $title = '', $args = array() ): void {
	throw new WpDie( (string) $message, (string) $title, (array) $args );
}
function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html__( string $text, string $domain = 'default' ): string {
	return esc_html( $text );
}
function esc_url( string $url ): string {
	return $url;
}
function _n( string $single, string $plural, int $number, string $domain = 'default' ): string {
	return 1 === $number ? $single : $plural;
}
function sanitize_key( string $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) );
}
function wp_unslash( $value ) {
	return is_string( $value ) ? stripslashes( $value ) : $value;
}
function add_query_arg( array $args, string $url ): string {
	return $url . '?' . http_build_query( $args );
}
function get_plugins(): array {
	return WpStub::$plugins;
}
