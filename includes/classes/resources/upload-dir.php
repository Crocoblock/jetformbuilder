<?php


namespace Jet_Form_Builder\Classes\Resources;

use Jet_Form_Builder\Live_Form;

// If this file is called directly, abort.
if ( ! defined( 'WPINC' ) ) {
	die;
}

class Upload_Dir {

	/**
	 * Change upload directory for JetEngine uploads
	 *
	 * @param  [type] $pathdata [description]
	 *
	 * @return [type]           [description]
	 */
	public static function apply_upload_dir( $pathdata ) {
		// jet-form-builder
		$base = static::upload_base();

		// user-based dynamic dirname
		$dir = static::get_upload_dir();

		if ( empty( $pathdata['subdir'] ) ) {
			$path = $pathdata['path'] . '/' . $base;

			$pathdata['subdir'] = '/' . $base . '/' . $dir;
			$pathdata['path']   = $pathdata['path'] . $pathdata['subdir'];
			$pathdata['url']    = $pathdata['url'] . $pathdata['subdir'];
		} else {
			$path = $pathdata['basedir'] . '/' . $base;

			$pathdata['subdir'] = '/' . $base . '/' . $dir . $pathdata['subdir'];
			$pathdata['path']   = $pathdata['basedir'] . $pathdata['subdir'];
			$pathdata['url']    = $pathdata['baseurl'] . $pathdata['subdir'];
		}
		self::create_index( $path );
		self::create_index( $pathdata['path'] );

		self::create_htaccess( $path );

		return apply_filters(
			'jet-form-builder/file-upload/upload-dir',
			$pathdata,
			jet_fb_context()->get_request()
		);
	}

	public static function apply_temp_dir( $pathdata ) {
		// jet-form-builder
		$base = static::upload_base();

		$pathdata['subdir'] = '/' . $base . '/temp';
		$pathdata['path']   = $pathdata['path'] . $pathdata['subdir'];
		$pathdata['url']    = $pathdata['url'] . $pathdata['subdir'];

		return $pathdata;
	}

	/**
	 * Returns upload subdirectory
	 *
	 * @return [type] [description]
	 */
	public static function get_upload_dir() {
		$user_id       = get_current_user_id();
		$user_dir_name = md5( $user_id . Live_Form::instance()->form_id );

		return apply_filters( 'jet-form-builder/file-upload/user-dir-name', $user_dir_name );
	}

	/**
	 * Returns upload base directory
	 *
	 * @return [type] [description]
	 */
	public static function upload_base() {
		return apply_filters( 'jet-form-builder/file-upload/dir', 'jet-form-builder' );
	}

	public static function create_index( $path ) {
		if ( ! is_dir( $path ) ) {
			return false;
		}

		$path  = trailingslashit( $path ) . 'index.html';
		$index = wp_normalize_path( $path );

		if ( file_exists( $index ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions
		return file_put_contents( $index, '' );
	}

	public static function create_htaccess( $path ) {
		if ( ! is_dir( $path ) ) {
			return false;
		}

		$content = apply_filters(
			'jet-form-builder/file-upload/htaccess-content',
			self::htaccess_content()
		);

		if ( ! $content ) {
			return false;
		}

		$path  = trailingslashit( $path ) . '.htaccess';
		$index = wp_normalize_path( $path );

		if ( file_exists( $index ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions
		return file_put_contents( $index, $content );
	}

	public static function htaccess_path(): string {
		$uploads = wp_upload_dir( null, false );

		return trailingslashit( $uploads['basedir'] ) . static::upload_base() . '/.htaccess';
	}

	public static function current_htaccess_content(): string {
		$path = static::htaccess_path();
		if ( is_file( $path ) && is_readable( $path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions
			$content = file_get_contents( $path );
			if ( false !== $content ) {
				return $content;
			}
		}

		return static::default_htaccess_content();
	}

	public static function write_htaccess( string $content ): bool {
		$path = static::htaccess_path();
		if ( is_link( $path ) || ! wp_mkdir_p( dirname( $path ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions
		return strlen( $content ) === file_put_contents( $path, $content, LOCK_EX );
	}

	public static function default_htaccess_content(): string {
		return self::htaccess_content();
	}

	protected static function htaccess_content(): string {
		return '
# Disable directory browsing 
Options -Indexes

# Hide the contents of directories
IndexIgnore *

<IfModule mod_headers.c>
	Header set X-Robots-Tag "noindex, nofollow"
</IfModule>
';
	}

}
