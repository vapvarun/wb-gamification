<?php

namespace WBGam\Tests\Unit\Admin;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use WBGam\Admin\SettingsPage;

class SettingsPageAutomationTest extends TestCase {

	use MockeryPHPUnitIntegration;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		// sanitize_key, sanitize_text_field, sanitize_textarea_field, absint, wp_unslash
		// are stubs provided by Brain\Monkey automatically for WP functions.
		// If not, define them here:
		Functions\when( 'sanitize_key' )->alias( fn( $v ) => preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $v ) ) );
		Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => trim( strip_tags( (string) $v ) ) );
		Functions\when( 'sanitize_textarea_field' )->alias( fn( $v ) => trim( (string) $v ) );
		Functions\when( 'absint' )->alias( fn( $v ) => abs( (int) $v ) );
		Functions\when( 'translate_user_role' )->returnArg();
		Functions\when( 'wp_roles' )->justReturn(
			new class() {
				public array $role_names = array( 'administrator' => 'Administrator', 'editor' => 'Editor', 'contributor' => 'Contributor', 'site_helper' => 'Site helper', 'points_clerk' => 'Points clerk', 'html_author' => 'HTML author' );
				public array $role_objects;
				public function __construct() {
					$caps               = array(
						'administrator' => array( 'manage_options' => true, 'edit_posts' => true ),
						'editor'        => array( 'edit_others_posts' => true, 'edit_posts' => true ),
						'contributor'   => array( 'edit_posts' => true ),
						'site_helper'   => array( 'promote_users' => true, 'read' => true ), // A custom role that can hand out roles.
						'points_clerk'  => array( 'wb_gam_award_manual' => true, 'read' => true ), // Holds a plugin staff capability.
						'html_author'   => array( 'unfiltered_html' => true, 'edit_posts' => true ),
					);
					$this->role_objects = array_map( static fn( $c ) => (object) array( 'capabilities' => $c ), $caps );
				}
				public function get_names(): array {
					return $this->role_names;
				}
			}
		);
		Functions\when( 'wp_unslash' )->alias( fn( $v ) => is_array( $v ) ? array_map( 'stripslashes', $v ) : stripslashes( (string) $v ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_normalize_rule_add_bp_group(): void {
		$raw = array(
			'trigger_level_id' => '3',
			'action_type'      => 'add_bp_group',
			'group_id'         => '42',
			'role'             => '',
			'sender_id'        => '',
			'subject'          => '',
			'content'          => '',
		);

		$rule = SettingsPage::normalize_automation_rule( $raw );

		$this->assertNotNull( $rule );
		$this->assertSame( 3, $rule['trigger_level_id'] );
		$this->assertCount( 1, $rule['actions'] );
		$this->assertSame( 'add_bp_group', $rule['actions'][0]['type'] );
		$this->assertSame( 42, $rule['actions'][0]['group_id'] );
	}

	public function test_normalize_rule_change_wp_role(): void {
		$raw = array(
			'trigger_level_id' => '5',
			'action_type'      => 'change_wp_role',
			'role'             => 'contributor',
			'group_id'         => '',
			'sender_id'        => '',
			'subject'          => '',
			'content'          => '',
		);

		$rule = SettingsPage::normalize_automation_rule( $raw );

		$this->assertNotNull( $rule );
		$this->assertSame( 5, $rule['trigger_level_id'] );
		$this->assertSame( 'change_wp_role', $rule['actions'][0]['type'] );
		$this->assertSame( 'contributor', $rule['actions'][0]['role'] );
	}

	/** A role that is not on the site saved but never ran (Basecamp 10556256330). */
	public function test_normalize_rule_rejects_unknown_role(): void {
		$this->assertNull( SettingsPage::normalize_automation_rule( array( 'trigger_level_id' => '5', 'action_type' => 'change_wp_role', 'role' => 'zzz_qa_invalid_role' ) ) );
	}

	/** Earning points never hands out Administrator. */
	public function test_normalize_rule_rejects_administrator(): void {
		$this->assertNull( SettingsPage::normalize_automation_rule( array( 'trigger_level_id' => '5', 'action_type' => 'change_wp_role', 'role' => 'administrator' ) ) );
		$this->assertArrayNotHasKey( 'administrator', \WBGam\Engine\RankAutomation::automation_roles() );
	}

	/** Basecamp 10570384111: any role that can manage the site or its people is refused, not only Administrator. */
	public function test_a_custom_role_with_a_privileged_capability_is_never_handed_out(): void {
		$this->assertNull( SettingsPage::normalize_automation_rule( array( 'trigger_level_id' => '5', 'action_type' => 'change_wp_role', 'role' => 'site_helper' ) ) );
		$this->assertSame( array( 'editor', 'contributor' ), array_keys( \WBGam\Engine\RankAutomation::automation_roles() ) );
	}

	/** Self-audit: a role holding a plugin staff capability or unfiltered_html is never handed out either. */
	public function test_staff_and_unfiltered_html_roles_are_never_handed_out(): void {
		$roles = \WBGam\Engine\RankAutomation::automation_roles();
		$this->assertArrayNotHasKey( 'points_clerk', $roles );
		$this->assertArrayNotHasKey( 'html_author', $roles );
		$this->assertNull( SettingsPage::normalize_automation_rule( array( 'trigger_level_id' => '5', 'action_type' => 'change_wp_role', 'role' => 'points_clerk' ) ) );
	}

	public function test_normalize_rule_send_bp_message(): void {
		$raw = array(
			'trigger_level_id' => '2',
			'action_type'      => 'send_bp_message',
			'sender_id'        => '1',
			'subject'          => 'Congrats!',
			'content'          => 'You reached level 2.',
			'group_id'         => '',
			'role'             => '',
		);

		$rule = SettingsPage::normalize_automation_rule( $raw );

		$this->assertNotNull( $rule );
		$this->assertSame( 'send_bp_message', $rule['actions'][0]['type'] );
		$this->assertSame( 1, $rule['actions'][0]['sender_id'] );
		$this->assertSame( 'Congrats!', $rule['actions'][0]['subject'] );
		$this->assertSame( 'You reached level 2.', $rule['actions'][0]['content'] );
	}

	public function test_normalize_rule_returns_null_on_invalid_level(): void {
		$raw = array(
			'trigger_level_id' => '0',
			'action_type'      => 'add_bp_group',
			'group_id'         => '1',
			'role'             => '', 'sender_id' => '', 'subject' => '', 'content' => '',
		);

		$this->assertNull( SettingsPage::normalize_automation_rule( $raw ) );
	}

	public function test_normalize_rule_returns_null_on_unknown_action(): void {
		$raw = array(
			'trigger_level_id' => '3',
			'action_type'      => 'explode_server',
			'group_id'         => '1',
			'role'             => '', 'sender_id' => '', 'subject' => '', 'content' => '',
		);

		$this->assertNull( SettingsPage::normalize_automation_rule( $raw ) );
	}
}
