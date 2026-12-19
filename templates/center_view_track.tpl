<link rel="stylesheet" href="{$smarty.const.MAPPER_PKG_URL}styles/leaflet.css">
<style type="text/css">
#leafletTrack { height: 75vh; width: 100%; }
</style>

<div class="display map">
	<div class="header">
		<a class="btn btn-default btn-sm pull-right" href="{$trackBackUrl|escape}">{tr}Back to day{/tr}</a>
		<h1>{tr}Track{/tr} - {$trackStart|bit_short_datetime}</h1>
		<p>{$trackSummary|escape}
			{if $trackCanRaw}
				&nbsp;{if $trackIsRaw}<a href="{$trackUrl|escape}">{tr}Show the thinned track{/tr}</a>{else}<a href="{$trackUrl|escape}&amp;raw=1">{tr}Full detail{/tr}</a>{/if}
			{/if}
			{if $trackRawMissing}<em>&nbsp;{tr}The raw file is not available, showing the thinned track.{/tr}</em>{/if}
		</p>
	</div>
	<div id="leafletTrack"></div>
</div>

<script src="{$smarty.const.MAPPER_PKG_URL}scripts/leaflet.js"></script>
<script>
	var track = {$trackJson nofilter};
	var coords = track.geometry.coordinates;   // [lon, lat, alt]
	var times = ( track.properties && track.properties.times ) || [];
	var gap = 60;                              // seconds between stored points that count as a pause

	var map = L.map( "leafletTrack" );
	L.tileLayer( {$trackTiles|json_encode nofilter}, { minZoom: 1, maxZoom: 18, attribution: "OSM contributors" } ).addTo( map );

	// one solid line per run of points: a pause of a minute or more between stored points starts a fresh run;
	// the jump across a pause is a thin dashed line so it is not mistaken for ground covered.
	var run = [], runs = [], jumps = [];
	coords.forEach( function( c, i ) {
		var pt = [ c[1], c[0] ];
		var pause = i > 0 && ( times[i] - times[i - 1] ) >= gap;
		if( pause && run.length ) {
			jumps.push( [ run[run.length - 1], pt ] );
			runs.push( run );
			run = [];
		}
		run.push( pt );
	} );
	runs.push( run );

	var bounds = L.latLngBounds( [] );
	jumps.forEach( function( j ) { L.polyline( j, { color: "#666", weight: 2, dashArray: "4 6" } ).addTo( map ); } );
	runs.forEach( function( r ) { bounds.extend( L.polyline( r, { color: "#d2232a", weight: 4 } ).addTo( map ).getBounds() ); } );

	var first = coords[0], last = coords[coords.length - 1];
	L.circleMarker( [ first[1], first[0] ], { radius: 7, color: "#fff", weight: 2, fillColor: "#2a8a2a", fillOpacity: 1 } ).addTo( map ).bindTooltip( "{tr}Start{/tr}" );
	L.circleMarker( [ last[1], last[0] ], { radius: 7, color: "#fff", weight: 2, fillColor: "#222", fillOpacity: 1 } ).addTo( map ).bindTooltip( "{tr}End{/tr}" );

	map.fitBounds( bounds.pad( 0.1 ) );
</script>
