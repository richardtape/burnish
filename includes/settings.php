<?php
/**
 * The one stored option, its section on Settings > Media, and where pngquant is.
 *
 * @package Burnish
 */

defined( 'ABSPATH' ) || exit;

add_action( 'admin_init', 'burnish_register_settings' );
add_filter( 'plugin_action_links_' . plugin_basename( BURNISH_FILE ), 'burnish_action_links' );

/**
 * The settings of a fresh install.
 *
 * @return array
 */
function burnish_default_settings() {
	return array(
		'enabled'       => true,
		'photo_quality' => 80,
		'png_quality'   => 95,
		'max_size'      => 2560,
		'webp'          => false,
		'keep_original' => false,
	);
}

/**
 * The settings in force: what is stored, over the defaults.
 *
 * @return array
 */
function burnish_settings() {
	$stored = get_option( 'burnish_settings' );
	return burnish_sanitize_settings( is_array( $stored ) ? array_merge( burnish_default_settings(), $stored ) : null );
}

/**
 * Hold settings to what Burnish understands. A missing checkbox is an unticked one, as a form sends it; anything that
 * is not an array is the defaults.
 *
 * @param mixed $value Anything.
 * @return array
 */
function burnish_sanitize_settings( $value ) {
	$defaults = burnish_default_settings();
	if ( ! is_array( $value ) ) {
		return $defaults;
	}
	$number = static function ( $key, $min, $max ) use ( $value, $defaults ) {
		$given = $value[ $key ] ?? null;
		return is_numeric( $given ) ? (int) max( $min, min( $max, (int) $given ) ) : $defaults[ $key ];
	};
	return array(
		'enabled'       => ! empty( $value['enabled'] ),
		'photo_quality' => $number( 'photo_quality', 1, 100 ),
		'png_quality'   => $number( 'png_quality', 1, 100 ),
		'max_size'      => $number( 'max_size', 0, 10000 ),
		'webp'          => ! empty( $value['webp'] ),
		'keep_original' => ! empty( $value['keep_original'] ),
	);
}

/**
 * The pngquant to run, or '' when there is none.
 *
 * @return string
 */
function burnish_pngquant_path() {
	$found = '';
	foreach ( array( '/usr/bin/pngquant', '/usr/local/bin/pngquant', '/opt/homebrew/bin/pngquant' ) as $path ) {
		// An open_basedir that leaves these folders out makes is_executable() warn; that is the same as not there.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( @is_executable( $path ) ) {
			$found = $path;
			break;
		}
	}
	/**
	 * The path of the pngquant Burnish runs, for a server that keeps it somewhere else.
	 *
	 * @param string $found The pngquant found, or ''.
	 */
	return (string) apply_filters( 'burnish_pngquant_path', $found );
}

/**
 * Whether this server's image library can make WebP.
 *
 * @return bool
 */
function burnish_can_make_webp() {
	return wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
}

/**
 * Register the option, and its section and fields on Settings > Media.
 */
function burnish_register_settings() {
	register_setting(
		'media',
		'burnish_settings',
		array(
			'type'              => 'object',
			'sanitize_callback' => 'burnish_sanitize_settings',
			'show_in_rest'      => false,
		)
	);
	add_settings_section(
		'burnish',
		__( 'Image optimization', 'burnish' ),
		'burnish_section_intro',
		'media',
		array(
			// Where the Plugins screen's link leads, clear of the admin bar.
			'before_section' => '<div id="burnish" style="scroll-margin-top: 60px">',
			'after_section'  => '</div>',
		)
	);

	$fields = array(
		'enabled'       => array( __( 'Optimize images', 'burnish' ), 'burnish_field_checkbox', __( 'When they are uploaded', 'burnish' ), '' ),
		'photo_quality' => array( __( 'Photo quality', 'burnish' ), 'burnish_field_number', '', __( 'JPEG and WebP, from 1 to 100. Lower makes smaller files.', 'burnish' ) ),
		'png_quality'   => array( __( 'PNG quality', 'burnish' ), 'burnish_field_number', '', __( 'From 1 to 100. Lower makes smaller files, with some speckling in flat colours.', 'burnish' ) ),
		'max_size'      => array( __( 'Largest size', 'burnish' ), 'burnish_field_number', __( 'pixels, on the longest side', 'burnish' ), __( 'Larger images are scaled down. 0 means no limit.', 'burnish' ) ),
		'webp'          => array( __( 'Convert to WebP', 'burnish' ), 'burnish_field_checkbox', __( 'New JPEG and PNG uploads', 'burnish' ), burnish_can_make_webp() ? '' : __( 'This server cannot make WebP images.', 'burnish' ) ),
		'keep_original' => array( __( 'Keep the original', 'burnish' ), 'burnish_field_checkbox', __( 'Beside the optimized image', 'burnish' ), __( 'It stays as you uploaded it, with a photo’s location still in it. The original of an animated image is always kept.', 'burnish' ) ),
	);
	foreach ( $fields as $key => list( $title, $callback, $label, $help ) ) {
		add_settings_field(
			'burnish-' . $key,
			$title,
			$callback,
			'media',
			'burnish',
			array(
				'key'       => $key,
				'label'     => $label,
				'help'      => $help,
				'disabled'  => 'webp' === $key && ! burnish_can_make_webp(),
				// WordPress puts a label round the title only when told which field it is for: a checkbox has its own.
				'label_for' => 'burnish_field_number' === $callback ? 'burnish-' . $key : '',
			)
		);
	}
}

/**
 * The line under the section's heading: whether PNGs can be done here.
 */
function burnish_section_intro() {
	echo '<p>' . esc_html__( 'Images are made smaller here, on this server. Nothing is sent anywhere.', 'burnish' ) . ' ';
	$version = burnish_optimizer()->pngquant_version();
	if ( '' === $version ) {
		esc_html_e( 'PNG tool: pngquant was not found, so PNG images are left as they are.', 'burnish' );
	} else {
		/* translators: %s: a version number. */
		echo esc_html( sprintf( __( 'PNG tool: pngquant %s found.', 'burnish' ), $version ) );
	}
	echo '</p>';
}

/**
 * A number field.
 *
 * @param array $args What add_settings_field() was given.
 */
function burnish_field_number( $args ) {
	$key  = $args['key'];
	$help = 'burnish-' . $key . '-help';
	printf(
		'<input type="number" class="small-text" id="%1$s" name="burnish_settings[%2$s]" value="%3$d" min="%4$d" max="%5$d" step="1" aria-describedby="%6$s"> %7$s<p class="description" id="%6$s">%8$s</p>',
		esc_attr( 'burnish-' . $key ),
		esc_attr( $key ),
		(int) burnish_settings()[ $key ],
		'max_size' === $key ? 0 : 1,
		'max_size' === $key ? 10000 : 100,
		esc_attr( $help ),
		esc_html( $args['label'] ),
		esc_html( $args['help'] )
	);
}

/**
 * A checkbox field.
 *
 * @param array $args What add_settings_field() was given.
 */
function burnish_field_checkbox( $args ) {
	$key = $args['key'];
	printf(
		'<label><input type="checkbox" name="burnish_settings[%1$s]" value="1"%2$s%3$s> %4$s</label>',
		esc_attr( $key ),
		checked( burnish_settings()[ $key ], true, false ),
		disabled( $args['disabled'], true, false ),
		esc_html( $args['label'] )
	);
	if ( '' !== $args['help'] ) {
		echo '<p class="description">' . esc_html( $args['help'] ) . '</p>';
	}
}

/**
 * A Settings link on the Plugins screen.
 *
 * @param string[] $links The plugin's links.
 * @return string[]
 */
function burnish_action_links( $links ) {
	if ( current_user_can( 'manage_options' ) ) {
		$link = '<a href="' . esc_url( admin_url( 'options-media.php#burnish' ) ) . '">' . esc_html__( 'Settings', 'burnish' ) . '</a>';
		array_unshift( $links, $link );
	}
	return $links;
}
