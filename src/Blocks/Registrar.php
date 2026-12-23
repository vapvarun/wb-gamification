<?php
/**
 * Auto-registers wb-gamification blocks from `build/Blocks/*\/block.json`.
 *
 * Phase B of the Wbcom Block Quality Standard migration introduces this
 * registrar so that blocks compiled from `src/Blocks/<slug>/` via
 * `npm run build` are discovered without hand-editing the bootstrap.
 * Hardcoded entries in `WB_Gamification::register_blocks()` shrink as
 * blocks migrate; the Registrar takes ownership of every slug listed
 * under `build/Blocks/`.
 *
 * Capital `Blocks/` is intentional - it matches both the `WBGam\Blocks\`
 * PSR-4 namespace and works on case-sensitive Linux filesystems.
 *
 * @see plans/WBCOM-BLOCK-STANDARD-MIGRATION.md Phase B.6
 *
 * @package WBGam\Blocks
 */

namespace WBGam\Blocks;

defined( 'ABSPATH' ) || exit;
// Silencing convention-driven false positives so Plugin Check signal stays clean:
//   - PrefixAllGlobals.NonPrefixedHooknameFound - plugin uses `wb_gam_*` as its
//     established hook prefix (documented in CLAUDE.md, declared in .phpcs.xml).
//     Plugin Check auto-detects `wb_gamification` from the text-domain header
//     and doesn't share the .phpcs.xml prefix list; hooks like
//     `wb_gam_points_redeemed` are part of the public 1.0 API and can't rename.
//   - PrefixAllGlobals.NonPrefixedFunctionFound - same convention. Helper
//     functions exported under `wb_gam_*` are documented in `src/Extensions/`.
//   - PluginCheck.Security.DirectDB.UnescapedDBParameter +
//     WordPress.DB.PreparedSQL.InterpolatedNotPrepared - this file does custom-
//     table work. Table names are interpolated from `{$wpdb->prefix}` plus
//     literal constants (no user input); user-supplied values pass through
//     `$wpdb->prepare()`. MySQL doesn't allow placeholder table names, so the
//     interpolation is unavoidable.
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound

/**
 * Scans a build directory once per request and registers every block
 * whose `block.json` is present and not already registered.
 */
final class Registrar {

	/**
	 * Block names already registered by the registrar (per-request).
	 *
	 * @var array<int, string>
	 */
	private static $registered = array();

	/**
	 * Absolute path to the build directory containing `Blocks/`.
	 *
	 * @var string
	 */
	private $build_dir;

	/**
	 * Construct the registrar with the directory it should scan.
	 *
	 * The directory is `<build_dir>/Blocks/` to match the PSR-4 layout
	 * - `src/Blocks/<slug>/block.json` compiles to
	 * `build/Blocks/<slug>/block.json`. The path is intentionally
	 * case-sensitive (matters on Linux production filesystems).
	 *
	 * @param string $build_dir Absolute path. Trailing slash optional.
	 */
	public function __construct( string $build_dir ) {
		$this->build_dir = trailingslashit( $build_dir ) . 'Blocks/';
	}

	/**
	 * Hook block registration onto `init` and shared-asset injection
	 * onto `render_block`.
	 */
	public function init(): void {
		add_action( 'init', array( $this, 'register_blocks' ), 20 );
		add_filter( 'render_block', array( $this, 'enqueue_shared_block_assets' ), 10, 2 );
		BlockOutput::boot();
	}

	/**
	 * Just-in-time enqueue the shared `wb-gam-block-card` style on any
	 * wb-gamification/* block render, so the canonical card surface
	 * loads on pages that contain at least one of our blocks without
	 * each block.json having to declare it.
	 *
	 * @param string               $block_content Rendered block markup.
	 * @param array<string, mixed> $block         Parsed block.
	 */
	public function enqueue_shared_block_assets( string $block_content, array $block ): string {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( '' === $name || 0 !== strpos( $name, 'wb-gamification/' ) ) {
			return $block_content;
		}
		foreach ( array( 'wb-gam-block-card', 'wb-gam-device-visibility' ) as $handle ) {
			if ( wp_style_is( $handle, 'registered' ) ) {
				wp_enqueue_style( $handle );
			}
		}
		return $block_content;
	}

	/**
	 * Scan the build directory and register every block.
	 */
	public function register_blocks(): void {
		if ( ! is_dir( $this->build_dir ) ) {
			return;
		}

		$pattern    = $this->build_dir . '*/block.json';
		$manifests  = glob( $pattern );
		if ( ! is_array( $manifests ) || empty( $manifests ) ) {
			return;
		}

		/**
		 * Filter the discovered list of block.json paths before registration.
		 *
		 * @param array<int, string> $manifests Absolute paths to `block.json` files.
		 */
		$manifests = (array) apply_filters( 'wb_gam_block_manifests', $manifests );

		foreach ( $manifests as $manifest ) {
			$this->register_one( (string) $manifest );
		}
	}

	/**
	 * Register a single block by its block.json absolute path.
	 *
	 * @param string $manifest_path Absolute path to a `block.json`.
	 */
	private function register_one( string $manifest_path ): void {
		if ( ! is_readable( $manifest_path ) ) {
			return;
		}

		$json = file_get_contents( $manifest_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( false === $json ) {
			return;
		}

		$data = json_decode( $json, true );
		$name = is_array( $data ) ? (string) ( $data['name'] ?? '' ) : '';

		if ( '' === $name ) {
			return;
		}

		if ( in_array( $name, self::$registered, true ) ) {
			return;
		}

		if ( \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			self::$registered[] = $name;
			return;
		}

		$block_type = register_block_type( dirname( $manifest_path ) );
		self::$registered[] = $name;

		// Deliver JED translations to the block's editor script(s) so the __()
		// calls in edit.js resolve on translated locales. Blocks auto-register
		// their editorScript from block.json, but register_block_type() does not
		// call wp_set_script_translations for the generated handle - without this,
		// every editor string renders English regardless of the active locale.
		// Interactivity view *modules* are intentionally excluded: script modules
		// have no per-handle JED and read their strings from injected state/context.
		if ( $block_type instanceof \WP_Block_Type ) {
			foreach ( array_unique( array_filter( (array) $block_type->editor_script_handles ) ) as $handle ) {
				wp_set_script_translations( (string) $handle, 'wb-gamification', WB_GAM_PATH . 'languages' );
			}

			// Every view script may call `wbGam.onMount()`, and a global is only there if the script
			// that defines it has already run. block.json cannot express that: wp-scripts derives a
			// block's dependencies from its `import`s, and this is a runtime global, not an import --
			// so the generated view.asset.php declares no dependencies at all and WordPress is free to
			// print the two scripts in either order. Get it wrong and the block dies on a TypeError
			// before it renders anything.
			//
			// Declaring the dependency here, once, is what makes the ordering a fact rather than a
			// coincidence. It is added to EVERY view script rather than to a list of the ones that
			// currently use onMount / rest -- a list is not a mechanism, and the next block to need
			// one would be debugged the hard way. Both utilities are small, and only load on pages
			// that render one of our blocks.
			//
			// wb-gam-rest (wbGam.rest()) is the shared fetch + X-WP-Nonce client with the expired-
			// nonce retry path; any view script that talks to our REST API needs it for the same
			// reason it needs wb-gam-mount.
			foreach ( array_unique( array_filter( (array) $block_type->view_script_handles ) ) as $handle ) {
				$script = wp_scripts()->query( (string) $handle, 'registered' );

				if ( ! $script ) {
					continue;
				}

				foreach ( array( 'wb-gam-mount', 'wb-gam-rest' ) as $shared_dep ) {
					if ( ! in_array( $shared_dep, $script->deps, true ) ) {
						$script->deps[] = $shared_dep;
					}
				}
			}
		}
	}

	/**
	 * Test-only helper: clear the per-request registration set.
	 *
	 * @internal
	 */
	public static function reset(): void {
		self::$registered = array();
	}
}
