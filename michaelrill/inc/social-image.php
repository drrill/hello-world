<?php
/**
 * Social share cards: a 1200×630 image per post with a pull quote, drawn with GD on save
 * and served as the post's og:image.
 *
 * @package MichaelRill
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Bump to regenerate every card on its next save after a design change.
const MICHAELRILL_SOCIAL_DESIGN_VERSION = 2;

const MICHAELRILL_SOCIAL_W = 1200;
const MICHAELRILL_SOCIAL_H = 630;

/**
 * Palette, taken from the theme's light-mode custom properties.
 */
function michaelrill_social_palette() {
	return array(
		'background' => '#e91e63', // --color-accent
		'quote'      => '#ffffff',
		'quote_soft' => 'rgba(255,255,255,0.82)',
		'title'      => '#ffffff',
		'byline'     => 'rgba(255,255,255,0.82)',
	);
}

/**
 * Whether this server can draw cards (GD with FreeType).
 */
function michaelrill_social_supported() {
	return function_exists( 'imagettftext' ) && function_exists( 'imagecreatetruecolor' );
}

/**
 * Split quote markup into words; text between **double asterisks** is bold.
 * Returns runs (unbreakable groups) of tokens: [ [ 'text' => ..., 'bold' => bool ], ... ].
 */
function michaelrill_social_parse_quote( $markup ) {
	$runs    = array();
	$current = array();
	$space   = false;
	$parts   = preg_split( '/\*\*/', $markup );

	foreach ( $parts as $i => $segment ) {
		$bold = ( 1 === $i % 2 );
		foreach ( preg_split( '/(\s+)/u', $segment, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY ) as $piece ) {
			if ( preg_match( '/^\s+$/u', $piece ) ) {
				$space = true;
				continue;
			}
			if ( $space && $current ) {
				$runs[]  = $current;
				$current = array();
			}
			$current[] = array(
				'text' => $piece,
				'bold' => $bold,
			);
			$space     = false;
		}
	}
	if ( $current ) {
		$runs[] = $current;
	}
	return $runs;
}

/**
 * Advance width of a string at a size: how far the pen moves, side bearings included.
 * GD's bounding box only covers the inked pixels, so measure the string followed by
 * a reference glyph and subtract the reference glyph alone.
 */
function michaelrill_social_width( $size, $font, $text ) {
	$with_text = imagettfbbox( $size, 0, $font, $text . 'H' );
	$reference = imagettfbbox( $size, 0, $font, 'H' );
	return $with_text[2] - $reference[2];
}

/**
 * Greedy word wrap of runs into lines that fit $max_width.
 */
function michaelrill_social_wrap( $runs, $size, $fonts, $max_width ) {
	$space = michaelrill_social_width( $size, $fonts['light'], 'a a' ) - michaelrill_social_width( $size, $fonts['light'], 'aa' );
	$lines = array();
	$line  = array();
	$width = 0;

	foreach ( $runs as $run ) {
		$run_width = 0;
		foreach ( $run as $token ) {
			$run_width += michaelrill_social_width( $size, $token['bold'] ? $fonts['bold'] : $fonts['light'], $token['text'] );
		}
		$needed = $line ? $width + $space + $run_width : $run_width;
		if ( $line && $needed > $max_width ) {
			$lines[] = $line;
			$line    = array();
			$needed  = $run_width;
		}
		$line[] = $run;
		$width  = $needed;
	}
	if ( $line ) {
		$lines[] = $line;
	}
	return array(
		'lines' => $lines,
		'space' => $space,
	);
}

/**
 * Wrap plain text, shrinking from $max_size to $min_size until it fits $max_lines; ellipsize as a last resort.
 */
function michaelrill_social_fit( $runs, $fonts, $max_width, $max_lines, $max_size, $min_size ) {
	for ( $size = $max_size; $size >= $min_size; $size -= 2 ) {
		$wrapped = michaelrill_social_wrap( $runs, $size, $fonts, $max_width );
		if ( count( $wrapped['lines'] ) <= $max_lines ) {
			return array( 'size' => $size ) + $wrapped;
		}
	}

	// Still too long: keep the lines that fit and end the last one with an ellipsis.
	$wrapped          = michaelrill_social_wrap( $runs, $min_size, $fonts, $max_width );
	$lines            = array_slice( $wrapped['lines'], 0, $max_lines );
	$last             = count( $lines ) - 1;
	$last_run         = count( $lines[ $last ] ) - 1;
	$last_token       = count( $lines[ $last ][ $last_run ] ) - 1;
	$token            = &$lines[ $last ][ $last_run ][ $last_token ];
	$token['text']    = rtrim( $token['text'], ' .,;:!?' ) . '…';
	unset( $token );

	return array(
		'size'  => $min_size,
		'lines' => $lines,
		'space' => $wrapped['space'],
	);
}

/**
 * Allocate a GD color from '#rrggbb' or 'rgba(r,g,b,a)'.
 */
function michaelrill_social_color( $image, $css ) {
	if ( preg_match( '/rgba\((\d+),\s*(\d+),\s*(\d+),\s*([\d.]+)\)/', $css, $m ) ) {
		return imagecolorallocatealpha( $image, (int) $m[1], (int) $m[2], (int) $m[3], (int) round( 127 * ( 1 - (float) $m[4] ) ) );
	}
	$hex = ltrim( $css, '#' );
	return imagecolorallocate( $image, hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
}

/**
 * Draw wrapped lines. $align is 'left' or 'right' (relative to $x).
 * Returns the y of the last baseline.
 */
function michaelrill_social_draw_lines( $image, $fit, $fonts, $colors, $x, $first_baseline, $line_height, $align = 'left' ) {
	$y = $first_baseline;
	foreach ( $fit['lines'] as $line ) {
		$width = 0;
		if ( 'right' === $align ) {
			foreach ( $line as $i => $run ) {
				$width += $i ? $fit['space'] : 0;
				foreach ( $run as $token ) {
					$width += michaelrill_social_width( $fit['size'], $token['bold'] ? $fonts['bold'] : $fonts['light'], $token['text'] );
				}
			}
		}
		$cursor = 'right' === $align ? $x - $width : $x;
		foreach ( $line as $i => $run ) {
			$cursor += $i ? $fit['space'] : 0;
			foreach ( $run as $token ) {
				$font = $token['bold'] ? $fonts['bold'] : $fonts['light'];
				imagettftext( $image, $fit['size'], 0, (int) round( $cursor ), (int) round( $y ), $token['bold'] ? $colors['strong'] : $colors['soft'], $font, $token['text'] );
				$cursor += michaelrill_social_width( $fit['size'], $font, $token['text'] );
			}
		}
		$y += $line_height * $fit['size'];
	}
	return $y - $line_height * $fit['size'];
}

/**
 * Load an image file (PNG/JPEG/WebP/GIF) scaled to a $size px square, keeping transparency, or null.
 */
function michaelrill_social_logo( $path, $size ) {
	if ( ! $path || ! is_readable( $path ) ) {
		return null;
	}
	$source = @imagecreatefromstring( file_get_contents( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
	if ( ! $source ) {
		return null; // e.g. SVG, which GD can't read.
	}

	$logo = imagecreatetruecolor( $size, $size );
	imagealphablending( $logo, false );
	imagesavealpha( $logo, true );
	imagefill( $logo, 0, 0, imagecolorallocatealpha( $logo, 0, 0, 0, 127 ) );
	imagecopyresampled( $logo, $source, 0, 0, 0, 0, $size, $size, imagesx( $source ), imagesy( $source ) );
	imagedestroy( $source );
	return $logo;
}

/**
 * Render a card to a PNG file.
 *
 * @param array $args quote (markup), title, byline, logo_path, fonts_dir, output_path.
 * @return bool
 */
function michaelrill_social_render( array $args ) {
	$w       = MICHAELRILL_SOCIAL_W;
	$h       = MICHAELRILL_SOCIAL_H;
	$pad     = 72;
	$palette = michaelrill_social_palette();
	$fonts   = array(
		'light' => $args['fonts_dir'] . '/Manrope-Light.ttf',
		'bold'  => $args['fonts_dir'] . '/Manrope-Bold.ttf',
	);

	$image = imagecreatetruecolor( $w, $h );
	imagealphablending( $image, true );
	imagefilledrectangle( $image, 0, 0, $w, $h, michaelrill_social_color( $image, $palette['background'] ) );

	// Logo, top left.
	$logo_size = 104;
	$text_x    = $pad;
	$logo      = michaelrill_social_logo( $args['logo_path'] ?? '', $logo_size );
	if ( $logo ) {
		imagecopy( $image, $logo, $pad, $pad, 0, 0, $logo_size, $logo_size );
		imagedestroy( $logo );
		$text_x = $pad + $logo_size + 48;
	}
	$text_width = $w - $pad - $text_x;

	// Byline and title, bottom right, drawn first so the quote knows how much room is left.
	$byline_fit = michaelrill_social_fit(
		michaelrill_social_parse_quote( 'by **' . str_replace( '**', '', mb_strtoupper( $args['byline'] ) ) . '**' ),
		$fonts,
		$text_width,
		1,
		22,
		18
	);
	$byline_baseline = $h - $pad + 8;
	michaelrill_social_draw_lines(
		$image,
		$byline_fit,
		$fonts,
		array(
			'soft'   => michaelrill_social_color( $image, $palette['byline'] ),
			'strong' => michaelrill_social_color( $image, $palette['title'] ),
		),
		$w - $pad,
		$byline_baseline,
		1.25,
		'right'
	);
	$title_top = $byline_baseline - $byline_fit['size'];

	if ( '' !== trim( $args['title'] ) ) {
		$title_fit   = michaelrill_social_fit(
			michaelrill_social_parse_quote( '**' . str_replace( '**', '', $args['title'] ) . '**' ),
			$fonts,
			$text_width,
			2,
			34,
			26
		);
		$title_last  = $byline_baseline - 22 * 1.9;
		$title_first = $title_last - ( count( $title_fit['lines'] ) - 1 ) * 1.25 * $title_fit['size'];
		$title_top   = $title_first - $title_fit['size'];
		michaelrill_social_draw_lines(
			$image,
			$title_fit,
			$fonts,
			array(
				'soft'   => michaelrill_social_color( $image, $palette['title'] ),
				'strong' => michaelrill_social_color( $image, $palette['title'] ),
			),
			$w - $pad,
			$title_first,
			1.25,
			'right'
		);
	}

	// Quote, top aligned with the logo, filling the space above the title.
	$quote_runs = michaelrill_social_parse_quote( $args['quote'] );
	if ( $quote_runs ) {
		$line_height = 1.3;
		$available   = $title_top - 56 - $pad;
		$quote_fit   = null;
		foreach ( array( 54, 48, 42, 38, 34 ) as $size ) {
			$max_lines = min( 6, max( 1, (int) floor( ( $available - 0.8 * $size ) / ( $line_height * $size ) ) + 1 ) );
			$wrapped   = michaelrill_social_wrap( $quote_runs, $size, $fonts, $text_width );
			if ( count( $wrapped['lines'] ) <= $max_lines ) {
				$quote_fit = array( 'size' => $size ) + $wrapped;
				break;
			}
		}
		if ( ! $quote_fit ) {
			$quote_fit = michaelrill_social_fit( $quote_runs, $fonts, $text_width, $max_lines, $size, $size );
		}
		michaelrill_social_draw_lines(
			$image,
			$quote_fit,
			$fonts,
			array(
				'soft'   => michaelrill_social_color( $image, $palette['quote_soft'] ),
				'strong' => michaelrill_social_color( $image, $palette['quote'] ),
			),
			$text_x,
			$pad + 0.8 * $quote_fit['size'],
			$line_height
		);
	}

	$ok = imagepng( $image, $args['output_path'], 9 );
	imagedestroy( $image );
	return $ok;
}

/*
 * WordPress integration.
 */

const MICHAELRILL_SOCIAL_QUOTE_META = '_michaelrill_social_quote';
const MICHAELRILL_SOCIAL_IMAGE_META = '_michaelrill_social_image_id';
const MICHAELRILL_SOCIAL_HASH_META  = '_michaelrill_social_image_hash';

/**
 * Typographic quotes, decoded entities, collapsed whitespace.
 */
function michaelrill_social_plain( $text ) {
	$text = html_entity_decode( wptexturize( (string) $text ), ENT_QUOTES, 'UTF-8' );
	return trim( preg_replace( '/\s+/u', ' ', $text ) );
}

/**
 * The first sentence of the excerpt (or of the content, if there is no excerpt).
 */
function michaelrill_social_fallback_quote( WP_Post $post ) {
	$source = has_excerpt( $post ) ? $post->post_excerpt : excerpt_remove_blocks( strip_shortcodes( $post->post_content ) );
	$text   = michaelrill_social_plain( wp_strip_all_tags( $source ) );
	if ( preg_match( '/^.{20,}?[.!?…](?=\s|$)/u', $text, $m ) ) {
		return $m[0];
	}
	return wp_trim_words( $text, 30, '…' );
}

/**
 * The quote markup used on the card: the custom field, else the excerpt's first sentence.
 */
function michaelrill_social_quote( WP_Post $post ) {
	$quote = michaelrill_social_plain( get_post_meta( $post->ID, MICHAELRILL_SOCIAL_QUOTE_META, true ) );
	return '' !== $quote ? $quote : michaelrill_social_fallback_quote( $post );
}

/**
 * Everything that goes on a post's card, plus a hash of it. Null if the post doesn't get a card.
 */
function michaelrill_social_card_spec( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post || 'post' !== $post->post_type || in_array( $post->post_status, array( 'auto-draft', 'trash' ), true ) ) {
		return null;
	}

	$quote = michaelrill_social_quote( $post );
	$title = michaelrill_social_plain( $post->post_title );
	if ( '' === $quote ) {
		$quote = '**' . $title . '**';
		$title = '';
	}
	$logo_id   = (int) get_theme_mod( 'custom_logo' );
	$logo_path = $logo_id ? (string) get_attached_file( $logo_id ) : '';
	$byline    = michaelrill_social_plain( get_bloginfo( 'name' ) );

	return array(
		'post'      => $post,
		'quote'     => $quote,
		'title'     => $title,
		'byline'    => $byline,
		'logo_path' => $logo_path,
		'hash'      => md5( wp_json_encode( array( MICHAELRILL_SOCIAL_DESIGN_VERSION, $quote, $title, $byline, $logo_path ) ) ),
	);
}

/**
 * Whether a post's card exists and matches what would be drawn now.
 */
function michaelrill_social_is_current( $post_id, $hash ) {
	$existing = (int) get_post_meta( $post_id, MICHAELRILL_SOCIAL_IMAGE_META, true );
	return $existing && get_post( $existing ) && get_post_meta( $post_id, MICHAELRILL_SOCIAL_HASH_META, true ) === $hash;
}

/**
 * Draw (or redraw) a post's card and attach it to the post. Skips work when nothing on the card changed.
 *
 * @return bool Whether the post has an up-to-date card afterwards.
 */
function michaelrill_social_generate( $post_id ) {
	$spec = michaelrill_social_card_spec( $post_id );
	if ( ! $spec || ! michaelrill_social_supported() ) {
		return false;
	}
	if ( michaelrill_social_is_current( $post_id, $spec['hash'] ) ) {
		michaelrill_social_use_as_featured( $post_id );
		return true;
	}
	$post      = $spec['post'];
	$quote     = $spec['quote'];
	$hash      = $spec['hash'];
	$existing  = (int) get_post_meta( $post_id, MICHAELRILL_SOCIAL_IMAGE_META, true );
	$existing  = ( $existing && get_post( $existing ) ) ? $existing : 0;

	$uploads = wp_upload_dir();
	if ( ! empty( $uploads['error'] ) ) {
		return false;
	}
	$dir = trailingslashit( $uploads['basedir'] ) . 'social-cards';
	wp_mkdir_p( $dir );
	// A new filename per version, so platforms that cache by URL pick up changes.
	$file = sprintf( '%s/%d-%s.png', $dir, $post_id, substr( $hash, 0, 8 ) );

	$rendered = michaelrill_social_render(
		array(
			'quote'       => $quote,
			'title'       => $spec['title'],
			'byline'      => $spec['byline'],
			'logo_path'   => $spec['logo_path'],
			'fonts_dir'   => get_template_directory() . '/assets/fonts',
			'output_path' => $file,
		)
	);
	if ( ! $rendered ) {
		return false;
	}
	require_once ABSPATH . 'wp-admin/includes/image.php';

	if ( $existing ) {
		// Swap the file under the same attachment, so its ID (possibly the featured image
		// the editor holds on to) stays valid.
		$old_file = get_attached_file( $existing );
		$old_meta = wp_get_attachment_metadata( $existing );
		update_attached_file( $existing, $file );
		wp_update_attachment_metadata( $existing, wp_generate_attachment_metadata( $existing, $file ) );
		if ( $old_file && $old_file !== $file ) {
			wp_delete_attachment_files( $existing, is_array( $old_meta ) ? $old_meta : array(), array(), $old_file );
		}
		$attachment_id = $existing;
	} else {
		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => 'image/png',
				/* translators: %s: post title */
				'post_title'     => sprintf( __( 'Social image: %s', 'michaelrill' ), $post->post_title ),
				'post_content'   => '',
				'post_status'    => 'inherit',
			),
			$file,
			$post_id
		);
		if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
			return false;
		}
		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $file ) );
	}
	update_post_meta( $attachment_id, '_wp_attachment_image_alt', str_replace( '**', '', $quote ) );

	update_post_meta( $post_id, MICHAELRILL_SOCIAL_IMAGE_META, $attachment_id );
	update_post_meta( $post_id, MICHAELRILL_SOCIAL_HASH_META, $hash );
	michaelrill_social_use_as_featured( $post_id );
	return true;
}

/**
 * Make the card the post's featured image unless the post has its own. Sharing tools such as
 * Jetpack Social send the featured image with the post (Bluesky shows it as the link preview).
 */
function michaelrill_social_use_as_featured( $post_id ) {
	$card = (int) get_post_meta( $post_id, MICHAELRILL_SOCIAL_IMAGE_META, true );
	if ( $card && ! has_post_thumbnail( $post_id ) ) {
		set_post_thumbnail( $post_id, $card );
	}
}

/**
 * Whether the post's featured image is its social card (which the theme doesn't show on the page).
 */
function michaelrill_social_is_featured_card( $post_id ) {
	$card = (int) get_post_meta( $post_id, MICHAELRILL_SOCIAL_IMAGE_META, true );
	return $card && (int) get_post_thumbnail_id( $post_id ) === $card;
}

add_action(
	'wp_after_insert_post',
	function ( $post_id ) {
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		michaelrill_social_generate( $post_id );
	},
	20
);

add_action(
	'before_delete_post',
	function ( $post_id ) {
		$image_id = (int) get_post_meta( $post_id, MICHAELRILL_SOCIAL_IMAGE_META, true );
		if ( $image_id ) {
			wp_delete_attachment( $image_id, true );
		}
	}
);

/**
 * URL of a post's card, or ''.
 */
function michaelrill_social_image_url( $post_id ) {
	$image_id = (int) get_post_meta( $post_id, MICHAELRILL_SOCIAL_IMAGE_META, true );
	return $image_id ? (string) wp_get_attachment_url( $image_id ) : '';
}

add_action(
	'add_meta_boxes_post',
	function () {
		add_meta_box( 'michaelrill-social-image', __( 'Social image', 'michaelrill' ), 'michaelrill_social_meta_box', 'post', 'side' );
	}
);

/**
 * Editor box: current card preview and the pull-quote field.
 */
function michaelrill_social_meta_box( WP_Post $post ) {
	wp_nonce_field( 'michaelrill_social_quote', 'michaelrill_social_nonce' );
	$image_id = (int) get_post_meta( $post->ID, MICHAELRILL_SOCIAL_IMAGE_META, true );

	if ( ! michaelrill_social_supported() ) {
		echo '<p>' . esc_html__( 'This server’s PHP is missing GD with FreeType, so social images can’t be drawn. Ask your host to enable it.', 'michaelrill' ) . '</p>';
	} elseif ( $image_id ) {
		printf(
			'<p><a href="%1$s" target="_blank" rel="noopener"><img src="%2$s" alt="" style="width:100%%;height:auto;border-radius:4px;display:block"></a></p>',
			esc_url( wp_get_attachment_url( $image_id ) ),
			esc_url( wp_get_attachment_image_url( $image_id, 'medium' ) )
		);
	}
	?>
	<p>
		<label for="michaelrill-social-quote"><strong><?php esc_html_e( 'Pull quote', 'michaelrill' ); ?></strong></label>
		<textarea id="michaelrill-social-quote" name="michaelrill_social_quote" rows="4" style="width:100%" placeholder="<?php echo esc_attr( michaelrill_social_fallback_quote( $post ) ); ?>"><?php echo esc_textarea( get_post_meta( $post->ID, MICHAELRILL_SOCIAL_QUOTE_META, true ) ); ?></textarea>
	</p>
	<p class="description">
		<?php esc_html_e( 'Wrap words in **double asterisks** to make them bold. Leave empty to use the first sentence of the excerpt (shown greyed out above). The image is redrawn when you save; reload the editor to see it here.', 'michaelrill' ); ?>
	</p>
	<?php
}

add_action(
	'save_post_post',
	function ( $post_id ) {
		if ( ! isset( $_POST['michaelrill_social_nonce'] ) || ! wp_verify_nonce( sanitize_key( $_POST['michaelrill_social_nonce'] ), 'michaelrill_social_quote' ) ) {
			return;
		}
		if ( wp_is_post_autosave( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$quote = isset( $_POST['michaelrill_social_quote'] ) ? sanitize_textarea_field( wp_unslash( $_POST['michaelrill_social_quote'] ) ) : '';
		if ( '' === trim( $quote ) ) {
			delete_post_meta( $post_id, MICHAELRILL_SOCIAL_QUOTE_META );
		} else {
			update_post_meta( $post_id, MICHAELRILL_SOCIAL_QUOTE_META, $quote );
		}
	}
);

/*
 * Tools → Social images: draw cards for posts that don't have an up-to-date one yet.
 */

const MICHAELRILL_SOCIAL_BATCH = 5;

/**
 * IDs of posts whose card is missing or out of date, newest first.
 */
function michaelrill_social_outdated_ids() {
	$posts = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => array( 'publish', 'future', 'draft', 'pending', 'private' ),
			'posts_per_page' => -1,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'no_found_rows'  => true,
		)
	);
	$ids = array();
	foreach ( $posts as $post ) {
		$spec = michaelrill_social_card_spec( $post->ID );
		if ( $spec && ! michaelrill_social_is_current( $post->ID, $spec['hash'] ) ) {
			$ids[] = $post->ID;
		}
	}
	return array(
		'total'    => count( $posts ),
		'outdated' => $ids,
	);
}

add_action(
	'admin_menu',
	function () {
		add_management_page( __( 'Social images', 'michaelrill' ), __( 'Social images', 'michaelrill' ), 'edit_others_posts', 'michaelrill-social-images', 'michaelrill_social_tools_page' );
	}
);

/**
 * The Tools page.
 */
function michaelrill_social_tools_page() {
	$state    = michaelrill_social_outdated_ids();
	$outdated = $state['outdated'];
	$current  = $state['total'] - count( $outdated );
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Social images', 'michaelrill' ); ?></h1>
		<p><?php esc_html_e( 'Every post gets a share image with its pull quote, drawn automatically when the post is saved. Use this page to draw images for posts that don’t have one yet, or whose image is out of date after a change to the logo, site name or design.', 'michaelrill' ); ?></p>

		<?php if ( ! michaelrill_social_supported() ) : ?>
			<div class="notice notice-error inline"><p><?php esc_html_e( 'This server’s PHP is missing GD with FreeType, so social images can’t be drawn. Ask your host to enable it.', 'michaelrill' ); ?></p></div>
		<?php else : ?>
			<p id="mr-social-status">
				<?php
				printf(
					/* translators: 1: posts with an up-to-date image, 2: all posts */
					esc_html__( '%1$s of %2$s posts have an up-to-date image.', 'michaelrill' ),
					'<strong>' . esc_html( number_format_i18n( $current ) ) . '</strong>',
					esc_html( number_format_i18n( $state['total'] ) )
				);
				?>
			</p>
			<p>
				<button type="button" class="button button-primary" id="mr-social-generate" data-ids="<?php echo esc_attr( wp_json_encode( $outdated ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'michaelrill_social_batch' ) ); ?>" data-current="<?php echo (int) $current; ?>" data-total="<?php echo (int) $state['total']; ?>" <?php disabled( empty( $outdated ) ); ?>>
					<?php
					echo empty( $outdated )
						? esc_html__( 'All images are up to date', 'michaelrill' )
						/* translators: %s: number of posts */
						: esc_html( sprintf( _n( 'Generate %s image', 'Generate %s images', count( $outdated ), 'michaelrill' ), number_format_i18n( count( $outdated ) ) ) );
					?>
				</button>
				<span class="spinner" id="mr-social-spinner" style="float:none;margin-top:0"></span>
			</p>
			<p id="mr-social-progress" aria-live="polite"></p>
			<ul id="mr-social-failed" style="list-style:disc;margin-left:1.5em"></ul>

			<script>
			( function () {
				const button = document.getElementById( 'mr-social-generate' );
				const status = document.getElementById( 'mr-social-status' );
				const progress = document.getElementById( 'mr-social-progress' );
				const failedList = document.getElementById( 'mr-social-failed' );
				const spinner = document.getElementById( 'mr-social-spinner' );
				const batchSize = <?php echo (int) MICHAELRILL_SOCIAL_BATCH; ?>;

				button.addEventListener( 'click', async function () {
					const ids = JSON.parse( button.dataset.ids );
					let done = 0;
					let failed = 0;
					button.disabled = true;
					spinner.classList.add( 'is-active' );
					window.onbeforeunload = () => true;

					for ( let i = 0; i < ids.length; i += batchSize ) {
						progress.textContent = 'Drawing images… ' + i + ' of ' + ids.length + '. Keep this page open.';
						const body = new FormData();
						body.append( 'action', 'michaelrill_social_batch' );
						body.append( '_ajax_nonce', button.dataset.nonce );
						ids.slice( i, i + batchSize ).forEach( id => body.append( 'ids[]', id ) );

						let result = null;
						try {
							const response = await fetch( ajaxurl, { method: 'POST', body, credentials: 'same-origin' } );
							result = await response.json();
						} catch ( e ) {}

						if ( ! result || ! result.success ) {
							failed += Math.min( batchSize, ids.length - i );
							continue;
						}
						done += result.data.done.length;
						status.innerHTML = '<strong>' + ( Number( button.dataset.current ) + done ) + '</strong> of ' + button.dataset.total + ' posts have an up-to-date image.';
						result.data.failed.forEach( post => {
							failed++;
							const item = document.createElement( 'li' );
							let label = post.title;
							if ( post.edit ) {
								label = document.createElement( 'a' );
								label.href = post.edit;
								label.textContent = post.title;
							}
							item.append( 'Couldn’t draw: ', label );
							failedList.append( item );
						} );
					}

					window.onbeforeunload = null;
					spinner.classList.remove( 'is-active' );
					progress.textContent = 'Done. ' + done + ' image' + ( 1 === done ? '' : 's' ) + ' drawn' + ( failed ? ', ' + failed + ' failed.' : '.' );
					button.textContent = failed ? 'Reload to retry' : 'All images are up to date';
				} );
			} )();
			</script>
		<?php endif; ?>
	</div>
	<?php
}

add_action(
	'wp_ajax_michaelrill_social_batch',
	function () {
		check_ajax_referer( 'michaelrill_social_batch' );
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_send_json_error( null, 403 );
		}
		wp_raise_memory_limit( 'image' );

		$ids    = isset( $_POST['ids'] ) ? array_slice( array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ), 0, MICHAELRILL_SOCIAL_BATCH ) : array();
		$done   = array();
		$failed = array();
		foreach ( $ids as $id ) {
			if ( michaelrill_social_generate( $id ) ) {
				$done[] = $id;
			} else {
				$failed[] = array(
					'title' => get_the_title( $id ) ? html_entity_decode( get_the_title( $id ), ENT_QUOTES, 'UTF-8' ) : '#' . $id,
					'edit'  => (string) get_edit_post_link( $id, 'raw' ),
				);
			}
		}
		wp_send_json_success(
			array(
				'done'   => $done,
				'failed' => $failed,
			)
		);
	}
);

// The theme prints its own Open Graph tags; stop Jetpack adding a second, conflicting set.
add_filter( 'jetpack_enable_open_graph', '__return_false', 99 );
