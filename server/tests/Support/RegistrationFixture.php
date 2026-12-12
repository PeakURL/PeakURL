<?php
/**
 * Local registration state for integration tests using real API credentials.
 *
 * @package PeakURL\Tests\Support
 */

declare(strict_types=1);

namespace PeakURL\Tests\Support;

use PeakURL\Api\SettingsApi;
use PeakURL\Utils\Date;

final class RegistrationFixture {

	private const OPTION = 'license_activation';

	private ?string $previous;

	public function __construct( private SettingsApi $settings ) {
		$this->previous = $settings->get_option( self::OPTION );
		$settings->update_option(
			self::OPTION,
			'{"activationId":"a34cc87d-3a49-4618-bc23-b50d439953e1","credential":"enc:v1:test"}',
			Date::now(),
			false
		);
	}

	public function restore(): void {
		if ( null === $this->previous ) {
			$this->settings->delete_option( self::OPTION );
			return;
		}

		$this->settings->update_option( self::OPTION, $this->previous, Date::now(), false );
	}
}
