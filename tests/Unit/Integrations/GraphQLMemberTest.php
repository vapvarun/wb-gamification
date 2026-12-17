<?php
/**
 * The GraphQL member type resolves userId (1.7.1, Basecamp 10571470072).
 *
 * The member query returns { user_id }, and userId had no resolver, so WPGraphQL's default
 * looked for a userId key and always answered null.
 *
 * @package WB_Gamification
 */

namespace WBGam\Tests\Unit\Integrations;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use WBGam\Integrations\GraphQL;

class GraphQLMemberTest extends TestCase {

	private array $types = array();

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( 'get_option' )->justReturn( '1' ); // Launch: live.
		$types = &$this->types;
		Functions\when( 'register_graphql_object_type' )->alias(
			static function ( string $name, array $config ) use ( &$types ): void {
				$types[ $name ] = $config;
			}
		);
		Functions\when( 'register_graphql_field' )->justReturn( null );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	#[Test]
	public function member_user_id_comes_from_the_source_row(): void {
		GraphQL::register_types();
		$fields = $this->types['WBGamMember']['fields'] ?? array();
		$this->assertIsCallable( $fields['userId']['resolve'] ?? null, 'userId needs a resolver' );
		$this->assertSame( 42, $fields['userId']['resolve']( array( 'user_id' => 42 ) ) );
		$this->assertIsCallable( $fields['totalPoints']['resolve'] ?? null, 'totalPoints keeps its standing-gated resolver' );
	}
}
