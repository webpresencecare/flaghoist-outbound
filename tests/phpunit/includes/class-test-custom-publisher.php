<?php
/**
 * A publisher added through the `flaghoist_outbound_publishers` filter (PublishersTest).
 *
 * @package Flaghoist\Outbound
 */

use Flaghoist\Outbound\Publisher;

/**
 * A publisher added through the filter.
 */
class Test_Custom_Publisher extends Publisher {

	public const MAX_IMAGES = 2;

	public function publish( array $credentials, array $post ): array {
		return array(
			'remote_url' => 'https://custom.example/1',
			'remote_id'  => '1',
		);
	}
}
