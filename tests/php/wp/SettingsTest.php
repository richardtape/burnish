<?php
use PHPUnit\Framework\TestCase;

/** The one stored option, and finding pngquant. */
final class SettingsTest extends TestCase {

	protected function tearDown(): void {
		delete_option( 'burnish_settings' );
	}

	public function test_defaults_when_nothing_is_stored(): void {
		delete_option( 'burnish_settings' );
		$this->assertSame(
			array(
				'enabled'       => true,
				'photo_quality' => 80,
				'png_quality'   => 95,
				'max_size'      => 2560,
				'webp'          => false,
				'keep_original' => false,
			),
			burnish_default_settings()
		);
		$this->assertSame( burnish_default_settings(), burnish_settings() );
	}

	public function test_a_stored_option_missing_a_key_gets_its_default(): void {
		update_option( 'burnish_settings', array( 'photo_quality' => 70 ) );
		$this->assertSame( array_merge( burnish_default_settings(), array( 'photo_quality' => 70 ) ), burnish_settings() );
	}

	public function test_sanitize_holds_values_to_their_ranges(): void {
		$got = burnish_sanitize_settings(
			array(
				'photo_quality' => '0',
				'png_quality'   => 400,
				'max_size'      => -5,
				'webp'          => '1',
			)
		);
		$this->assertSame( 1, $got['photo_quality'] );
		$this->assertSame( 100, $got['png_quality'] );
		$this->assertSame( 0, $got['max_size'] );
		$this->assertTrue( $got['webp'] );
		$this->assertFalse( $got['enabled'] ); // An unticked box is not sent.
		$this->assertSame( 10000, burnish_sanitize_settings( array( 'max_size' => 99999 ) )['max_size'] );
	}

	public function test_sanitize_survives_rubbish(): void {
		$this->assertSame( burnish_default_settings(), burnish_sanitize_settings( 'nonsense' ) );
		$this->assertSame( 80, burnish_sanitize_settings( array( 'photo_quality' => 'abc' ) )['photo_quality'] );
		$this->assertSame( 95, burnish_sanitize_settings( array( 'png_quality' => array( 1 ) ) )['png_quality'] );
	}

	public function test_pngquant_is_found(): void {
		$this->assertSame( '/usr/bin/pngquant', burnish_pngquant_path() );
	}

	public function test_the_section_is_on_the_media_page(): void {
		wp_set_current_user( 1 );
		burnish_register_settings();
		ob_start();
		do_settings_sections( 'media' );
		$html = ob_get_clean();
		foreach ( array( 'enabled', 'photo_quality', 'png_quality', 'max_size', 'webp', 'keep_original' ) as $key ) {
			$this->assertStringContainsString( 'name="burnish_settings[' . $key . ']"', $html );
		}
	}
}
