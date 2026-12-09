<?php
/**
* @package mapper
* @author lsces <lester@lsces.co.uk>
* @version $Revision$
*/
namespace Bitweaver\Mapper;

use Bitweaver\Liberty\LibertyMime;

/**
* @package mapper
*/
class BitMapper extends LibertyMime
{
	var $mSettings;

	function __construct()
	{
		parent::__construct();
		$this->loadSettings();
	}

	function loadSettings() {
		global $gBitSystem;
		$this->mSettings = $this->getDefaultSettings();
		foreach( array_keys( $this->mSettings ) as $key ) {
			$keyPref = $gBitSystem->getConfig( $key, NULL );
			if( !empty( $keyPref ) ) {
				$this->mSettings[$key] = $keyPref;
			}
		}
	}

	/**
	 * Store the settings from the admin form, one kernel_config row each. A blank value, or one equal
	 * to its default, is not kept, so clearing a field puts it back to the default.
	 * Each row is written on its own with storeConfig(). It must NOT wipe the package's whole config
	 * (expungePackageConfig()), which would also delete the package_mapper active flag, the package
	 * version and the menu settings, all of which are kernel_config rows with package = 'mapper'.
	 */
	function storeSettings( &$pParamHash ) {
		global $gBitSystem;
		$defaults = $this->getDefaultSettings();
		$get = fn( $pKey ) => is_string( $pParamHash[$pKey] ?? null ) ? trim( $pParamHash[$pKey] ) : '';
		$posted = [
			'font'      => $get( 'font' ),
			'maps_dir'  => self::cleanFolder( $get( 'maps_dir' ) ),
			'autotrack' => !empty( $pParamHash['autotrack'] ) ? 'on' : '',
		];
		foreach( $posted as $key => $value ) {
			$keep = ( $value !== '' && $value != $defaults[$key] ) ? $value : '';
			$gBitSystem->storeConfig( $key, $keep, MAPPER_PKG_NAME );
			$this->mSettings[$key] = ( $keep !== '' ) ? $keep : $defaults[$key];
		}
	}


	/**
	 * Folder settings name a folder inside the site's storage, never a filesystem path: the same stored
	 * value then works wherever the database is copied, and each machine points a link at its own disk.
	 */
	public static function cleanFolder( string $pFolder ): string {
		$folder = trim( trim( $pFolder ), '/' );
		return array_intersect( explode( '/', $folder ), [ '.', '..' ] ) ? '' : $folder;
	}

	/** The maps folder as a filesystem path, '' when the site has none set. */
	public static function mapsDir(): string {
		global $gBitSystem;
		$folder = self::cleanFolder( (string)$gBitSystem->getConfig( 'maps_dir', '' ) );
		return $folder !== '' ? STORAGE_PKG_PATH.$folder : '';
	}

	/**
	 * A file that sits in a map's own folder, such as the *_gdalwms.xml tile connector its mapfile names
	 * in DATA: reached through the storage/mapper/<folder> link, else the maps folder. Null when the
	 * folder or the file is not there. $pFile is a plain file name, never a path.
	 */
	public static function folderFile( string $pFolder, string $pFile ): ?string {
		if( !preg_match( '/^[A-Za-z0-9._-]+$/', $pFolder ) || !preg_match( '/^[A-Za-z0-9._-]+$/', $pFile ) ) {
			return null;
		}
		$maps = self::mapsDir();
		foreach( [ STORAGE_PKG_PATH.'mapper/'.$pFolder, $maps !== '' ? $maps.'/'.$pFolder : '' ] as $dir ) {
			if( $dir !== '' && is_file( $dir.'/'.$pFile ) ) {
				return $dir.'/'.$pFile;
			}
		}
		return null;
	}

	/**
	 * Where one map's on-demand tiles are cached: in the map's own folder, reached through its
	 * storage/mapper link or the maps folder. A map with neither is cached under storage/mapper/_tiles,
	 * so that no new folders appear among the maps.
	 */
	public static function tileCacheDir( string $pFolder, string $pName ): string {
		if( $pFolder !== '' && is_dir( STORAGE_PKG_PATH.'mapper/'.$pFolder ) ) {
			return STORAGE_PKG_PATH.'mapper/'.$pFolder.'/tiles';
		}
		$name = $pFolder !== '' ? $pFolder : $pName;
		$maps = self::mapsDir();
		return $maps !== '' && is_dir( $maps.'/'.$name ) ? $maps.'/'.$name.'/tiles' : STORAGE_PKG_PATH.'mapper/_tiles/'.$name;
	}

	function getDefaultSettings() {
		return( array(	"font" => "LuxiSerif.afm",
						"autotrack" => 'off',
						// folder inside storage of per-map subfolders (<name>/<name>.map) that load_map.php scans.
						// Empty means the page is off until a site sets its own - a wider default
						// would expose whatever the host happens to have mounted.
						"maps_dir" => ''
			) );
	}
}
?>
