<?php

declare(strict_types=1);

namespace HostelMate\HBook\Tests\Unit;

use HostelMate\HBook\Admin\Notices;
use HostelMate\HBook\Config;
use HostelMate\HBook\Core\Alerts;
use HostelMate\HBook\Core\Db;
use HostelMate\HBook\Core\Lifecycle;
use HostelMate\HBook\Core\State;
use HostelMate\HBook\Messages;

/** Creating the plugin's tables: checked after dbDelta(), refused at activation, tried again later. */
final class DbInstallTest extends TestCase {

	private const OWNED    = array( 'id', 'kind', 'hbook_id', 'note', 'created_at' );
	private const BOOKINGS = array( 'hbook_resa_id', 'hm_booking_id', 'hm_guest_id', 'sent_state', 'state', 'attempts', 'next_try_at', 'last_code', 'claim_token', 'claimed_until', 'updated_at', 'failing_since' );
	private const LOG      = array( 'id', 'at', 'level', 'code', 'resa_id', 'room_id', 'detail' );

	private function db(): \FakeWpdb {
		return $GLOBALS['wpdb'];
	}

	/** A site on table version 1: hostelmate_bookings without failing_since. */
	private function version_one_site(): void {
		$this->db()->tables = array(
			'wp_hostelmate_owned'    => self::OWNED,
			'wp_hostelmate_bookings' => array_values( array_diff( self::BOOKINGS, array( 'failing_since' ) ) ),
			'wp_hostelmate_log'      => self::LOG,
		);
		State::set( 'db_version', 1 );
	}

	public function test_install_creates_every_table_and_column_then_records_the_version(): void {
		$this->assertTrue( Db::install() );
		$this->assertSame(
			array(
				'wp_hostelmate_owned'    => self::OWNED,
				'wp_hostelmate_bookings' => self::BOOKINGS,
				'wp_hostelmate_log'      => self::LOG,
			),
			$this->db()->tables
		);
		$this->assertSame( Config::DB_VERSION, State::get( 'db_version' ) );
		$this->assertTrue( Db::ready() );
	}

	public function test_refused_create_records_no_version_and_prints_nothing(): void {
		$this->db()->can_create  = false;
		$this->db()->show_errors = true; // WP_DEBUG with WP_DEBUG_DISPLAY: wpdb would print the error.
		$this->expectOutputString( '' );
		$this->assertFalse( Db::install() );
		$this->assertNull( State::get( 'db_version' ) );
		$this->assertFalse( Db::ready() );
		$this->assertTrue( $this->db()->show_errors, 'error display is given back as it was' );
	}

	public function test_error_display_stays_off_when_it_was_off(): void {
		$this->assertTrue( Db::install() );
		$this->assertFalse( $this->db()->show_errors );
	}

	public function test_one_table_missing_is_enough_to_fail(): void {
		$this->db()->can_create = false;
		$this->db()->tables     = array(
			'wp_hostelmate_owned'    => self::OWNED,
			'wp_hostelmate_bookings' => self::BOOKINGS,
		);
		$this->assertFalse( Db::install() );
		$this->assertNull( State::get( 'db_version' ) );
	}

	public function test_refused_alter_keeps_the_old_version_until_the_column_is_added(): void {
		$this->version_one_site();
		$this->db()->can_alter = false;
		$this->assertFalse( Db::install() );
		$this->assertSame( 1, State::get( 'db_version' ) );
		$this->assertFalse( Db::ready() );

		$this->db()->can_alter = true;
		$this->assertTrue( Db::install() );
		$this->assertSame( self::BOOKINGS, $this->db()->tables['wp_hostelmate_bookings'] );
		$this->assertSame( Config::DB_VERSION, State::get( 'db_version' ) );
	}

	public function test_table_names_kept_in_lower_case_still_count(): void {
		$this->db()->prefix      = 'WP_';
		$this->db()->lower_names = true;
		$this->assertTrue( Db::install() );
		$this->assertSame( array( 'wp_hostelmate_owned', 'wp_hostelmate_bookings', 'wp_hostelmate_log' ), array_keys( $this->db()->tables ) );
		$this->assertTrue( Db::ready() );
	}

	public function test_another_prefix_tables_are_not_taken_for_ours(): void {
		$this->db()->can_create = false;
		$this->db()->tables     = array(
			'wp_hostelmate_owned'    => self::OWNED,
			'wp_hostelmate_bookings' => self::BOOKINGS,
			'wp_hostelmate_log'      => self::LOG,
		);
		$this->db()->prefix     = 'wp2_';
		$this->assertFalse( Db::install() );
	}

	public function test_failed_install_is_tried_again_after_the_wait_and_logged_once_it_works(): void {
		$this->db()->can_create = false;
		Db::maybe_upgrade();
		$this->assertCount( 1, $this->db()->delta_runs );
		$this->assertSame( array(), $this->db()->inserted, 'a failed try logs nothing' );

		Db::maybe_upgrade(); // Within the wait: the database isn't asked again.
		State::set( 'db_install_tried_at', time() - Config::DB_RETRY_EVERY + 5 );
		Db::maybe_upgrade();
		$this->assertCount( 1, $this->db()->delta_runs );

		State::set( 'db_install_tried_at', time() - Config::DB_RETRY_EVERY );
		$this->db()->can_create = true;
		Db::maybe_upgrade();
		$this->assertCount( 2, $this->db()->delta_runs );
		$this->assertTrue( Db::ready() );
		$this->assertCount( 1, $this->db()->inserted );
		$this->assertSame( Messages::DB_UPGRADED, $this->db()->inserted[0]['row']['code'] );

		State::set( 'db_install_tried_at', 0 );
		Db::maybe_upgrade(); // Ready: nothing more to do.
		$this->assertCount( 2, $this->db()->delta_runs );
	}

	public function test_upgrade_runs_at_once_after_an_update_that_raised_the_version(): void {
		$this->version_one_site();
		Db::maybe_upgrade();
		$this->assertCount( 1, $this->db()->delta_runs );
		$this->assertTrue( Db::ready() );
	}

	public function test_a_try_time_ahead_of_the_clock_does_not_stop_the_retries(): void {
		State::set( 'db_install_tried_at', time() + DAY_IN_SECONDS );
		Db::maybe_upgrade();
		$this->assertCount( 1, $this->db()->delta_runs );
	}

	public function test_activation_creates_the_tables(): void {
		$this->expectOutputString( '' );
		Lifecycle::activate();
		$this->assertTrue( Db::ready() );
		$this->assertSame( array(), \WpStub::$deactivated );
	}

	public function test_activation_is_refused_with_the_reason_when_tables_cannot_be_made(): void {
		$this->db()->can_create  = false;
		$this->db()->show_errors = true;
		$this->expectOutputString( '' );
		try {
			Lifecycle::activate();
			$this->fail( 'activation must stop' );
		} catch ( \WpDie $e ) {
			$this->assertSame( esc_html( Messages::text( Messages::DB_TABLES_MISSING ) ), $e->getMessage() );
			$this->assertSame( array( 'back_link' => true ), $e->args );
		}
		$this->assertSame( array( plugin_basename( HOSTELMATE_HBOOK_FILE ) ), \WpStub::$deactivated );
		$this->assertFalse( Db::ready() );
	}

	public function test_activation_refused_for_requirements_never_touches_the_database(): void {
		try {
			Lifecycle::activate( true ); // Network-wide.
			$this->fail( 'activation must stop' );
		} catch ( \WpDie $e ) {
			$this->assertSame( esc_html( Messages::text( Messages::REQ_MULTISITE ) ), $e->getMessage() );
		}
		$this->assertSame( array(), $this->db()->delta_runs );
	}

	public function test_admins_see_the_table_problem_on_every_admin_page_until_it_is_fixed(): void {
		$this->expectOutputString( '<div class="notice notice-error"><p>' . esc_html( Messages::text( Messages::DB_TABLES_MISSING ) ) . '</p></div>' );
		Notices::render();
	}

	public function test_others_never_see_it(): void {
		\WpStub::$can = false;
		$this->expectOutputString( '' );
		Notices::render();
	}

	public function test_no_table_notice_once_ready_and_red_alerts_still_show(): void {
		$this->assertTrue( Db::install() );
		ob_start();
		Notices::render();
		$this->assertSame( '', ob_get_clean() );

		Alerts::open( Messages::GUARD_CAUGHT, Config::ALERT_LEVEL_RED, 'x' );
		ob_start();
		Notices::render();
		$out = (string) ob_get_clean();
		$this->assertStringContainsString( 'HostelMate Sync: 1 problem needs you.', $out );
		$this->assertStringNotContainsString( 'database tables', $out );
	}
}
