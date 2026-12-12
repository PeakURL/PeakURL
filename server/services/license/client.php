<?php
/**
 * PeakURL.org installation licensing API.
 *
 * @package PeakURL\Services\License
 */

declare(strict_types=1);

namespace PeakURL\Services\License;

use PeakURL\Core\Errors\ApiException;

if ( ! defined( 'ABSPATH' ) ) {
	exit( 'Direct access forbidden.' );
}

class Client {

	private const URL = 'https://api.peakurl.org/v1/license/';

	/** Send installation proof only to the official HTTPS endpoint. */
	public function post( string $path, #[\SensitiveParameter] string $credential, #[\SensitiveParameter] array $payload ): array {
		$curl = curl_init( self::URL . $path );
		if ( false === $curl ) {
			throw self::unavailable();
		}

		curl_setopt_array(
			$curl,
			array(
				CURLOPT_POST           => true,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_CONNECTTIMEOUT => 5,
				CURLOPT_TIMEOUT        => 15,
				CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json', 'Accept: application/json', 'Authorization: Bearer ' . $credential ),
				CURLOPT_POSTFIELDS     => json_encode( (object) $payload, JSON_THROW_ON_ERROR ),
			)
		);
		$body   = curl_exec( $curl );
		$status = (int) curl_getinfo( $curl, CURLINFO_RESPONSE_CODE );
		if ( false === $body ) {
			throw self::unavailable();
		}
		if ( 429 === $status ) {
			$seconds = (int) curl_getinfo( $curl, CURLINFO_RETRY_AFTER );
			throw self::rate_limited( $seconds > 0 ? $seconds : 60 );
		}
		if ( str_ends_with( $path, '/deactivate' ) && $status >= 200 && $status < 300 ) {
			if ( 204 !== $status ) {
				throw self::unavailable();
			}
			return array();
		}

		$reply = json_decode( $body, true );
		if ( ! is_array( $reply ) || ( $reply['statusCode'] ?? null ) !== $status ) {
			throw self::unavailable();
		}
		$data = $reply['data'] ?? null;
		if ( true === ( $reply['success'] ?? null ) && is_array( $data ) &&
			( 200 === $status || ( 'activate' === $path && 201 === $status ) ) ) {
			return $data;
		}
		if ( 'authorize' === $path && 403 === $status && false === ( $reply['success'] ?? null ) && 'inactive' === ( $data['state'] ?? null ) && in_array( $data['reason'] ?? null, array( 'deactivated', 'revoked' ), true ) ) {
			return $data;
		}
		if ( 409 === $status && 'assignment_conflict' === ( $data['code'] ?? null ) ) {
			throw new ApiException( __( 'This key or installation already has an assignment. Open Manage licenses to review it.', 'peakurl' ), 409 );
		}
		if ( 'activate' === $path && in_array( $status, array( 400, 401 ), true ) ) {
			throw new ApiException( __( 'Check your license key. If it was revoked, request a new one.', 'peakurl' ), 422 );
		}
		if ( 401 === $status ) {
			throw new ApiException( __( 'The installation credential was rejected. Restore the original database and authentication keys.', 'peakurl' ), 403 );
		}
		throw self::unavailable();
	}

	public static function unavailable(): ApiException {
		return new ApiException( __( 'The licensing service could not confirm this request. Please try again later.', 'peakurl' ), 503 );
	}

	public static function rate_limited( int $seconds ): ApiException {
		return new ApiException(
			sprintf(
				/* translators: %d: Seconds until another license request is allowed. */
				__( 'Please wait %d seconds before trying again.', 'peakurl' ),
				$seconds
			),
			429,
			array( 'retryAfter' => $seconds )
		);
	}
}
