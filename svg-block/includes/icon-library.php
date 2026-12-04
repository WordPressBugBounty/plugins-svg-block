<?php
/**
 * The icon library
 *
 * @package   SVGBlock
 * @author    Phi Phan <mrphipv@gmail.com>
 * @copyright Copyright (c) 2022, Phi Phan
 */

namespace SVGBlock;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

if ( is_readable( SVG_BLOCK_PATH . '/vendor/autoload.php' ) ) {
	require SVG_BLOCK_PATH . '/vendor/autoload.php';
}

// The sanitizer of the SVG is a runtime dependency, it is loaded with the
// autoloader of Composer. The plugin does not fatal when it is missing,
// the features that need it are disabled.
if ( class_exists( \enshrined\svgSanitize\Sanitizer::class ) ) {
	/**
	 * SVG allowed tags
	 */
	class SVGBlockAllowedTags extends \enshrined\svgSanitize\data\AllowedTags {
		/**
		 * Returns an array of tags
		 *
		 * @return array
		 */
		public static function getTags() {

			/**
			 * Tags that are allowed.
			 *
			 * @var array
			 */
			return apply_filters( 'svg_allowed_tags', parent::getTags() );
		}
	}

	/**
	 * SVG allowed attributes
	 */
	class SVGBlockAllowedAttributes extends \enshrined\svgSanitize\data\AllowedAttributes {
		/**
		 * Returns an array of attributes
		 *
		 * @return array
		 */
		public static function getAttributes() {

			/**
			 * Attributes that are allowed.
			 *
			 * @var array
			 */
			return apply_filters( 'svg_allowed_attributes', parent::getAttributes() );
		}
	}
}

if ( ! class_exists( IconLibrary::class ) ) :
	/**
	 * The controller class for icon library.
	 */
	class IconLibrary {
		/**
		 * Plugin instance
		 *
		 * @var IconLibrary
		 */
		private static $instance;

		/**
		 * The sanitizer
		 *
		 * @var \enshrined\svgSanitize\Sanitizer|null
		 */
		private $sanitizer;

		/**
		 * A dummy constructor
		 */
		private function __construct() {
			// The sanitizer of the SVG is a runtime dependency, it is
			// missing when the package of the plugin does not hold the
			// vendor directory.
			$this->sanitizer = class_exists( \enshrined\svgSanitize\Sanitizer::class ) ? new \enshrined\svgSanitize\Sanitizer() : null;
		}

		/**
		 * Does the plugin have the sanitizer of the SVG?
		 *
		 * @return bool
		 */
		public function has_sanitizer() {
			return null !== $this->sanitizer;
		}

		/**
		 * Initialize the instance.
		 *
		 * @return IconLibrary
		 */
		public static function get_instance() {
			if ( ! isset( self::$instance ) ) {
				self::$instance = new IconLibrary();
			}

			return self::$instance;
		}

		/**
		 * Run main hooks
		 *
		 * @return void
		 */
		public function run() {
			// Add rest api endpoint to query icon library.
			add_action( 'rest_api_init', [ $this, 'register_icon_library_endpoint' ] );

			// The sanitizer of the SVG is missing, the upload of the SVG
			// images is disabled, the administrator is notified.
			if ( ! $this->has_sanitizer() ) {
				add_action( 'admin_notices', [ $this, 'display_missing_sanitizer_notice' ] );

				return;
			}

			// Allow uploading svg images to the media library.
			if ( apply_filters( 'boldblocks_svg_block_allow_upload_svg_image', true ) ) {
				// Allow SVG upload.
				add_filter( 'upload_mimes', [ $this, 'mime_types_support_svg' ] );

				// Handle upload via REST API.
				add_filter( 'wp_handle_sideload_prefilter', [ $this, 'handle_svg_upload' ] );

				// Handle SVG upload.
				add_filter( 'wp_handle_upload_prefilter', [ $this, 'handle_svg_upload' ] );

				// Display svg images.
				add_action( 'admin_head', [ $this, 'display_svg_thumb' ] );

				// Add metadata to svg images.
				add_filter( 'wp_update_attachment_metadata', [ $this, 'update_svg_metadata' ], 10, 2 );
			}
		}

		/**
		 * Display the notice of the missing sanitizer of the SVG.
		 *
		 * @return void
		 */
		public function display_missing_sanitizer_notice() {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}

			echo '<div class="notice notice-error"><p>' .
				esc_html(
					__(
						'The SVG Block plugin needs the enshrined/svg-sanitize library to upload SVG images. The library is missing, the upload of the SVG images is disabled.',
						'svg-block'
					)
				) .
				'</p></div>';
		}


		/**
		 * Build a custom endpoint to query icon library.
		 *
		 * @return void
		 */
		public function register_icon_library_endpoint() {
			register_rest_route(
				'svgblock/v1',
				'/getIconLibrary/',
				array(
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_icon_library' ],
					'permission_callback' => function () {
						return current_user_can( 'publish_posts' );
					},
				)
			);
		}

		/**
		 * Get icon library.
		 *
		 * The callback of the endpoint returns the response, the server
		 * of the REST API sends it. The function `wp_send_json()` ends the
		 * request, the filters of the response are not applied when the
		 * endpoint sends the JSON itself.
		 *
		 * @param WP_REST_Request $request The request object.
		 * @return WP_REST_Response The response of the endpoint.
		 */
		public function get_icon_library( $request ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Part of the REST API callback signature.
			$icons = [];

			// Query svg images from the media library.
			$media_svg_images = $this->query_svg_images();

			if ( $media_svg_images ) {
				$icons = $media_svg_images;
			}

			if ( apply_filters( 'boldblocks_svg_block_load_icons_from_library', true ) ) {
				// icons file path.
				$icons_file = SVG_BLOCK_PATH . 'data/icon-library/icons.json';

				// Send the error if the icons file is not exists.
				if ( \file_exists( $icons_file ) ) {
					// Parse json.
					$icons_library = wp_json_file_decode( $icons_file, [ 'associative' => true ] );

					// Only merge a valid icon list.
					if ( \is_array( $icons_library ) ) {
						$icons = array_merge( $icons, $icons_library );
					}
				}
			}

			return new \WP_REST_Response(
				[
					'data'    => $icons,
					'success' => true,
				]
			);
		}

		/**
		 * Query SVG images from the library
		 *
		 * @return array
		 */
		private function query_svg_images() {
			$media_svgs = [];
			$images     = get_posts(
				[
					'post_type'      => 'attachment',
					'post_mime_type' => [ 'image/svg+xml' ],
					'post_status'    => apply_filters( 'boldblocks_svg_block_svg_post_status', 'inherit' ),
					'posts_per_page' => apply_filters( 'boldblocks_svg_block_limit_svgs', 500 ),
				]
			);

			if ( $images ) {
				foreach ( $images as $image ) {
					// Only expose the attachments the current user is allowed to read.
					if ( ! current_user_can( 'read_post', $image->ID ) ) {
						continue;
					}

					$file = get_attached_file( $image->ID );

					if ( ! $file || ! \is_readable( $file ) ) {
						continue;
					}

					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$icon = file_get_contents( $file );

					if ( ! $icon ) {
						continue;
					}

					// The file could have been added without the upload filter, sanitize it again.
					$icon = $this->sanitize_content( $icon );

					if ( ! $icon ) {
						continue;
					}

					$media_svgs[] = [
						'name'       => $image->post_name,
						'title'      => $image->post_title,
						'icon'       => $icon,
						'categories' => [ 'Media Library' ],
						'provider'   => 'Media Library',
					];
				}
			}

			return $media_svgs;
		}

		/**
		 * Add SVG mine types
		 *
		 * @param array $mimes The mimes.
		 * @return array
		 */
		public function mime_types_support_svg( $mimes ) {
			if ( $this->current_user_can_upload_svg() ) {
				$mimes['svg'] = 'image/svg+xml';
			}

			return $mimes;
		}

		/**
		 * Handle SVG uplaod
		 *
		 * @param array $file An array of data for the uploaded file.
		 * @return mixed
		 */
		public function handle_svg_upload( $file ) {
			// Bail if there is no valid file path.
			if ( ! isset( $file['tmp_name'] ) ) {
				return $file;
			}

			$file_name   = isset( $file['name'] ) ? $file['name'] : '';
			$wp_filetype = wp_check_filetype_and_ext( $file['tmp_name'], $file_name );
			$type        = ! empty( $wp_filetype['type'] ) ? $wp_filetype['type'] : '';

			// Handle SVG file.
			if ( 'image/svg+xml' === $type ) {
				// Don't allow upload, if the current user cannot upload SVG.
				if ( ! $this->current_user_can_upload_svg() ) {
					$file['error'] = __(
						'Sorry, you are not allowed to upload SVG files.',
						'svg-block'
					);

					return $file;
				}

				if ( ! $this->sanitize( $file['tmp_name'] ) ) {
					$file['error'] = __(
						"Sorry, this file couldn't be sanitized so for security reasons wasn't uploaded.",
						'svg-block'
					);
				}
			}

			return $file;
		}

		/**
		 * Sanitize the SVG
		 *
		 * @param string $file Temp file path.
		 * @return bool|int
		 */
		private function sanitize( $file ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$dirty = file_get_contents( $file );

			if ( false === $dirty ) {
				return false;
			}

			$clean = $this->sanitize_content( $dirty );

			if ( false === $clean ) {
				return false;
			}

			// The file has to hold the sanitized markup, the upload is
			// rejected when it cannot be written.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$written = file_put_contents( $file, $clean );

			if ( false === $written || strlen( $clean ) !== $written ) {
				return false;
			}

			return true;
		}

		/**
		 * Sanitize the SVG content
		 *
		 * @param string $content The SVG content.
		 * @return string|false
		 */
		private function sanitize_content( $content ) {
			// The sanitizer of the SVG is missing, the content cannot be
			// sanitized, it is never used.
			if ( ! $this->has_sanitizer() ) {
				return false;
			}

			// Is the SVG gzipped?
			$is_zipped = $this->is_gzipped( $content );

			// Decode it, if SVG is zipped.
			if ( $is_zipped ) {
				$content = gzdecode( $content );

				// Bail if decoding fails.
				if ( false === $content ) {
					return false;
				}
			}

			$this->sanitizer->setAllowedTags( new SVGBlockAllowedTags() );
			$this->sanitizer->setAllowedAttrs( new SVGBlockAllowedAttributes() );

			$clean = $this->sanitizer->sanitize( $content );

			if ( false === $clean ) {
				return false;
			}

			// If we were gzipped, we need to re-zip.
			if ( $is_zipped ) {
				$clean = gzencode( $clean );
			}

			return $clean;
		}

		/**
		 * Is gzipped?
		 *
		 * @param string $content The content.
		 * @return boolean
		 */
		private function is_gzipped( $content ) {
			// phpcs:disable Generic.Strings.UnnecessaryStringConcat.Found
			if ( function_exists( 'mb_strpos' ) ) {
				return 0 === mb_strpos( $content, "\x1f" . "\x8b" . "\x08" );
			} else {
				return 0 === strpos( $content, "\x1f" . "\x8b" . "\x08" );
			}
			// phpcs:enable
		}

		/**
		 * Display SVG images
		 *
		 * @return void
		 */
		public function display_svg_thumb() {
			echo '<style>
				.wp-list-table .media-icon img[src$=".svg"], .editor-post-featured-image img[src$=".svg"] {
					width: 100% !important;
					height: auto !important;
				}
			</style>';
		}

		/**
		 * Generate width/height for uploaded SVG images
		 * https://css-tricks.com/snippets/wordpress/allow-svg-through-wordpress-media-uploader/#comment-1606112
		 *
		 * @param array $data Metadata for uploaded image.
		 * @param int   $id   The attachment id.
		 * @return array
		 */
		public function update_svg_metadata( $data, $id ) {
			// Filter makes sure that the post is an attachment.
			$attachment = get_post( $id );

			if ( ! $attachment ) {
				return $data;
			}

			// The attachment mime_type.
			$mime_type = $attachment->post_mime_type;

			// If the attachment is an svg.
			if ( 'image/svg+xml' === $mime_type ) {
				// If the svg metadata are empty or the width is empty or the height is empty, then get the attributes from xml.
				if ( empty( $data ) || empty( $data['width'] ) || empty( $data['height'] ) ) {
					$file = get_attached_file( $id );

					if ( ! $file || ! \is_readable( $file ) ) {
						return $data;
					}

					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
					$contents = file_get_contents( $file );

					if ( false === $contents ) {
						return $data;
					}

					$xml = $this->parse_xml( $contents );

					if ( $xml ) {
						$attr          = $xml->attributes();
						$viewbox       = $this->parse_view_box( (string) ( $attr['viewBox'] ?? '' ) );
						$width         = isset( $attr['width'] ) && preg_match( '/\d+/', (string) $attr['width'], $value ) ? (int) $value[0] : ( 4 === count( $viewbox ) ? (int) $viewbox[2] : null );
						$height        = isset( $attr['height'] ) && preg_match( '/\d+/', (string) $attr['height'], $value ) ? (int) $value[0] : ( 4 === count( $viewbox ) ? (int) $viewbox[3] : null );
						$data['width'] = $width;
						if ( intval( $data['width'] ) === 0 ) {
							$data['width'] = 1;
						}
						$data['height'] = $height;
						if ( intval( $data['height'] ) === 0 ) {
							$data['height'] = 1;
						}
					}
				}
			}

			return $data;
		}

		/**
		 * Parse the SVG XML content
		 *
		 * @param string $contents The SVG content.
		 * @return \SimpleXMLElement|false
		 */
		private function parse_xml( $contents ) {
			// Collect the parse errors instead of printing them.
			$use_internal_errors = libxml_use_internal_errors( true );

			$xml = simplexml_load_string( $contents, 'SimpleXMLElement', LIBXML_NONET );

			libxml_clear_errors();
			libxml_use_internal_errors( $use_internal_errors );

			return $xml;
		}

		/**
		 * Parse the viewBox value
		 *
		 * The viewBox attribute allows whitespace and/or comma separators.
		 *
		 * @param string $view_box The viewBox value.
		 * @return array
		 */
		private function parse_view_box( $view_box ) {
			$parts = preg_split( '/[\s,]+/', trim( $view_box ) );

			if ( 4 !== count( $parts ) ) {
				return [];
			}

			return $parts;
		}

		/**
		 * Check whether current user can upload SVG or not
		 *
		 * @return boolean
		 */
		private function current_user_can_upload_svg() {
			// The user needs the capability to upload files.
			if ( ! current_user_can( 'upload_files' ) ) {
				return false;
			}

			$upload_roles = apply_filters( 'svg_block_upload_roles', [ 'administrator' ] );

			$user               = wp_get_current_user();
			$current_user_roles = isset( $user->roles ) ? (array) $user->roles : [];

			return (bool) array_intersect( $upload_roles, $current_user_roles );
		}
	}

	// Kick start.
	IconLibrary::get_instance()->run();
endif;
