<?php
namespace Affibloom\Tests\Unit\Interface\Admin;

use Affibloom\Application\Shell\NoticeBoard;
use Affibloom\Domain\Logs\LogType;
use Affibloom\Interface\Admin\AdminNavigation;
use Affibloom\Interface\Template;
use Affibloom\Tests\Unit\TestCase;
use Brain\Monkey\Functions;

/**
 * Phase A, Task AG3: the Logs page lists a box for every kind of log, the AI Agents one included.
 */
final class LogsTemplateTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->alias( static fn( string $s ): string => htmlspecialchars( $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr' )->alias( static fn( string $s ): string => htmlspecialchars( $s, ENT_QUOTES ) );
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_attr_e' )->alias(
			static function ( string $s ): void {
				echo htmlspecialchars( $s, ENT_QUOTES );
			}
		);
		Functions\when( 'esc_html_e' )->alias(
			static function ( string $s ): void {
				echo htmlspecialchars( $s, ENT_QUOTES );
			}
		);
		Functions\when( 'esc_textarea' )->alias( static fn( string $s ): string => htmlspecialchars( $s, ENT_QUOTES ) );
	}

	/** The real logs.php with every partial stubbed out. */
	private static function html( array $logs ): string {
		$dir = sys_get_temp_dir() . '/affibloom-logs-template-test';
		if ( ! is_dir( $dir . '/admin/partials' ) ) {
			mkdir( $dir . '/admin/partials', 0777, true );
		}
		foreach ( array( 'header', 'settings-band', 'switch-row', 'save-modal', 'unsaved-modal', 'toast', 'toast-template', 'footer' ) as $partial ) {
			file_put_contents( $dir . '/admin/partials/' . $partial . '.php', '' );
		}
		copy( dirname( __DIR__, 4 ) . '/templates/admin/logs.php', $dir . '/admin/logs.php' );
		$settings = \Affibloom\Domain\Settings\Settings::from_array( array() );
		$template = new Template( $dir, new AdminNavigation(), new NoticeBoard( array(), static function (): void {} ) );

		return $template->fetch(
			'admin/logs',
			array(
				'tabs'      => array(),
				'settings'  => $settings,
				'rest_path' => '/x',
				'notice'    => '',
				'logs'      => $logs,
			)
		);
	}

	public function test_the_ai_agents_box_is_listed_with_its_description_and_the_newest_log_escaped(): void {
		$html = self::html( array( 'agent' => 'admin <b>x</b> affibloom/get-system-status ok' ) );

		$this->assertStringContainsString( 'id="affibloom-log-agent">AI Agents</h2>', $html );
		$this->assertStringContainsString( 'Every call an AI agent makes to Affibloom, and what came of it.', $html );
		$this->assertStringContainsString( 'admin &lt;b&gt;x&lt;/b&gt; affibloom/get-system-status ok</textarea>', $html );
		$this->assertStringNotContainsString( '<b>x</b>', $html );
	}

	public function test_every_log_type_has_a_box(): void {
		$html = self::html( array() );

		foreach ( LogType::cases() as $type ) {
			$this->assertStringContainsString( 'id="affibloom-log-' . $type->value . '"', $html, $type->value );
		}
	}
}
