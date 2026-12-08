<?php

declare(strict_types=1);

namespace HostelMate\HBook\Tests\Unit;

use HostelMate\HBook\HBook\Schema;

/** Telling "HBook is not installed" from "HBook is switched off", for the message on the Overview. */
final class HBookPresenceTest extends TestCase {

	public function test_not_installed_when_no_plugin_is_called_hbook(): void {
		\WpStub::$plugins = array(
			'hostelmate-sync-for-hbook/hostelmate-hbook.php' => array( 'Name' => 'HostelMate Sync for HBook' ),
			'hbook-extras/hbook-extras.php'                  => array( 'Name' => 'HBook Extras' ),
		);
		$this->assertFalse( Schema::is_installed() );
	}

	public function test_installed_whatever_its_folder_is_called(): void {
		\WpStub::$plugins = array( 'hbook-2.2.1/hbook.php' => array( 'Name' => 'HBook' ) );
		$this->assertTrue( Schema::is_installed() );
	}

	public function test_no_plugins_at_all(): void {
		$this->assertFalse( Schema::is_installed() );
	}
}
