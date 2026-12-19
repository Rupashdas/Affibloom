<?php
/**
 * The errors an ability answers with.
 *
 * @package Affibloom
 */

declare( strict_types=1 );

namespace Affibloom\Interface\Abilities;

use Affibloom\Application\Amazon\AmazonResults;
use Affibloom\Application\Amazon\BulkSyncRefused;
use Affibloom\Application\Amazon\CatalogError;
use Affibloom\Application\Amazon\CredentialsNotValidated;
use Affibloom\Application\Amazon\LookupRefused;
use Affibloom\Application\Amazon\RefreshFailed;
use Affibloom\Application\Amazon\SearchRefused;
use Affibloom\Application\Dashboard\ViewNotFound;
use Affibloom\Application\Fields\FieldBuiltIn;
use Affibloom\Application\Fields\FieldInTables;
use Affibloom\Application\Fields\FieldInUse;
use Affibloom\Application\Fields\FieldNotFound;
use Affibloom\Application\Groups\AlreadyInGroup;
use Affibloom\Application\Groups\GroupInUse;
use Affibloom\Application\Groups\GroupNotFound;
use Affibloom\Application\Products\BulkAddRunning;
use Affibloom\Application\Products\DuplicateLink;
use Affibloom\Application\Products\ProductInUse;
use Affibloom\Application\Products\ProductNotFound;
use Affibloom\Application\Products\RepointRefused;
use Affibloom\Application\Products\ValidationFailed;
use Affibloom\Application\Tables\TableInUse;
use Affibloom\Domain\InvalidField;
use Affibloom\Domain\Product\Product;
use Affibloom\Domain\Table\TableChanged;
use Affibloom\Domain\Table\TableRuleBroken;
use Affibloom\Interface\Messages;
use InvalidArgumentException;
use Throwable;
use WP_Error;

/**
 * The errors an ability answers with (Phase A design 4.3), as WordPress's REST API and MCP connectors pass them on.
 */
final class Errors {

	/**
	 * A call that needs the user's agreement was made without `confirm: true`.
	 *
	 * @param array<string, mixed> $data What the agent should show the user: the items that would be removed or changed
	 *                                   (`would_remove`, `would_change`), or a preview's figures.
	 * @param bool                 $reads Whether the call only reads (an ability that asks before every call), so the
	 *                                   message does not say it changes data.
	 * @param Reversibility|null   $kind  Whether the change can be undone; none means the strict message for a permanent one.
	 */
	public static function confirm_required( array $data = array(), bool $reads = false, ?Reversibility $kind = null ): WP_Error {
		$message = $reads
			? __( 'This call only reads, but this ability needs the user\'s agreement before every call. Ask the user, and when they agree repeat the call with "confirm": true.', 'affibloom' )
			: ( $kind ?? Reversibility::Permanent )->refusal();

		return new WP_Error( 'affibloom_confirm_required', $message, array_merge( $data, array( 'status' => 400 ) ) );
	}

	/**
	 * `dry_run` reached an ability that has no preview; the schema should have refused it, so nothing is run.
	 */
	public static function no_dry_run(): WP_Error {
		return new WP_Error( 'affibloom_invalid_input', __( 'This ability has no dry run. Leave out "dry_run", or call an ability that offers it.', 'affibloom' ), array( 'status' => 400 ) );
	}

	/**
	 * An ability that reaches outside the site was run with no rate guard to meter it, so nothing was done (the Runner fails closed).
	 */
	public static function no_rate_guard(): WP_Error {
		return new WP_Error( 'affibloom_failed', __( 'Affibloom could not check the request quota and rate limit, so nothing was done.', 'affibloom' ), array( 'status' => 503 ) );
	}

	/**
	 * The ability failed; the reason is in the agent log, not in the answer.
	 */
	public static function failed(): WP_Error {
		return new WP_Error( 'affibloom_failed', __( 'Affibloom could not complete this action. See Settings → Logs for details.', 'affibloom' ), array( 'status' => 500 ) );
	}

	/**
	 * A step of the database upgrade failed (Task AG51): 500 `affibloom_upgrade_failed`, with the step's number and its
	 * error as `step` and `message`. The error is the exception's own message, made safe to hand to an agent: the quoted
	 * values, anything after `query:` or `for query`, file paths and secrets are taken out, and it is cut at 200 characters. Steps before
	 * the failed one stay recorded; the next run starts at it.
	 *
	 * @param int    $step    The failed step's number.
	 * @param string $message What the step threw.
	 */
	public static function upgrade_failed( int $step, string $message ): AbilityFailure {
		$safe = self::safe_reason( $message );
		// The sentence supplies its own full stop, so a message that ends in one (or in the "..." of a cut) gives it up there.
		$said = rtrim( $safe, '. ' );

		return self::answer(
			new WP_Error(
				'affibloom_upgrade_failed',
				/* translators: 1: the step's number, 2: its error. */
				sprintf( __( 'Step %1$d failed: %2$s. Steps before it are kept; the next run starts at step %1$d.', 'affibloom' ), $step, '' === $said ? 'The step failed' : $said ),
				array(
					'status'  => 500,
					'result'  => 'failed',
					'step'    => $step,
					'message' => $safe,
				)
			)
		);
	}

	/**
	 * What a database error says, with nothing in it an agent should not be handed (a step's error, a table's reason):
	 * SQL after `query:` or WordPress's `for query` (it holds the data), quoted values (a duplicate entry, a bad value, the
	 * user and host of a denied login), file paths to the end of the line or the next quote, comma, semicolon or bracket (a
	 * directory may have spaces in its name), and a secret, password, token or key given as `name=value`, or a bearer
	 * token. A quote inside a word (`doesn't`) is no quote. MySQL's own `"..." from storage engine` reason holds no data
	 * and is kept. Plain text is kept, on one line, at most 200 characters.
	 *
	 * @param string $message  The exception's message or the database's.
	 * @param string $fallback What to answer when nothing is left.
	 */
	public static function safe_reason( string $message, string $fallback = 'The step failed.' ): string {
		// The rest of the line from "query:" or "for query" is SQL, which holds the data.
		$message = (string) preg_replace( '/(?:\bquery\s*:|\bfor\s+query\b).*$/is', '', $message );

		// A secret named by name=value or name: value; the name may sit in a longer one (access_token, AWS_SECRET_ACCESS_KEY), and a quoted value is taken whole.
		$secret  = 'secret|password|passwd|token|api[_-]?key|access[_-]?key|private[_-]?key|credentials?';
		$message = (string) preg_replace( '/(?<![A-Za-z0-9])([A-Za-z0-9_\-]*(?:' . $secret . ')[A-Za-z0-9_\-]*)["\']?\s*[=:]\s*(?:"[^"]*"|\'[^\']*\'|\S+)/i', '$1=[hidden]', $message );
		$message = (string) preg_replace( '/(?<![A-Za-z0-9])Bearer\s+\S+/i', 'Bearer [hidden]', $message );

		// Quoted values. A single quote starts one only when it is not inside a word and ends it only when no letter or digit follows ("doesn't" is no quote).
		$message = (string) preg_replace(
			array(
				'/(?<![A-Za-z0-9])\'(?:[^\']|\'(?=[A-Za-z0-9]))*\'(?![A-Za-z0-9])/',
				'/"[^"]*"\s+from storage engine(*SKIP)(*FAIL)|"[^"]*"/i', // MySQL's own reason, "Foreign key constraint is incorrectly formed" from storage engine, is kept.
				'/`[^`]*`/',
			),
			array( "'...'", '"..."', '`...`' ),
			$message
		);

		// Paths: everything to the next quote (not one inside a word), comma, semicolon or bracket, or the end of the line.
		$tail    = '(?:[^\r\n"`,;)\']|(?<=[A-Za-z0-9])\'(?=[A-Za-z0-9]))*';
		$message = (string) preg_replace(
			array(
				'#(?<![A-Za-z0-9])[A-Za-z]:[\\\\/]' . $tail . '#',
				'#(?<![\w\\\\])\\\\\\\\[\w.\-]+\\\\' . $tail . '#',
				'#(?<![\w.:/\\\\])/[\w.\-@]+/' . $tail . '#',
			),
			'[path]',
			$message
		);

		$message = trim( (string) preg_replace( '/\s+/', ' ', $message ) );
		if ( '' === $message ) {
			return $fallback;
		}

		return mb_strlen( $message ) > 200 ? rtrim( mb_substr( $message, 0, 197 ) ) . '...' : $message;
	}

	/**
	 * Something an ability was asked for is not there; the code and sentence are the ones the screen's REST neighbour answers.
	 *
	 * @param string $code    The REST route's error code.
	 * @param string $message What is missing, in a sentence.
	 */
	public static function not_found( string $code, string $message ): AbilityFailure {
		return new AbilityFailure( $code, $message, 404 );
	}

	/**
	 * The user may not see or do what was asked; the code and status are the ones the REST routes answer with.
	 *
	 * @param string $message What is refused, in a sentence.
	 */
	public static function forbidden( string $message ): AbilityFailure {
		return new AbilityFailure( 'rest_forbidden', $message, 403 );
	}

	/**
	 * The input is not one the ability can act on (a key is missing, or too many are given).
	 *
	 * @param string $message What to change, in a sentence.
	 */
	public static function invalid_input( string $message ): AbilityFailure {
		return new AbilityFailure( 'affibloom_invalid_input', $message, 400 );
	}

	/**
	 * A lookup of one Amazon item refused before Amazon was asked (AmazonLookup, the checks of `wp affibloom amazon get`): a
	 * bad ASIN or store is 400 `affibloom_invalid_input`; credentials that are not set up are 409 `affibloom_amazon_not_configured`,
	 * as the refresh route answers it; credentials Amazon refused are 409 `affibloom_amazon_refused`, in this sentence, with
	 * Amazon's cleaned reason and the time as `reason` and `at` (never the command's sentence, which holds the raw reason).
	 *
	 * @param LookupRefused                          $e       The refusal.
	 * @param array{reason: string, at: string}|null $refusal The stored refusal, cleaned (`AmazonLookup::cleaned_refusal()`).
	 */
	public static function lookup_refused( LookupRefused $e, ?array $refusal = null ): AbilityFailure {
		return match ( $e->reason ) {
			LookupRefused::INVALID_ASIN => self::invalid_input( __( 'That is not an ASIN: send its letters and digits (up to 20).', 'affibloom' ) ),
			LookupRefused::UNKNOWN_STORE => self::invalid_input( __( 'That is not one of the Amazon stores Affibloom knows.', 'affibloom' ) ),
			LookupRefused::NOT_SET_UP => self::answer( new WP_Error( 'affibloom_amazon_not_configured', __( 'Needs the Amazon API', 'affibloom' ), array( 'status' => 409 ) ) ),
			default => self::answer( new WP_Error( 'affibloom_amazon_refused', __( 'Amazon refused the saved credentials. Check them and Validate them again in Settings, Amazon; reason and at say what Amazon answered and when.', 'affibloom' ), array( 'status' => 409 ) + ( $refusal ?? array() ) ) ),
		};
	}

	/**
	 * Amazon did not give the item (the Creators API's answer to a lookup): an item it does not know or will not give is
	 * 404 `affibloom_amazon_item_not_found`; Amazon throttling, unreachable or refusing the token is 503
	 * `affibloom_amazon_unavailable` (with `retry_after` seconds when Amazon said how long); any other error answer is 502
	 * `affibloom_amazon_failed`. Only the error's kind is told, never Amazon's own words.
	 *
	 * @param CatalogError $e What Amazon answered.
	 */
	public static function amazon_item( CatalogError $e ): AbilityFailure {
		if ( CatalogError::NOT_FOUND === $e->kind ) {
			return self::answer( new WP_Error( 'affibloom_amazon_item_not_found', __( 'Amazon does not know an item with this ASIN in this store.', 'affibloom' ), array( 'status' => 404 ) ) );
		}
		if ( CatalogError::NOT_ACCESSIBLE === $e->kind ) {
			return self::answer( new WP_Error( 'affibloom_amazon_item_not_found', __( 'Amazon does not give this item to this account.', 'affibloom' ), array( 'status' => 404 ) ) );
		}
		if ( in_array( $e->kind, array( CatalogError::THROTTLED, CatalogError::HTTP_ERROR, CatalogError::AUTH_FAILED ), true ) ) {
			return self::answer( new WP_Error( 'affibloom_amazon_unavailable', __( 'Amazon is temporarily unavailable. Try again later.', 'affibloom' ), array( 'status' => 503 ) + ( $e->retry_after > 0 ? array( 'retry_after' => $e->retry_after ) : array() ) ) );
		}

		/* translators: %s: Amazon's error code, such as ApiError. */
		return self::answer( new WP_Error( 'affibloom_amazon_failed', sprintf( __( 'Amazon fetch failed (%s).', 'affibloom' ), $e->kind ), array( 'status' => 502 ) ) );
	}

	/**
	 * The input is well formed but asks for more than the ability takes (such as more than 10 links in a bulk add): 422,
	 * where REST would quietly drop the rest.
	 *
	 * @param string $message What to change, in a sentence.
	 */
	public static function too_many( string $message ): AbilityFailure {
		return new AbilityFailure( 'affibloom_invalid_input', $message, 422 );
	}

	/**
	 * The storage refused a product's variants, as VariantsController answers it: 500 `affibloom_variants_not_saved`.
	 */
	public static function variants_not_saved(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_variants_not_saved', __( 'Could not save variants.', 'affibloom' ), array( 'status' => 500 ) ) );
	}

	/**
	 * A field cannot be deleted because comparison tables show it (FieldsService::delete refuses it, so the Fields screen's route and the abilities both do; the route words it with the titles): 409 `affibloom_field_in_table`, with the tables as `tables`.
	 *
	 * @param list<array{id: int, title: string}> $tables The tables that show the field.
	 */
	public static function field_in_table( array $tables ): AbilityFailure {
		$titles = array_map( static fn( array $table ): string => $table['title'], $tables );
		$list   = implode( ', ', array_slice( $titles, 0, 5 ) );
		$more   = count( $titles ) - 5;
		if ( $more > 0 ) {
			/* translators: %d: how many more comparison tables use the field, beyond the titles listed */
			$list .= ' ' . sprintf( _n( 'and %d more', 'and %d more', $more, 'affibloom' ), $more );
		}

		return self::answer(
			new WP_Error(
				'affibloom_field_in_table',
				/* translators: %s: comma-separated table titles */
				sprintf( __( 'This field is used by comparison tables. Remove it from them first: %s', 'affibloom' ), $list ),
				array(
					'status' => 409,
					'tables' => $tables,
				)
			)
		);
	}

	/**
	 * The link's place is not in the index, as OpportunitiesController::dismiss(), ::assign() and ::unassign() answer it: 404 `affibloom_location_gone`.
	 */
	public static function location_gone(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_location_gone', __( 'This link is no longer on the page.', 'affibloom' ), array( 'status' => 404 ) ) );
	}

	/**
	 * The link is tied by its own address in the post's content, as OpportunitiesController::assign() and ::unassign() answer it: 409 `affibloom_tied_in_content`.
	 */
	public static function tied_in_content(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_tied_in_content', __( "This link is in the post's content; edit the post to change it.", 'affibloom' ), array( 'status' => 409 ) ) );
	}

	/**
	 * The product to tie a link to is not published, as OpportunitiesController::assign() answers it: 422 `affibloom_invalid_product`.
	 */
	public static function invalid_product(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_invalid_product', __( 'Choose a published product.', 'affibloom' ), array( 'status' => 422 ) ) );
	}

	/**
	 * Auto-Detect Affiliate Links is off (only the abilities say so; the cron just returns): 409 `affibloom_auto_detect_off`.
	 */
	public static function auto_detect_off(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_auto_detect_off', __( 'Auto-Detect Affiliate Links is off, so no products are made from detected links. Switch it on in Settings, General first.', 'affibloom' ), array( 'status' => 409 ) ) );
	}

	/**
	 * Another detection run holds the lock (only the abilities say so; the cron just returns): 409 `affibloom_busy`. The job slots being full is the other `affibloom_busy`, a 429 from RateGuard.
	 */
	public static function detection_running(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_busy', __( 'Another detection run is going now (the schedule\'s or an earlier call). Wait a few minutes and try again.', 'affibloom' ), array( 'status' => 409 ) ) );
	}

	/**
	 * A rebuild of the link index is already running, as LinkIndexController::rebuild() answers it: 409 `affibloom_rebuild_running`.
	 */
	public static function rebuild_running(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_rebuild_running', __( 'A rebuild is already running.', 'affibloom' ), array( 'status' => 409 ) ) );
	}

	/**
	 * A dry run of the link index rebuild was asked for every post: only one post can be previewed, so 422 `affibloom_dry_run_needs_post` (only the abilities say so; the CLI previews one post or all).
	 */
	public static function dry_run_needs_post(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_dry_run_needs_post', __( 'A dry run needs scope "post" and a post_id: only one post can be previewed. Send dry_run with scope "post", or leave dry_run out to rebuild every post.', 'affibloom' ), array( 'status' => 422 ) ) );
	}

	/**
	 * The storage refused to delete a product, as ProductsController::delete() answers it: 500 `affibloom_not_deleted`.
	 */
	public static function not_deleted(): AbilityFailure {
		return self::answer( new WP_Error( 'affibloom_not_deleted', __( 'Could not delete. Please try again.', 'affibloom' ), array( 'status' => 500 ) ) );
	}

	/**
	 * The REST answer for an exception an Application service throws, or null when it is not one the REST layer answers
	 * (the Runner then answers `affibloom_failed`). One table: each row is the code, status and data the controller named
	 * in its comment gives today, and the same words. A controller whose logic moves switches to this map.
	 *
	 * @param Throwable $e What the service threw.
	 */
	public static function from( Throwable $e ): ?AbilityFailure {
		return match ( true ) {
			// FieldError from.
			$e instanceof InvalidField => self::invalid_field( $e ),
			// ProductsController update and delete.
			$e instanceof ProductNotFound => self::answer( new WP_Error( 'affibloom_not_found', __( 'This product does not exist.', 'affibloom' ), array( 'status' => 404 ) ) ),
			// GroupsController not_found.
			$e instanceof GroupNotFound => self::answer( new WP_Error( 'affibloom_not_found', __( 'This group does not exist.', 'affibloom' ), array( 'status' => 404 ) ) ),
			// FieldsController missing.
			$e instanceof FieldNotFound => self::answer( new WP_Error( 'affibloom_not_found', __( 'That field does not exist.', 'affibloom' ), array( 'status' => 404 ) ) ),
			// DashboardController delete_view.
			$e instanceof ViewNotFound => self::answer( new WP_Error( 'affibloom_not_found', Messages::for_reason( 'view_not_found' ), array( 'status' => 404 ) ) ),
			// ProductsController in_use.
			$e instanceof ProductInUse => self::answer(
				new WP_Error(
					'affibloom_in_use',
					__( "You can't delete a URL if it has active links or displays.", 'affibloom' ),
					array(
						'status' => 409,
						'ids'    => $e->ids,
					)
				)
			),
			// ProductsController update; `from` (the product being saved) is not in the exception: null.
			$e instanceof DuplicateLink => self::answer(
				new WP_Error(
					'affibloom_duplicate',
					__( 'This Product Already Exists', 'affibloom' ),
					array(
						'status' => 409,
						'from'   => null,
						'to'     => self::offer( $e->other ),
					)
				)
			),
			// ProductsController update.
			$e instanceof ValidationFailed => self::validation_failed( $e ),
			// ProductsController repoint.
			$e instanceof RepointRefused => self::answer( new WP_Error( 'affibloom_repoint_refused', Messages::for_reason( $e->reason ), array( 'status' => 400 ) ) ),
			// GroupsController delete and add_product.
			$e instanceof GroupInUse => self::answer( new WP_Error( 'affibloom_group_in_use', __( "You can't delete a Group if it has associated Links. Remove all Links using this Group first.", 'affibloom' ), array( 'status' => 409 ) ) ),
			$e instanceof AlreadyInGroup => self::answer( new WP_Error( 'affibloom_already_in_group', __( 'Link already exists.', 'affibloom' ), array( 'status' => 409 ) ) ),
			// FieldsController delete.
			$e instanceof FieldBuiltIn => self::answer( new WP_Error( 'affibloom_field_built_in', __( "This is a built-in field, so it can't be deleted.", 'affibloom' ), array( 'status' => 409 ) ) ),
			$e instanceof FieldInUse => self::answer( new WP_Error( 'affibloom_field_in_use', __( "You can't delete a Field if there are Links using it. Remove all Links using this Field first.", 'affibloom' ), array( 'status' => 409 ) ) ),
			$e instanceof FieldInTables => self::field_in_table( $e->tables ),
			// TablesController write, update and delete.
			$e instanceof TableChanged => self::answer( new WP_Error( 'affibloom_table_changed', __( 'This table was changed in another window. Reload to see the latest version.', 'affibloom' ), array( 'status' => 409 ) ) ),
			$e instanceof TableInUse => self::answer( new WP_Error( 'affibloom_table_in_use', __( "You can't delete a Table if it is in use on your site. Remove this Table from your content first.", 'affibloom' ), array( 'status' => 409 ) ) ),
			// TablesController broken.
			$e instanceof TableRuleBroken => self::table_rule( $e->rule ),
			// BulkAddController start.
			$e instanceof BulkAddRunning => self::answer( new WP_Error( 'affibloom_bulk_running', Messages::for_reason( 'bulk_running' ), array( 'status' => 409 ) ) ),
			// AmazonController search and ProductsController create_selected.
			$e instanceof SearchRefused => self::search_refused( $e ),
			// AmazonController bulk_sync_start.
			$e instanceof BulkSyncRefused => self::bulk_sync_refused( $e ),
			// AmazonController refresh_error.
			$e instanceof RefreshFailed => self::refresh_failed( $e ),
			// AmazonController refusal; the card's `state` is not in the exception.
			$e instanceof CredentialsNotValidated => self::credentials_refused( $e ),
			default => null,
		};
	}

	/**
	 * The answer for an Extension adapter's refusal, an `\InvalidArgumentException` whose message is a "field: reason" in
	 * Affibloom's own words: 422 `affibloom_invalid_input` with that message. Not part of `from()`, because about thirty
	 * other places throw `\InvalidArgumentException` (settings, templates, core's HTTP library) for a bug the agent cannot fix. An
	 * ability calls this explicitly, around its Extension adapter calls only, and throws the result.
	 *
	 * @param InvalidArgumentException $e What the Extension adapter threw.
	 */
	public static function extension_refusal( InvalidArgumentException $e ): AbilityFailure {
		return new AbilityFailure( 'affibloom_invalid_input', $e->getMessage(), 422 );
	}

	/**
	 * The failure for an error written exactly as the REST controller writes it, so a row can be read against its controller line.
	 *
	 * @param WP_Error $error The controller's `WP_Error`: code, words, and `status` with any other data.
	 */
	private static function answer( WP_Error $error ): AbilityFailure {
		$data   = (array) $error->get_error_data();
		$status = (int) ( $data['status'] ?? 500 );
		unset( $data['status'] );

		return new AbilityFailure( $error->get_error_code(), $error->get_error_message(), $status, $data );
	}

	/**
	 * What FieldError::from() answers for a refused field.
	 *
	 * @param InvalidField $e What the domain refused.
	 */
	private static function invalid_field( InvalidField $e ): AbilityFailure {
		$message = Messages::for_reason( $e->reason );

		return self::answer(
			new WP_Error(
				'affibloom_invalid_field',
				$message,
				array(
					'status' => 422,
					'fields' => array( $e->field => $message ),
				)
			)
		);
	}

	/**
	 * What ProductsController::update() answers for a refused save.
	 *
	 * @param ValidationFailed $e The refusal.
	 */
	private static function validation_failed( ValidationFailed $e ): AbilityFailure {
		$fields = array_map( array( Messages::class, 'for_reason' ), $e->errors );

		return self::answer(
			new WP_Error(
				'affibloom_invalid',
				(string) reset( $fields ),
				array(
					'status' => 422,
					'fields' => $fields,
				)
			)
		);
	}

	/**
	 * The offer a duplicate link makes, as ProductsController::offer() builds it but without its admin `page` address: an ability answers with data only.
	 *
	 * @param Product $product A stored product.
	 * @return array{id: int, name: string, url: string}
	 */
	private static function offer( Product $product ): array {
		return array(
			'id'   => (int) $product->id,
			'name' => $product->name,
			'url'  => $product->url->value(),
		);
	}

	/**
	 * What TablesController::broken() answers for a table rule.
	 *
	 * @param string $rule The rule broken.
	 */
	private static function table_rule( string $rule ): AbilityFailure {
		return match ( $rule ) {
			'product_exists'  => self::answer( new WP_Error( 'affibloom_table_product_exists', __( 'This product already exists, please select another product', 'affibloom' ), array( 'status' => 409 ) ) ),
			'product_invalid' => self::answer( new WP_Error( 'affibloom_table_product_invalid', __( 'That product does not exist.', 'affibloom' ), array( 'status' => 422 ) ) ),
			'group_invalid'   => self::answer( new WP_Error( 'affibloom_table_group_invalid', __( 'That group does not exist.', 'affibloom' ), array( 'status' => 422 ) ) ),
			'no_products'     => self::answer( new WP_Error( 'affibloom_table_no_products', __( 'Please add a Product before adding a field', 'affibloom' ), array( 'status' => 409 ) ) ),
			'empty_group'     => self::answer( new WP_Error( 'affibloom_table_empty_group', __( 'Please add a Field to the empty column before adding another', 'affibloom' ), array( 'status' => 409 ) ) ),
			'field_exists'    => self::answer( new WP_Error( 'affibloom_table_field_exists', __( 'This field already exists, please select another field', 'affibloom' ), array( 'status' => 409 ) ) ),
			'field_invalid'   => self::answer( new WP_Error( 'affibloom_table_field_invalid', __( 'That field does not exist.', 'affibloom' ), array( 'status' => 422 ) ) ),
			'group_missing', 'field_missing' => self::answer( new WP_Error( 'affibloom_table_field_missing', __( 'That field is no longer in this table. Reload to see the latest version.', 'affibloom' ), array( 'status' => 404 ) ) ),
			'cell_missing'    => self::answer( new WP_Error( 'affibloom_table_cell_missing', __( 'Unexpected error. Please contact your developer', 'affibloom' ), array( 'status' => 404 ) ) ),
			'invalid_order'   => self::answer( new WP_Error( 'affibloom_table_invalid_order', __( 'Invalid data', 'affibloom' ), array( 'status' => 409 ) ) ),
			default           => self::answer( new WP_Error( 'affibloom_table_product_missing', __( 'That product is no longer in this table. Reload to see the latest version.', 'affibloom' ), array( 'status' => 404 ) ) ),
		};
	}

	/**
	 * What AmazonController::search() answers; a selection Amazon did not offer answers as ProductsController::create_selected() does.
	 *
	 * @param SearchRefused $e The refusal.
	 */
	private static function search_refused( SearchRefused $e ): AbilityFailure {
		if ( SearchRefused::INVALID === $e->reason ) {
			return self::answer( new WP_Error( 'affibloom_invalid_selection', __( 'Invalid selection. Search again and select the product.', 'affibloom' ), array( 'status' => 400 ) ) );
		}
		[ $status, $message ] = match ( $e->reason ) {
			SearchRefused::NOT_CONFIGURED => array( 409, __( 'Needs the Amazon API', 'affibloom' ) ),
			SearchRefused::UNAVAILABLE    => array( 503, __( 'Amazon product search is temporarily unavailable.', 'affibloom' ) ),
			default                       => array( 502, __( 'Amazon search failed. Try again.', 'affibloom' ) ),
		};

		return self::answer( new WP_Error( 'affibloom_search_' . $e->reason, $message, array( 'status' => $status ) + ( $e->retry_after > 0 ? array( 'retry_after' => $e->retry_after ) : array() ) ) );
	}

	/**
	 * What AmazonController::bulk_sync_start() answers.
	 *
	 * @param BulkSyncRefused $e The refusal.
	 */
	private static function bulk_sync_refused( BulkSyncRefused $e ): AbilityFailure {
		$refusal = AmazonResults::bulk_sync_refusal( $e );

		return self::answer( new WP_Error( $refusal['code'], $refusal['message'], array( 'status' => $refusal['status'] ) ) );
	}

	/**
	 * What AmazonController::refresh_error() answers.
	 *
	 * @param RefreshFailed $e The refusal.
	 */
	private static function refresh_failed( RefreshFailed $e ): AbilityFailure {
		$refusal = AmazonResults::refresh_refusal( $e );

		return self::answer( new WP_Error( $refusal['code'], $refusal['message'], array( 'status' => $refusal['status'] ) ) );
	}

	/**
	 * What AmazonController::refusal() answers, without the card's `state`.
	 *
	 * @param CredentialsNotValidated $e The refusal.
	 */
	private static function credentials_refused( CredentialsNotValidated $e ): AbilityFailure {
		if ( CredentialsNotValidated::MISSING === $e->reason ) {
			$labels = array(
				'credential_id' => __( 'Credential ID', 'affibloom' ),
				'secret'        => __( 'Secret', 'affibloom' ),
				'version'       => __( 'Version', 'affibloom' ),
				'partner_tag'   => __( 'Partner tag', 'affibloom' ),
			);
			$names  = array_map( static fn( string $field ): string => $labels[ $field ] ?? $field, $e->missing );

			/* translators: %s: the empty fields' names, separated by commas. */
			return self::answer( new WP_Error( 'affibloom_amazon_missing', sprintf( __( 'Missing required fields: %s', 'affibloom' ), implode( ', ', $names ) ), array( 'status' => 422 ) ) );
		}

		return self::answer( new WP_Error( 'affibloom_' . $e->reason, Messages::for_reason( $e->reason ), array( 'status' => CredentialsNotValidated::UNAVAILABLE === $e->reason ? 503 : 401 ) ) );
	}
}
