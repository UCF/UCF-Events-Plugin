<?php
/**
 * What every UCF component plugin needs: block registration, the token stylesheet, and the
 * UCF inserter category.
 *
 * CONTEXT: the build copies this file into each plugin as build/shared.php, so every plugin
 * ships complete on its own. A site with two of them active loads it twice; each function is
 * declared only if no copy has declared it yet, so the second load declares nothing.
 *
 * FIX: each function sits inside its own `function_exists()` check. An early `return` when the
 * function existed did not work: PHP declares a file's top-level functions as it compiles the
 * file, before any line runs, so activating a second plugin was a fatal error ("Cannot
 * redeclare ucf_components_register_plugin()"). scripts/shared-php.test.mjs loads two copies.
 *
 * WHY functions take the plugin's paths instead of reading __DIR__: one copy serves every
 * plugin that is active, so it cannot assume whose build folder it sits in.
 *
 * SYNC: two plugins built from different versions of this repo share whichever copy loads
 * first. Keep changes here backward compatible, or release every plugin together.
 *
 * @package ucf-components
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'ucf_components_claim' ) ) {
	/**
	 * Claim a plugin's name for this copy of it. False when another copy already has it.
	 *
	 * WHY: a plugin can be active twice, in its release repo's folder and as a standalone zip
	 * (`npm run release:temp`). The second copy skips itself and tells admins instead of
	 * redeclaring the first copy's functions, a fatal error.
	 *
	 * @param string $plugin The plugin's name, its folder under plugins/ in this repo.
	 * @param string $file   The plugin's main file, __FILE__.
	 * @return bool Whether this copy should load.
	 */
	function ucf_components_claim( $plugin, $file ) {
		static $claimed = array();

		if ( ! isset( $claimed[ $plugin ] ) ) {
			$claimed[ $plugin ] = $file;
			return true;
		}

		$running = $claimed[ $plugin ];
		add_action(
			'admin_notices',
			static function () use ( $plugin, $running, $file ) {
				if ( ! current_user_can( 'activate_plugins' ) ) {
					return;
				}
				printf(
					'<div class="notice notice-warning"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: 1: plugin name, 2: the copy that runs, 3: the copy skipped. */
							__( '%1$s is active twice. Running %2$s; skipped %3$s. Deactivate one of them.', 'ucf-components' ),
							$plugin,
							plugin_basename( $running ),
							plugin_basename( $file )
						)
					)
				);
			}
		);
		return false;
	}
}

if ( ! function_exists( 'ucf_components_register_plugin' ) ) {
	/**
	 * Register every block in a plugin's build folder and load what they share.
	 *
	 * WHY discovered rather than listed: plugin.json already decides what is in the build, so the
	 * PHP registers whatever the build holds.
	 *
	 * @param string $build_dir Absolute path to the plugin's build/ folder.
	 * @param string $build_url URL of the same folder.
	 * @return void
	 */
	function ucf_components_register_plugin( $build_dir, $build_url ) {
		add_action(
			'init',
			static function () use ( $build_dir ) {
				foreach ( (array) glob( $build_dir . '/*/block.json' ) as $manifest ) {
					register_block_type( dirname( $manifest ) );
				}
			}
		);

		// Each block's description ends, after a blank line, with the plugin that loaded it and
		// the library it was built from. WHY at runtime: a released copy runs inside another plugin.
		add_filter(
			'block_type_metadata_settings',
			static function ( $settings, $metadata ) use ( $build_dir ) {
				$file = isset( $metadata['file'] ) ? wp_normalize_path( $metadata['file'] ) : '';
				if ( ! str_starts_with( $file, wp_normalize_path( $build_dir ) . '/' ) ) {
					return $settings;
				}

				$plugin  = ucf_components_plugin_data( $build_dir );
				$library = wp_json_file_decode( $build_dir . '/library.json', array( 'associative' => true ) );
				$lines   = array_filter(
					array(
						trim( $plugin['name'] . ' ' . $plugin['version'] ),
						is_array( $library ) ? trim( ( $library['name'] ?? '' ) . ' ' . ( $library['version'] ?? '' ) ) : '',
					)
				);
				if ( $lines ) {
					$settings['description'] = trim( ( $settings['description'] ?? '' ) . "\n\n" . implode( "\n", $lines ) );
				}
				return $settings;
			},
			10,
			2
		);

		add_action(
			'enqueue_block_editor_assets',
			static function () {
				// FIX: the block card prints its description as plain text, which collapses the
				// line breaks before the plugin's name. UPSTREAM: BlockCard in @wordpress/block-editor.
				if ( ! wp_style_is( 'ucf-components-block-card' ) ) {
					wp_register_style( 'ucf-components-block-card', false, array(), '1' );
					wp_enqueue_style( 'ucf-components-block-card' );
					wp_add_inline_style( 'ucf-components-block-card', '.block-editor-block-card__description{white-space:pre-line}' );
				}
			}
		);

		add_action(
			'enqueue_block_assets',
			static function () use ( $build_dir, $build_url ) {
				// The library's one stylesheet for WordPress: tokens pointing at the theme's
				// presets, and the component layer (`.ucf-c`, `.ucf-c-panel`), which reads the
				// theme's roles and never sets them.
				// WHY one handle for every plugin: wp_enqueue_style() ignores a second
				// enqueue of the same handle, so it loads once however many plugins are active.
				// UPSTREAM: enqueue_block_assets reaches the editor canvas iframe as well as
				// the front end; wp_enqueue_scripts never reaches the iframe.
				wp_enqueue_style(
					'ucf-components-base',
					$build_url . '/base.css',
					array(),
					(string) filemtime( $build_dir . '/base.css' )
				);

				// Our blocks' text fields, made to look like the text they edit. Editor only.
				// WHY is_admin(): this hook also runs on the front end, which has no fields.
				if ( is_admin() ) {
					wp_enqueue_style(
						'ucf-components-editor',
						$build_url . '/editor.css',
						array(),
						(string) filemtime( $build_dir . '/editor.css' )
					);
				}
			}
		);

		if ( ! has_filter( 'block_categories_all', 'ucf_components_block_category' ) ) {
			add_filter( 'block_categories_all', 'ucf_components_block_category' );
		}
	}
}

if ( ! function_exists( 'ucf_components_plugin_data' ) ) {
	/**
	 * The WordPress plugin a build folder sits in: its top folder's Plugin Name and Version.
	 *
	 * WHY the top folder: a released build sits in another plugin's subfolder
	 * (UCF-Events-Plugin/blocks/build), and that plugin is the one a site has installed.
	 *
	 * @param string $build_dir Absolute path to a plugin's build/ folder.
	 * @return array{name: string, version: string} Each '' when there is none.
	 */
	function ucf_components_plugin_data( $build_dir ) {
		static $found = array();

		if ( ! isset( $found[ $build_dir ] ) ) {
			$found[ $build_dir ] = array(
				'name'    => '',
				'version' => '',
			);
			$folder              = strtok( plugin_basename( $build_dir ), '/' );
			foreach ( (array) glob( WP_PLUGIN_DIR . '/' . $folder . '/*.php' ) as $file ) {
				$data = get_file_data(
					$file,
					array(
						'name'    => 'Plugin Name',
						'version' => 'Version',
					)
				);
				if ( '' !== $data['name'] ) {
					$found[ $build_dir ] = $data;
					break;
				}
			}
		}
		return $found[ $build_dir ];
	}
}

if ( ! function_exists( 'ucf_components_block_category' ) ) {
	/**
	 * Add the UCF inserter categories, one per kind of block, as Storybook groups them: UCF
	 * Content, UCF Live and UCF Interactive. Each is added unless something already has, and
	 * all three go first.
	 *
	 * SYNC: the kinds in docs/architecture.md, "Three kinds of component", CATEGORY_OF in
	 * core/hosts/wordpress/kind.ts, and Storybook's groups (.storybook/preview.ts). blocks.test.tsx
	 * checks each block is in its kind's category.
	 * UPSTREAM: an older copy of this file, loaded first, has no UCF Live; WordPress then lists
	 * a live block under no category (a console warning, not an error). Release the plugins
	 * together.
	 * WHY not the theme's `ucf` category: the theme fills it with its patterns; our blocks are
	 * easier to find grouped by kind on their own.
	 *
	 * @param array<int, array<string, mixed>> $categories Registered categories.
	 * @return array<int, array<string, mixed>> Categories, with UCF's first.
	 */
	function ucf_components_block_category( $categories ) {
		$slugs = array_column( $categories, 'slug' );
		$ours  = array();
		foreach (
			array(
				'ucf-content'     => __( 'UCF Content', 'ucf-components' ),
				'ucf-live'        => __( 'UCF Live', 'ucf-components' ),
				'ucf-interactive' => __( 'UCF Interactive', 'ucf-components' ),
			) as $slug => $title
		) {
			if ( ! in_array( $slug, $slugs, true ) ) {
				$ours[] = array(
					'slug'  => $slug,
					'title' => $title,
					'icon'  => null,
				);
			}
		}

		return array_merge( $ours, $categories );
	}
}
