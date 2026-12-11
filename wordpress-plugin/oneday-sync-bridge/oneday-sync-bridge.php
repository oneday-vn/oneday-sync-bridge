<?php
/**
 * Plugin Name: OneDay Sync Bridge
 * Plugin URI: https://oneday.vn/ai-skills-plugins/
 * Description: Secure REST API bridge for syncing local WordPress theme files, uploads, llms.txt, and SEO/GEO content to a live WordPress site via CLI or MCP Server.
 * Version: 1.0.0
 * Author: OneDay Software
 * Author URI: https://oneday.vn/
 * License: MIT
 * Requires PHP: 7.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'OD_SYNC_OPTION_TOKEN', 'oneday_sync_bridge_token' );

register_activation_hook( __FILE__, 'od_sync_bridge_activate' );
function od_sync_bridge_activate() {
	if ( ! get_option( OD_SYNC_OPTION_TOKEN ) ) {
		update_option( OD_SYNC_OPTION_TOKEN, bin2hex( random_bytes( 32 ) ), false );
	}
}

add_action( 'admin_menu', function () {
	add_options_page(
		'OneDay Sync Bridge',
		'OneDay Sync',
		'manage_options',
		'oneday-sync-bridge',
		'od_sync_bridge_settings_page'
	);
} );

function od_sync_bridge_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( isset( $_POST['od_regen_token'] ) && check_admin_referer( 'od_sync_regen' ) ) {
		update_option( OD_SYNC_OPTION_TOKEN, bin2hex( random_bytes( 32 ) ), false );
		echo '<div class="notice notice-success"><p>Generated a new Sync Token.</p></div>';
	}
	$token = get_option( OD_SYNC_OPTION_TOKEN );
	if ( ! $token ) {
		$token = bin2hex( random_bytes( 32 ) );
		update_option( OD_SYNC_OPTION_TOKEN, $token, false );
	}
	?>
	<div class="wrap">
		<h1>OneDay Sync Bridge</h1>
		<p>Use the credentials below in your local <code>.oneday_sync.json</code> file or MCP Server configuration:</p>
		<table class="form-table">
			<tr>
				<th>Site URL</th>
				<td><code><?php echo esc_html( home_url( '/' ) ); ?></code></td>
			</tr>
			<tr>
				<th>Active Theme Slug</th>
				<td><code><?php echo esc_html( get_stylesheet() ); ?></code></td>
			</tr>
			<tr>
				<th>Sync Secret Token</th>
				<td><input type="text" readonly class="large-text code" value="<?php echo esc_attr( $token ); ?>" onclick="this.select();" /></td>
			</tr>
		</table>
		<form method="post">
			<?php wp_nonce_field( 'od_sync_regen' ); ?>
			<p><button type="submit" name="od_regen_token" class="button button-secondary">Regenerate Token</button></p>
		</form>
	</div>
	<?php
}

function od_sync_verify_auth( WP_REST_Request $request ) {
	$token = get_option( OD_SYNC_OPTION_TOKEN );
	if ( empty( $token ) ) {
		return new WP_Error( 'od_no_token', 'Sync token not initialized.', array( 'status' => 403 ) );
	}
	$auth = $request->get_header( 'authorization' );
	if ( ! $auth && isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		$auth = sanitize_text_field( wp_unslash( $_SERVER['HTTP_AUTHORIZATION'] ) );
	}
	if ( ! $auth && isset( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) ) {
		$auth = sanitize_text_field( wp_unslash( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ) );
	}
	$provided = '';
	if ( is_string( $auth ) && stripos( $auth, 'Bearer ' ) === 0 ) {
		$provided = trim( substr( $auth, 7 ) );
	} elseif ( $request->get_header( 'x-oneday-token' ) ) {
		$provided = trim( $request->get_header( 'x-oneday-token' ) );
	}
	if ( empty( $provided ) || ! hash_equals( $token, $provided ) ) {
		return new WP_Error( 'od_unauthorized', 'Invalid sync token.', array( 'status' => 401 ) );
	}
	return true;
}

function od_sync_is_allowed_rel_path( $rel ) {
	$rel = ltrim( str_replace( '\\', '/', $rel ), '/' );
	if ( $rel === '' || strpos( $rel, '..' ) !== false || strpos( $rel, "\0" ) !== false ) {
		return false;
	}
	$exact_root = array( 'llms.txt', 'llms-full.txt', 'manifest.json' );
	if ( in_array( $rel, $exact_root, true ) ) {
		return $rel;
	}
	$active_theme     = get_stylesheet();
	$year_prefix      = 'wp-content/uploads/' . gmdate( 'Y' ) . '/';
	$next_year_prefix = 'wp-content/uploads/' . ( (int) gmdate( 'Y' ) + 1 ) . '/';
	$allowed_prefixes = array(
		'wp-content/themes/' . $active_theme . '/',
		$year_prefix,
		$next_year_prefix,
	);
	foreach ( $allowed_prefixes as $prefix ) {
		if ( strpos( $rel, $prefix ) === 0 ) {
			return $rel;
		}
	}
	return false;
}

add_action( 'rest_api_init', function () {
	register_rest_route( 'oneday-sync/v1', '/status', array(
		'methods'             => 'GET',
		'permission_callback' => 'od_sync_verify_auth',
		'callback'            => 'od_sync_handle_status',
	) );
	register_rest_route( 'oneday-sync/v1', '/file', array(
		'methods'             => 'POST',
		'permission_callback' => 'od_sync_verify_auth',
		'callback'            => 'od_sync_handle_file',
	) );
	register_rest_route( 'oneday-sync/v1', '/content', array(
		'methods'             => 'POST',
		'permission_callback' => 'od_sync_verify_auth',
		'callback'            => 'od_sync_handle_content',
	) );
	register_rest_route( 'oneday-sync/v1', '/flush', array(
		'methods'             => 'POST',
		'permission_callback' => 'od_sync_verify_auth',
		'callback'            => 'od_sync_handle_flush',
	) );
} );

function od_sync_handle_status() {
	$theme_dir    = get_stylesheet_directory();
	$theme_slug   = get_stylesheet();
	$hashes       = array();
	if ( is_dir( $theme_dir ) ) {
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $theme_dir, FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $it as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$abs = str_replace( '\\', '/', $file->getPathname() );
			$rel = 'wp-content/themes/' . $theme_slug . '/' . ltrim( substr( $abs, strlen( str_replace( '\\', '/', $theme_dir ) ) ), '/' );
			$hashes[ $rel ] = md5_file( $abs );
		}
	}
	foreach ( array( 'llms.txt', 'llms-full.txt', 'manifest.json' ) as $rf ) {
		$full = ABSPATH . $rf;
		if ( is_file( $full ) ) {
			$hashes[ $rf ] = md5_file( $full );
		}
	}
	return rest_ensure_response( array(
		'ok'          => true,
		'php_version' => PHP_VERSION,
		'wp_version'  => get_bloginfo( 'version' ),
		'home_url'    => home_url( '/' ),
		'theme_slug'  => $theme_slug,
		'files'       => $hashes,
	) );
}

function od_sync_handle_file( WP_REST_Request $request ) {
	$rel = od_sync_is_allowed_rel_path( (string) $request->get_param( 'path' ) );
	if ( ! $rel ) {
		return new WP_Error( 'od_bad_path', 'Path is not in allowed whitelist.', array( 'status' => 400 ) );
	}
	$b64    = (string) $request->get_param( 'content_base64' );
	$sha256 = strtolower( trim( (string) $request->get_param( 'sha256' ) ) );
	$raw    = base64_decode( $b64, true );
	if ( $raw === false ) {
		return new WP_Error( 'od_bad_b64', 'Invalid base64 payload.', array( 'status' => 400 ) );
	}
	if ( $sha256 !== '' && hash( 'sha256', $raw ) !== $sha256 ) {
		return new WP_Error( 'od_checksum_mismatch', 'SHA-256 mismatch.', array( 'status' => 400 ) );
	}

	$dest = ABSPATH . $rel;
	$dir  = dirname( $dest );
	if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
		return new WP_Error( 'od_mkdir_failed', 'Cannot create directory.', array( 'status' => 500 ) );
	}
	if ( file_put_contents( $dest, $raw ) === false ) {
		return new WP_Error( 'od_write_failed', 'Cannot write file.', array( 'status' => 500 ) );
	}

	return rest_ensure_response( array(
		'ok'    => true,
		'path'  => $rel,
		'bytes' => strlen( $raw ),
	) );
}

function od_sync_handle_content( WP_REST_Request $request ) {
	$post_type = sanitize_key( $request->get_param( 'post_type' ) ?: 'post' );
	if ( ! in_array( $post_type, array( 'post', 'page' ), true ) ) {
		return new WP_Error( 'od_bad_type', 'Only post and page supported.', array( 'status' => 400 ) );
	}
	$slug = sanitize_title( (string) $request->get_param( 'slug' ) );
	if ( $slug === '' ) {
		return new WP_Error( 'od_no_slug', 'Slug is required.', array( 'status' => 400 ) );
	}

	$home    = untrailingslashit( home_url( '/' ) );
	$content = (string) $request->get_param( 'content' );
	$local_urls = $request->get_param( 'local_urls' );
	if ( is_array( $local_urls ) && ! empty( $local_urls ) ) {
		$clean_locals = array_map( 'esc_url_raw', $local_urls );
		$content      = str_replace( $clean_locals, $home, $content );
	}

	$existing = get_page_by_path( $slug, OBJECT, $post_type );
	$postarr  = array(
		'post_type'    => $post_type,
		'post_name'    => $slug,
		'post_title'   => wp_kses_post( (string) $request->get_param( 'title' ) ),
		'post_content' => $content,
		'post_excerpt' => wp_kses_post( (string) $request->get_param( 'excerpt' ) ),
		'post_status'  => sanitize_key( $request->get_param( 'status' ) ?: 'draft' ),
	);

	$parent_slug = sanitize_title( (string) $request->get_param( 'parent_slug' ) );
	if ( $parent_slug !== '' && $post_type === 'page' ) {
		$parent = get_page_by_path( $parent_slug, OBJECT, 'page' );
		if ( $parent ) {
			$postarr['post_parent'] = (int) $parent->ID;
		}
	}

	if ( $existing ) {
		$postarr['ID'] = (int) $existing->ID;
		$post_id       = wp_update_post( $postarr, true );
	} else {
		$postarr['post_author'] = 1;
		$post_id                = wp_insert_post( $postarr, true );
	}

	if ( is_wp_error( $post_id ) ) {
		return $post_id;
	}

	$tpl = $request->get_param( 'page_template' );
	if ( $tpl !== null && $post_type === 'page' ) {
		update_post_meta( $post_id, '_wp_page_template', sanitize_text_field( (string) $tpl ) );
	}

	$yoast_title = $request->get_param( 'yoast_title' );
	$yoast_desc  = $request->get_param( 'yoast_desc' );
	if ( $yoast_title !== null ) {
		update_post_meta( $post_id, '_yoast_wpseo_title', sanitize_text_field( (string) $yoast_title ) );
	}
	if ( $yoast_desc !== null ) {
		update_post_meta( $post_id, '_yoast_wpseo_metadesc', sanitize_text_field( (string) $yoast_desc ) );
	}

	if ( function_exists( 'pll_set_post_language' ) ) {
		$lang = sanitize_key( $request->get_param( 'lang' ) ?: 'vi' );
		pll_set_post_language( $post_id, $lang );
	}

	$cats = $request->get_param( 'categories' );
	if ( is_array( $cats ) && $post_type === 'post' ) {
		$term_ids = array();
		foreach ( $cats as $c_name ) {
			$t = get_term_by( 'name', $c_name, 'category' );
			if ( ! $t ) {
				$t = get_term_by( 'slug', sanitize_title( $c_name ), 'category' );
			}
			if ( ! $t ) {
				$cr = wp_insert_term( $c_name, 'category' );
				if ( ! is_wp_error( $cr ) ) {
					$term_ids[] = (int) $cr['term_id'];
				}
			} else {
				$term_ids[] = (int) $t->term_id;
			}
		}
		if ( ! empty( $term_ids ) ) {
			wp_set_post_terms( $post_id, $term_ids, 'category', false );
		}
	}

	$featured_rel = (string) $request->get_param( 'featured_path' );
	if ( $featured_rel !== '' ) {
		$featured_rel = ltrim( str_replace( '\\', '/', $featured_rel ), '/' );
		$abs_img      = ABSPATH . $featured_rel;
		if ( file_exists( $abs_img ) ) {
			$img_url   = $home . '/' . $featured_rel;
			$attach_id = attachment_url_to_postid( $img_url );
			if ( ! $attach_id ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
				$ft        = wp_check_filetype( $abs_img, null );
				$attach_id = wp_insert_attachment( array(
					'post_mime_type' => $ft['type'] ?: 'image/webp',
					'post_title'     => sanitize_file_name( pathinfo( $abs_img, PATHINFO_FILENAME ) ),
					'post_status'    => 'inherit',
				), $abs_img, $post_id );
				if ( ! is_wp_error( $attach_id ) ) {
					wp_update_attachment_metadata( $attach_id, wp_generate_attachment_metadata( $attach_id, $abs_img ) );
				}
			}
			if ( $attach_id && ! is_wp_error( $attach_id ) ) {
				set_post_thumbnail( $post_id, $attach_id );
			}
		}
	}

	return rest_ensure_response( array(
		'ok'      => true,
		'post_id' => $post_id,
		'url'     => get_permalink( $post_id ),
		'action'  => $existing ? 'updated' : 'created',
	) );
}

function od_sync_handle_flush() {
	flush_rewrite_rules( true );
	if ( function_exists( 'opcache_reset' ) ) {
		@opcache_reset();
	}
	return rest_ensure_response( array( 'ok' => true, 'flushed' => true ) );
}
