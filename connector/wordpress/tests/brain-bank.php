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
 */

use App\Models\Department;
use App\Models\SiteConnector;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

if ( PHP_SAPI !== 'cli' || empty( $argv[1] ) ) {
	exit( "Usage: php brain-bank.php company|hold|release|verify\n" );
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
			$check( $export && (int) $export->items_received === $count && '0.3.0' === $export->plugin_version, "$family: $count products received from plugin 0.3.0", $export ? $export->items_received . ' from ' . $export->plugin_version : 'no complete export' );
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

	default:
		exit( "Unknown command.\n" );
}
