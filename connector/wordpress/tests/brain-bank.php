<?php
/**
 * Test harness, Brain Bank side of ci.sh. Runs against the Brain Bank found
 * through BRAIN_BANK_PRIVATE (a scratch .env and scratch databases), never the
 * real one.
 *
 *   php brain-bank.php company   a company with a running contract and a switched-on
 *                                connector; prints "<connector id> <secret>"
 *   php brain-bank.php hold      makes the site answer "updating" (as right after a deploy)
 *   php brain-bank.php release   ends it again
 *   php brain-bank.php verify    checks what arrived from the site
 *   php brain-bank.php publish   puts facts of three received products in the public copy (as a
 *                                signed publish batch would); a change batch is prepared
 *   php brain-bank.php change    withdraws one of them and corrects another
 *   php brain-bank.php verify-sync <applied|undone>  checks the latest change batch and the record
 *   php brain-bank.php advisor <on|off>  switches the website advisor on or off for the company
 *   php brain-bank.php verify-advisor    checks the conversation the site relayed (page, turns, enquiry)
 */

use App\Models\Department;
use App\Models\SiteConnector;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( "Usage: php brain-bank.php company|hold|release|verify|publish|change|verify-sync|advisor|verify-advisor\n" );
}
$root = dirname( __DIR__, 3 );
require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php';
$app->make( Illuminate\Contracts\Console\Kernel::class )->bootstrap();

if ( 'production' === app()->environment() || false === strpos( (string) config( 'database.connections.core.database' ), 'e2e' ) ) {
	fwrite( STDERR, "Refused: this harness only runs on a scratch database whose name has e2e in it.\n" );
	exit( 2 );
}

$slug  = 'ci-site';
$saved = storage_path( 'framework/e2e-held-migration.json' );

switch ( $argv[1] ) {
	case 'company':
		$company = Tenant::where( 'slug', $slug )->first();
		if ( ! $company ) {
			$company = Tenant::create( array( 'name' => 'CI Site', 'slug' => $slug ) );
			Department::createDefaults( $company );
			$company->subscriptions()->create( array( 'plan' => 'Standard', 'starts_on' => today()->subMonth(), 'ends_on' => today()->addYear() ) );
		}
		$connector         = SiteConnector::for( $company );
		$secret            = $connector->makeSecret();
		$connector->active = true;
		$connector->save();
		echo $connector->public_id, ' ', $secret, "\n";
		break;

	case 'hold':
		// One migration "not run yet": HoldDuringUpdate answers 503 updating.
		$row = DB::table( 'migrations' )->orderByDesc( 'id' )->first();
		file_put_contents( $saved, json_encode( $row ) );
		DB::table( 'migrations' )->where( 'id', $row->id )->delete();
		@unlink( base_path( 'bootstrap/cache/schema-current' ) ); // phpcs:ignore
		echo "Holding: {$row->migration} looks pending.\n";
		break;

	case 'release':
		$row = json_decode( (string) @file_get_contents( $saved ), true ); // phpcs:ignore
		if ( $row ) {
			DB::table( 'migrations' )->insert( $row );
			unlink( $saved );
		}
		echo "Released.\n";
		break;

	case 'verify':
		$failures = 0;
		$check    = function ( $ok, $label, $detail = '' ) use ( &$failures ) {
			echo ( $ok ? '  ok   ' : '  FAIL ' ), $label, ( ! $ok && '' !== $detail ? ' (' . $detail . ')' : '' ), "\n";
			$failures += $ok ? 0 : 1;
		};
		$company = Tenant::where( 'slug', $slug )->firstOrFail();
		$latest  = DB::table( 'catalog_exports' )->where( 'tenant_id', $company->id )->where( 'status', 'complete' )
			->orderByDesc( 'id' )->get()->unique( 'family_slug' )->keyBy( 'family_slug' );
		$want    = array( 'mount-on-metal-tags' => 225, 'high-temperature-tags' => 18, 'fixed-readers' => 1 );
		foreach ( $want as $family => $count ) {
			$export = $latest->get( $family );
			$check( $export && (int) $export->items_received === $count && '0.5.0' === $export->plugin_version, "$family: $count products received from plugin 0.5.0", $export ? $export->items_received . ' from ' . $export->plugin_version : 'no complete export' );
		}
		$ids      = $latest->pluck( 'id' )->all();
		$statuses = DB::table( 'catalog_items' )->where( 'tenant_id', $company->id )->whereIn( 'catalog_export_id', $ids )->distinct()->pluck( 'status' )->all();
		$check( array( 'publish' ) === array_values( $statuses ), 'only published products arrived (drafts stay on the site)', implode( ',', $statuses ) );
		$leaks = DB::table( 'catalog_item_bodies' )->where( 'tenant_id', $company->id )->where( 'fields', 'like', '%seed-secret-value%' )->count();
		$check( 0 === $leaks, 'no credential-like or "_" plugin meta value arrived', "$leaks products" );
		$kept = DB::table( 'catalog_item_bodies' )->where( 'tenant_id', $company->id )->where( 'fields', 'like', '%operating_temperature%' )->count();
		$check( $kept > 200, 'product meta still arrives', "$kept products" );
		$pages = DB::table( 'catalog_sources' )->where( 'tenant_id', $company->id )->where( 'origin', 'site' )->where( 'kind', 'page' )->where( 'status', 'stored' )->count();
		$check( $pages >= 225, 'product pages sent by the site are stored', "$pages pages" );
		echo $failures ? "$failures check(s) failed.\n" : "Brain Bank received what it should.\n";
		exit( $failures ? 1 : 0 );

	case 'publish':
	case 'change':
		$company = Tenant::where( 'slug', $slug )->firstOrFail();
		$sites   = DB::table( 'catalog_items' )->where( 'tenant_id', $company->id )->whereIn( 'sku', array( 'MOM-2', 'MOM-3', 'MOM-4' ) )
			->orderBy( 'sku' )->distinct()->pluck( 'site_id', 'sku' )->all();
		if ( 3 !== count( $sites ) ) {
			fwrite( STDERR, "The products MOM-2, MOM-3 and MOM-4 have not arrived.\n" );
			exit( 1 );
		}
		$row = function ( $site, $kind, $attribute, $value, $unit = null ) {
			return array( 'site_id' => (int) $site, 'kind' => $kind, 'attribute' => $attribute, 'value' => $value, 'unit' => $unit,
				'batch_number' => 1, 'published_at' => now() );
		};
		if ( 'publish' === $argv[1] ) {
			\App\Publishing\PublicCopy::apply( $company->id, array(
				900001 => $row( $sites['MOM-2'], 'spec', 'Read range', '6', 'm' ),
				900002 => $row( $sites['MOM-2'], 'application', 'Mounting surface', 'metal containers' ),
				900003 => $row( $sites['MOM-3'], 'spec', 'Response time', '<5', 'ms' ),
				900004 => $row( $sites['MOM-4'], 'spec', 'IP rating', 'IP67' ),
			), array(), array( 'batch_number' => 1, 'policy_version' => 1, 'published_at' => now() ) );
		} else {
			// MOM-3 loses its only fact; MOM-4 gets a corrected value.
			\App\Publishing\PublicCopy::apply( $company->id, array( 900004 => $row( $sites['MOM-4'], 'spec', 'IP rating', 'IP68' ) ), array( 900003 ) );
		}
		$ready = \App\Publishing\SiteSync::ready( $company->id );
		echo $ready ? "Change batch {$ready->number} is ready ({$ready->products_set} updated, {$ready->products_cleared} cleared).\n" : "No change batch is ready.\n";
		echo json_encode( $sites ), "\n";
		exit( $ready ? 0 : 1 );

	case 'verify-sync':
		$failures = 0;
		$check    = function ( $ok, $label, $detail = '' ) use ( &$failures ) {
			echo ( $ok ? '  ok   ' : '  FAIL ' ), $label, ( ! $ok && '' !== $detail ? ' (' . $detail . ')' : '' ), "\n";
			$failures += $ok ? 0 : 1;
		};
		$company = Tenant::where( 'slug', $slug )->firstOrFail();
		$want    = isset( $argv[2] ) ? $argv[2] : 'applied';
		$batch   = \App\Models\SiteBatch::where( 'tenant_id', $company->id )->whereIn( 'status', array( 'applied', 'undone' ) )->orderByDesc( 'updated_at' )->orderByDesc( 'id' )->first();
		$check( $batch && $want === $batch->status && 'admin' === ( 'undone' === $want ? $batch->undo_user : $batch->site_user ) && '0.5.0' === $batch->plugin_version,
			"the latest change batch is $want on the site by admin with plugin 0.5.0", $batch ? "{$batch->number} {$batch->status} {$batch->site_user} {$batch->plugin_version}" : 'none' );
		$record = DB::table( 'site_products' )->where( 'tenant_id', $company->id )->where( 'missing', false )->orderBy( 'site_id' )->get()
			->map( fn ( $p ) => implode( ', ', array_map( fn ( $f ) => $f['attribute'] . ': ' . $f['value'], json_decode( $p->facts, true ) ) ) )->all();
		echo '  record: ', json_encode( $record ), "\n";
		$expect = isset( $argv[3] ) ? json_decode( $argv[3], true ) : null;
		if ( is_array( $expect ) ) {
			$check( array_values( $expect ) === array_values( $record ), 'Brain Bank records what the site shows', json_encode( $record ) );
		}
		echo $failures ? "$failures check(s) failed.\n" : "Brain Bank's record matches.\n";
		exit( $failures ? 1 : 0 );

	case 'advisor':
		$company = Tenant::where( 'slug', $slug )->firstOrFail();
		\App\Publishing\PublicCopy::db()->table( 'advisor_settings' )->updateOrInsert(
			array( 'tenant_id' => $company->id ),
			array( 'enabled' => 'on' === ( isset( $argv[2] ) ? $argv[2] : 'on' ), 'conversation_turns' => 12, 'daily_turns' => 300, 'daily_spend' => 5, 'retention_days' => 90, 'created_at' => now(), 'updated_at' => now() )
		);
		echo 'Advisor ', isset( $argv[2] ) ? $argv[2] : 'on', ".\n";
		break;

	case 'verify-advisor':
		$failures = 0;
		$check    = function ( $ok, $label, $detail = '' ) use ( &$failures ) {
			echo ( $ok ? '  ok   ' : '  FAIL ' ), $label, ( ! $ok && '' !== $detail ? ' (' . $detail . ')' : '' ), "\n";
			$failures += $ok ? 0 : 1;
		};
		$company = Tenant::where( 'slug', $slug )->firstOrFail();
		$c       = \App\Models\AdvisorConversation::where( 'tenant_id', $company->id )->orderByDesc( 'id' )->first();
		$check( null !== $c, 'the site relayed a conversation' );
		if ( $c ) {
			$questions = \App\Models\AdvisorMessage::where( 'conversation_id', $c->id )->orderBy( 'turn' )->pluck( 'question' )->all();
			$check( 2 === $c->turns && 2 === count( $questions ), 'two questions, both stored', json_encode( $questions ) );
			$check( null !== $c->page && false === strpos( $c->page, '?' ) && false !== strpos( $c->page, '/tags/' ), 'the page is stored without its query', (string) $c->page );
			$check( 1 === preg_match( '/^[a-f0-9]{64}$/', $c->visitor ), 'the visitor is a keyed hash' );
			$check( null !== $c->lead_at, 'the site\'s sent form made it an enquiry' );
			$check( 'price' === $c->handoff_reason, 'a price question offered the team', (string) $c->handoff_reason );
			$rated = \App\Models\AdvisorMessage::where( 'conversation_id', $c->id )->where( 'turn', 1 )->value( 'rating' );
			$check( 'down' === $rated, 'the rating arrived', (string) $rated );
		}
		echo $failures ? "$failures check(s) failed.\n" : "Brain Bank's advisor record matches.\n";
		exit( $failures ? 1 : 0 );

	default:
		exit( "Unknown command.\n" );
}
