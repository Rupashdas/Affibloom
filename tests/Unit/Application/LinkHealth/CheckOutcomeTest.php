<?php
namespace Affibloom\Tests\Unit\Application\LinkHealth;

use Affibloom\Application\LinkHealth\CheckOutcome;
use Affibloom\Domain\LinkHealth\CheckResult;
use Affibloom\Domain\LinkHealth\IssueType;
use Affibloom\Domain\LinkHealth\LinkIssue;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Phase A, Task AG42: whether a check was a first failure that needs the second check an hour later (F11 D4), the rule the
 * cron's product event and check-product-link share.
 */
final class CheckOutcomeTest extends TestCase {

	private function row( int $failures ): LinkIssue {
		$now = new DateTimeImmutable( '2026-12-19 10:00:00' );

		return new LinkIssue( 5, IssueType::NONE, 'https://a.example', null, false, null, $now, $failures, $failures > 0 ? $now : null, $failures > 0 ? '404' : null );
	}

	public function test_a_first_failure_that_changed_the_row_needs_its_second_check(): void {
		$this->assertTrue( ( new CheckOutcome( 5, 'https://a.example', CheckResult::failed( 404 ), $this->row( 1 ), true ) )->second_check_due() );
	}

	public function test_a_check_that_changed_nothing_does_not_schedule_another(): void {
		$this->assertFalse( ( new CheckOutcome( 5, 'https://a.example', CheckResult::failed( 404 ), $this->row( 1 ), false ) )->second_check_due(), 'The first failure\'s event is still waiting' );
	}

	public function test_a_working_link_or_a_certain_answer_has_no_second_check(): void {
		$this->assertFalse( ( new CheckOutcome( 5, 'https://a.example', CheckResult::ok(), $this->row( 0 ), true ) )->second_check_due() );
		$this->assertFalse( ( new CheckOutcome( 5, '', CheckResult::certain( IssueType::NOT_FOUND ), $this->row( 0 ), true ) )->second_check_due() );
		$this->assertFalse( ( new CheckOutcome( 5, 'https://a.example', CheckResult::ok(), null, false ) )->second_check_due() );
	}
}
