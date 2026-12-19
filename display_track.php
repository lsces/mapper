<?php
/**
 * display_track - draw one GPS track on a Leaflet map: the thinned GeoJSON line stored in a TRACK xref row (health's
 * import/ImportTrack.php describes the row), reached from the Extras tab of the day it belongs to.
 *
 * Access is the row's own: the owning content item's view permission, then the xref row's visibility for this
 * viewer (the same check the day page uses for its rows). A row that does not exist and one this viewer may not
 * see give the same answer. No mapper permission is needed, since the track is not a mapper item.
 *
 * `&raw=1` draws the full-resolution track from the raw location file instead of the stored thinned line (health's
 * healthTrackRawFeature(); the "Full detail" link is only offered when health is active). A missing raw file keeps the
 * thinned line and says so.
 *
 * Tiles come from the `mapper_track_tiles` setting, a host-relative XYZ URL (default: the GB OpenStreetMap
 * carto layer, `/tiles/osmcarto-gb/{z}/{x}/{y}.png`), the same kind of URL display_map2.php gives Leaflet.
 *
 * @package mapper
 * @subpackage functions
 */

require_once( '../kernel/includes/setup_inc.php' );
use Bitweaver\KernelTools;
use Bitweaver\HttpStatusCodes;
use Bitweaver\Liberty\LibertyBase;

global $gBitSystem, $gBitSmarty, $gBitDb;

$gBitSystem->verifyPackage( 'mapper' );

$xrefId = !empty( $_GET['xref_id'] ) && ctype_digit( (string)$_GET['xref_id'] ) ? (int)$_GET['xref_id'] : 0;
$row    = $xrefId ? $gBitDb->getRow(
	"SELECT `content_id`, `xkey`, `xkey_ext`, `start_date`, `data` FROM `".BIT_DB_PREFIX."liberty_xref` WHERE `xref_id` = ? AND `item` = 'TRACK'",
	[ $xrefId ]
) : null;

$owner = $row ? LibertyBase::getLibertyObject( (int)$row['content_id'] ) : null;
if( $owner ) {
	$owner->verifyViewPermission();
}
$geo = ( $owner && $owner->isXrefRowVisible( $xrefId ) ) ? json_decode( (string)$row['data'], true ) : null;
if( empty( $geo['geometry']['coordinates'] ) ) {
	$gBitSystem->fatalError( KernelTools::tra( 'The requested track could not be found' ), null, null, HttpStatusCodes::HTTP_NOT_FOUND );
}

$canRaw = $gBitSystem->isPackageActive( 'health' );
$rawMissing = false;
if( $canRaw && !empty( $_GET['raw'] ) ) {
	require_once( HEALTH_PKG_PATH.'import/ImportTrack.php' );
	$full = healthTrackRawFeature( (string)$row['xkey'] );
	if( $full ) {
		$geo = $full;
	} else {
		$rawMissing = true;
	}
}
$isRaw = $canRaw && !empty( $_GET['raw'] ) && !$rawMissing;

$summary = json_decode( (string)$row['xkey_ext'], true ) ?: [];
$start   = (int)$row['start_date'];
$text    = sprintf( '%.2f km', ( $summary['distance_m'] ?? 0 ) / 1000 );
if( !empty( $summary['duration_min'] ) ) {
	$text .= ', '.$summary['duration_min'].' '.KernelTools::tra( 'mins' );
}

$tileUrl = trim( (string)$gBitSystem->getConfig( 'mapper_track_tiles', '' ) ) ?: '/tiles/osmcarto-gb/{z}/{x}/{y}.png';

$gBitSystem->setBrowserTitle( KernelTools::tra( 'Track' ) );
$gBitSmarty->assign( 'trackStart', $start );
$gBitSmarty->assign( 'trackSummary', $text );
$gBitSmarty->assign( 'trackTiles', $tileUrl );
$gBitSmarty->assign( 'trackCanRaw', $canRaw );
$gBitSmarty->assign( 'trackIsRaw', $isRaw );
$gBitSmarty->assign( 'trackRawMissing', $rawMissing );
$gBitSmarty->assign( 'trackUrl', MAPPER_PKG_URL.'display_track.php?xref_id='.$xrefId );
$gBitSmarty->assign( 'trackBackUrl', $owner->getDisplayUrl() );
$gBitSmarty->assign( 'trackJson', json_encode( $geo, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) );

$gBitSystem->display( 'bitpackage:mapper/center_view_track.tpl', NULL, array( 'display_mode' => 'display' ));
