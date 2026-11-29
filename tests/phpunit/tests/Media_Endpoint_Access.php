<?php
/**
 * Tests for token-based access to core's media endpoints.
 *
 * @package UploadFromPhone
 */

declare(strict_types = 1);

namespace UploadFromPhone\Tests;

use UploadFromPhone\Upload_Request;
use WP_REST_Request;
use WP_Test_REST_TestCase;

/**
 * @coversDefaultClass \UploadFromPhone\Media_Endpoint_Access
 */
class Test_Media_Endpoint_Access extends WP_Test_REST_TestCase {
	/**
	 * Core's media endpoint.
	 */
	private const MEDIA_ROUTE = '/wp/v2/media';

	/**
	 * Administrator user ID.
	 *
	 * @var int
	 */
	protected static int $admin_id;

	/**
	 * Author user ID.
	 *
	 * @var int
	 */
	protected static int $author_id;

	/**
	 * Attachments created during a test, to be cleaned up afterwards.
	 *
	 * @var int[]
	 */
	private array $attachment_ids = [];

	/**
	 * Sets up shared fixtures.
	 *
	 * @param \WP_UnitTest_Factory $factory Factory.
	 * @return void
	 */
	public static function wpSetUpBeforeClass( $factory ): void {
		self::$admin_id  = $factory->user->create( [ 'role' => 'administrator' ] );
		self::$author_id = $factory->user->create( [ 'role' => 'author' ] );
	}

	/**
	 * Sets up each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Firing a core hook, not declaring one.
		do_action( 'rest_api_init' );
	}

	/**
	 * Cleans up after each test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->attachment_ids as $attachment_id ) {
			wp_delete_attachment( $attachment_id, true );
		}

		$this->attachment_ids = [];

		parent::tear_down();
	}

	/**
	 * @covers ::filter_rest_endpoints
	 */
	public function test_media_endpoints_accept_an_upload_request_token(): void {
		$routes = rest_get_server()->get_routes();

		foreach ( [ self::MEDIA_ROUTE, self::MEDIA_ROUTE . '/(?P<id>[\d]+)/sideload', self::MEDIA_ROUTE . '/(?P<id>[\d]+)/finalize' ] as $route ) {
			$this->assertArrayHasKey( $route, $routes, $route );

			$accepts_token = false;

			foreach ( $routes[ $route ] as $handler ) {
				if ( isset( $handler['methods']['POST'], $handler['args']['upload_request'] ) ) {
					$accepts_token = true;
				}
			}

			$this->assertTrue( $accepts_token, $route );
		}
	}

	/**
	 * The whole point: a phone with a link and no account can create media.
	 *
	 * @covers ::grant_access
	 * @covers ::filter_user_has_cap
	 * @covers ::filter_pre_insert_attachment
	 * @covers ::record_attachment
	 */
	public function test_a_token_lets_a_logged_out_visitor_create_an_attachment(): void {
		wp_set_current_user( self::$admin_id );

		$post_id        = self::factory()->post->create( [ 'post_author' => self::$admin_id ] );
		$upload_request = $this->create_upload_request( [ 'post' => $post_id ] );

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token() );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$attachment_id          = (int) $response->get_data()['id'];
		$this->attachment_ids[] = $attachment_id;

		$attachment = get_post( $attachment_id );
		$this->assertNotNull( $attachment );

		// Attributed to whoever asked for the upload, and filed against their post.
		$this->assertSame( self::$admin_id, (int) $attachment->post_author );
		$this->assertSame( $post_id, (int) $attachment->post_parent );

		$fresh = Upload_Request::get_by_token( $upload_request->get_token() );
		$this->assertNotNull( $fresh );
		$this->assertSame( [ $attachment_id ], $fresh->get_attachment_ids() );
	}

	/**
	 * @covers ::grant_access
	 */
	public function test_uploading_without_a_token_is_refused(): void {
		wp_set_current_user( 0 );

		$response = $this->upload( '' );

		$this->assertSame( 401, $response->get_status() );
	}

	/**
	 * @covers ::grant_access
	 */
	public function test_uploading_with_an_unknown_token_is_refused(): void {
		wp_set_current_user( 0 );

		$response = $this->upload( str_repeat( 'b', 32 ) );

		$this->assertErrorResponse( 'upload_from_phone_invalid_token', $response, 403 );
	}

	/**
	 * @covers ::grant_access
	 */
	public function test_uploading_with_an_expired_token_is_refused(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		update_post_meta(
			$upload_request->get_post()->ID,
			Upload_Request::META_EXPIRES_AT,
			time() - 1
		);

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token() );

		$this->assertErrorResponse( 'upload_from_phone_invalid_token', $response, 403 );
	}

	/**
	 * @covers ::check_operation
	 */
	public function test_uploading_to_a_full_request_is_refused(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request( [ 'multiple' => false ] );
		$upload_request->add_attachment( 42 );

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token() );

		$this->assertErrorResponse( 'upload_from_phone_request_complete', $response, 409 );
	}

	/**
	 * The link is only as good as the account behind it. If the person who
	 * created it loses the ability to upload, so does the link.
	 *
	 * @covers ::grant_access
	 */
	public function test_uploading_is_refused_once_the_author_loses_permission(): void {
		wp_set_current_user( self::$author_id );

		$upload_request = $this->create_upload_request();

		$author = get_userdata( self::$author_id );
		$this->assertNotFalse( $author );
		$author->set_role( 'subscriber' );

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token() );

		$this->assertErrorResponse( 'upload_from_phone_cannot_upload', $response, 403 );

		$author->set_role( 'author' );
	}

	/**
	 * A token authorises an upload and nothing else. Anything that would let it
	 * reach past that — naming a post to attach to, an author to attribute to,
	 * or a URL for the server to go and fetch — is refused outright.
	 *
	 * @dataProvider data_disallowed_params
	 * @covers ::get_unexpected_params
	 *
	 * @param string $name  Parameter name.
	 * @param mixed  $value Parameter value.
	 * @return void
	 */
	public function test_a_token_cannot_set_anything_it_should_not( string $name, $value ): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token(), [ $name => $value ] );

		$this->assertErrorResponse( 'upload_from_phone_unexpected_params', $response, 400 );
	}

	/**
	 * Data provider.
	 *
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	public function data_disallowed_params(): array {
		return [
			'a post to attach to' => [ 'post', 1 ],
			'an author'           => [ 'author', 1 ],
			'a status'            => [ 'status', 'private' ],
			'a URL to fetch'      => [ 'url', 'https://example.com/image.jpg' ],
			'a description'       => [ 'description', 'Anything at all' ],
		];
	}

	/**
	 * A site without pretty permalinks addresses every REST route through a
	 * `rest_route` query parameter, so it rides along on every request the
	 * phone makes and must not be mistaken for something the caller chose.
	 *
	 * @covers ::get_unexpected_params
	 */
	public function test_the_rest_route_parameter_is_not_mistaken_for_an_unexpected_one(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		wp_set_current_user( 0 );

		$response = $this->upload(
			$upload_request->get_token(),
			[],
			[ 'rest_route' => self::MEDIA_ROUTE ]
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$this->attachment_ids[] = (int) $response->get_data()['id'];
	}

	/**
	 * @covers ::filter_upload_mimes
	 */
	public function test_uploaded_file_must_match_the_allowed_types(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request( [ 'allowed_types' => [ 'video' ] ] );

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token() );

		/*
		 * The refusal comes out of `wp_handle_sideload()`, whose error code and
		 * status are core's business. What matters here is that the file was
		 * turned away and nothing was recorded against the request.
		 */
		$this->assertTrue( $response->is_error(), wp_json_encode( $response->get_data() ) );

		$fresh = Upload_Request::get_by_token( $upload_request->get_token() );
		$this->assertNotNull( $fresh );
		$this->assertSame( [], $fresh->get_attachment_ids() );
	}

	/**
	 * @covers ::check_operation
	 */
	public function test_a_token_cannot_sideload_onto_an_unrelated_attachment(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		$unrelated              = self::factory()->attachment->create_object(
			[
				'file'           => 'unrelated.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_author'    => self::$admin_id,
			]
		);
		$this->attachment_ids[] = $unrelated;

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST', self::MEDIA_ROUTE . '/' . $unrelated . '/sideload' );
		$request->set_param( 'upload_request', $upload_request->get_token() );
		$request->set_param( 'image_size', 'medium' );

		$response = rest_get_server()->dispatch( $request );

		$this->assertErrorResponse( 'upload_from_phone_unknown_attachment', $response, 403 );
	}

	/**
	 * @covers ::check_operation
	 */
	public function test_a_token_cannot_finalize_an_unrelated_attachment(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		$unrelated              = self::factory()->attachment->create_object(
			[
				'file'           => 'unrelated.jpg',
				'post_mime_type' => 'image/jpeg',
				'post_author'    => self::$admin_id,
			]
		);
		$this->attachment_ids[] = $unrelated;

		wp_set_current_user( 0 );

		$request = new WP_REST_Request( 'POST', self::MEDIA_ROUTE . '/' . $unrelated . '/finalize' );
		$request->set_param( 'upload_request', $upload_request->get_token() );

		$response = rest_get_server()->dispatch( $request );

		$this->assertErrorResponse( 'upload_from_phone_unknown_attachment', $response, 403 );
	}

	/**
	 * A file the browser is still cutting sizes for is not handed over yet.
	 *
	 * @covers ::record_attachment
	 */
	public function test_a_client_processed_file_is_withheld_until_it_is_finalized(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		wp_set_current_user( 0 );

		$response = $this->upload(
			$upload_request->get_token(),
			[ 'generate_sub_sizes' => false ]
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$attachment_id          = (int) $response->get_data()['id'];
		$this->attachment_ids[] = $attachment_id;

		$fresh = Upload_Request::get_by_token( $upload_request->get_token() );
		$this->assertNotNull( $fresh );

		$this->assertSame( [ $attachment_id ], $fresh->get_attachment_ids() );
		$this->assertSame( [ $attachment_id ], $fresh->get_pending_attachment_ids() );
		$this->assertSame( [], $fresh->get_ready_attachment_ids() );

		// Finalizing is what says the browser is done with it.
		$finalize = new WP_REST_Request( 'POST', self::MEDIA_ROUTE . '/' . $attachment_id . '/finalize' );
		$finalize->set_param( 'upload_request', $upload_request->get_token() );
		$finalize->set_param( 'sub_sizes', [] );

		$finalized = rest_get_server()->dispatch( $finalize );

		$this->assertFalse( $finalized->is_error(), wp_json_encode( $finalized->get_data() ) );

		$fresh = Upload_Request::get_by_token( $upload_request->get_token() );
		$this->assertNotNull( $fresh );
		$this->assertSame( [], $fresh->get_pending_attachment_ids() );
		$this->assertSame( [ $attachment_id ], $fresh->get_ready_attachment_ids() );
	}

	/**
	 * A file the server processed itself is finished the moment it is created.
	 *
	 * @covers ::record_attachment
	 */
	public function test_a_server_processed_file_is_ready_straight_away(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token() );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$attachment_id          = (int) $response->get_data()['id'];
		$this->attachment_ids[] = $attachment_id;

		$fresh = Upload_Request::get_by_token( $upload_request->get_token() );
		$this->assertNotNull( $fresh );
		$this->assertSame( [], $fresh->get_pending_attachment_ids() );
		$this->assertSame( [ $attachment_id ], $fresh->get_ready_attachment_ids() );
	}

	/**
	 * The exception a token buys lasts one request and no longer.
	 *
	 * @covers ::revoke_access
	 */
	public function test_the_granted_capabilities_do_not_outlive_the_request(): void {
		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request();

		wp_set_current_user( 0 );

		$response = $this->upload( $upload_request->get_token() );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$this->attachment_ids[] = (int) $response->get_data()['id'];

		$this->assertFalse( current_user_can( 'upload_files' ) );

		// And a second upload without a token is refused as it was before.
		$this->assertSame( 401, $this->upload( '' )->get_status() );
	}

	/**
	 * An animated GIF goes up with a video companion the browser converted it
	 * to. That video belongs to the image, so a link that only takes images —
	 * the kind an Image block creates — must still let it through.
	 *
	 * @covers ::filter_upload_mimes
	 * @covers ::get_sideload_mime_types
	 */
	public function test_an_image_only_token_can_sideload_the_video_of_an_animated_gif(): void {
		$video = $this->get_sample_video();

		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request(
			[
				'allowed_types' => [ 'image' ],
				'multiple'      => true,
			]
		);
		$attachment_id  = $this->upload_gif( $upload_request );

		$sideload = $this->sideload_video( $upload_request, $attachment_id, $video );

		$this->assertFalse( $sideload->is_error(), wp_json_encode( $sideload->get_data() ) );
		$this->assertSame( 'animated_video', $sideload->get_data()['image_size'] );

		// Only for its own image, though: the same video is still no upload of its own.
		$this->assertTrue(
			$this->upload_file(
				self::MEDIA_ROUTE,
				$upload_request->get_token(),
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a fixture off local disk.
				(string) file_get_contents( $video ),
				'video.mp4',
				'video/mp4'
			)->is_error()
		);
	}

	/**
	 * The video companion is still a video. Where the person who created the
	 * link may not upload MP4s themselves, the link cannot store one either,
	 * even though the logged-out visitor using it would otherwise be allowed.
	 *
	 * @covers ::filter_upload_mimes
	 * @covers ::get_sideload_mime_types
	 */
	public function test_the_video_of_an_animated_gif_is_bounded_by_the_author(): void {
		$video = $this->get_sample_video();

		wp_set_current_user( self::$admin_id );

		$upload_request = $this->create_upload_request(
			[
				'allowed_types' => [ 'image' ],
				'multiple'      => true,
			]
		);
		$attachment_id  = $this->upload_gif( $upload_request );

		$deny_mp4_to_author = static function ( array $mime_types, $user = null ): array {
			$user_id = $user instanceof \WP_User ? $user->ID : ( is_numeric( $user ) ? (int) $user : 0 );

			if ( self::$admin_id === $user_id ) {
				unset( $mime_types['mp4|m4v'] );
			}

			return $mime_types;
		};

		add_filter( 'upload_mimes', $deny_mp4_to_author, 10, 2 );

		try {
			// The visitor making the request may still upload MP4s.
			$this->assertContains( 'video/mp4', get_allowed_mime_types( 0 ) );

			$sideload = $this->sideload_video( $upload_request, $attachment_id, $video );
		} finally {
			remove_filter( 'upload_mimes', $deny_mp4_to_author, 10 );
		}

		$this->assertTrue( $sideload->is_error(), wp_json_encode( $sideload->get_data() ) );
	}

	/**
	 * Where a site converts images on output, the sizes the browser cuts are
	 * in that format. Since WordPress 7.2 a sideload in the attachment's
	 * output format is exempt from the network's list of allowed upload file
	 * types, and a token must not take that exemption away again.
	 *
	 * The network's list is mimicked here the way multisite applies it, so
	 * that this runs on a single site too.
	 *
	 * @covers ::filter_upload_mimes
	 * @covers ::get_sideload_mime_types
	 */
	public function test_a_token_can_sideload_sub_sizes_in_the_output_format(): void {
		if ( ! function_exists( 'wp_send_document_isolation_policy_header' ) ) {
			$this->markTestSkipped( 'WordPress exempts the output format from the allowed file types since 7.2.' );
		}

		if ( ! wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ) ) {
			$this->markTestSkipped( 'The image editor cannot write WebP.' );
		}

		update_site_option( 'upload_filetypes', 'jpg jpeg png gif' );

		$restrict_to_network_types = static function ( array $mime_types ): array {
			$extensions = explode( ' ', (string) get_site_option( 'upload_filetypes', '' ) );

			return array_filter(
				$mime_types,
				static function ( string $pattern ) use ( $extensions ): bool {
					return array_intersect( explode( '|', $pattern ), $extensions ) !== [];
				},
				ARRAY_FILTER_USE_KEY
			);
		};

		add_filter( 'upload_mimes', $restrict_to_network_types );

		try {
			wp_set_current_user( self::$admin_id );

			$upload_request = $this->create_upload_request( [ 'allowed_types' => [ 'image' ] ] );

			wp_set_current_user( 0 );

			$response = $this->upload( $upload_request->get_token(), [ 'generate_sub_sizes' => false ] );

			$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

			$attachment_id          = (int) $response->get_data()['id'];
			$this->attachment_ids[] = $attachment_id;

			$editor = wp_get_image_editor( DIR_TESTDATA . '/images/canola.jpg' );
			$this->assertNotWPError( $editor );
			$this->assertNotWPError( $editor->resize( 150, 150, true ) );

			$saved = $editor->save( get_temp_dir() . 'canola-150x150.webp', 'image/webp' );
			$this->assertNotWPError( $saved );

			$output_format = static function (): array {
				return [ 'image/jpeg' => 'image/webp' ];
			};

			add_filter( 'image_editor_output_format', $output_format );

			try {
				$sideload = $this->upload_file(
					self::MEDIA_ROUTE . '/' . $attachment_id . '/sideload',
					$upload_request->get_token(),
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a fixture off local disk.
					(string) file_get_contents( $saved['path'] ),
					'canola-150x150.webp',
					'image/webp',
					[
						'image_size'     => 'thumbnail',
						'convert_format' => false,
					]
				);
			} finally {
				remove_filter( 'image_editor_output_format', $output_format );
				wp_delete_file( $saved['path'] );
			}

			$this->assertFalse( $sideload->is_error(), wp_json_encode( $sideload->get_data() ) );
			$this->assertSame( 'image/webp', $sideload->get_data()['mime_type'] );
		} finally {
			remove_filter( 'upload_mimes', $restrict_to_network_types );
			delete_site_option( 'upload_filetypes' );
		}
	}

	/**
	 * Creates an upload request, asserting that it worked.
	 *
	 * @param array $args Optional. Arguments for the upload request.
	 * @return Upload_Request The upload request.
	 *
	 * @phpstan-param array{post?: int, allowed_types?: string[], accept?: string[], multiple?: bool} $args
	 */
	private function create_upload_request( array $args = [] ): Upload_Request {
		$upload_request = Upload_Request::create( $args );

		$this->assertInstanceOf( Upload_Request::class, $upload_request );

		return $upload_request;
	}

	/**
	 * Dispatches an upload of the test suite's sample image to core's endpoint.
	 *
	 * @param string $token        Upload request token, or an empty string to send none.
	 * @param array  $params       Optional. Extra parameters to send with it.
	 * @param array  $query_params Optional. Query parameters to send with it.
	 * @return \WP_REST_Response Response object.
	 *
	 * @phpstan-param array<string, mixed> $params
	 * @phpstan-param array<string, mixed> $query_params
	 */
	private function upload( string $token, array $params = [], array $query_params = [] ) {
		$request = new WP_REST_Request( 'POST', self::MEDIA_ROUTE );

		$request->set_header( 'Content-Type', 'image/jpeg' );
		$request->set_header( 'Content-Disposition', 'attachment; filename=canola.jpg' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a fixture off local disk.
		$request->set_body( file_get_contents( DIR_TESTDATA . '/images/canola.jpg' ) );

		if ( '' !== $token ) {
			$request->set_param( 'upload_request', $token );
		}

		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}

		if ( ! empty( $query_params ) ) {
			$request->set_query_params( $query_params );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Returns the path of the test suite's sample video, or skips the test.
	 *
	 * @return string Path to the video.
	 */
	private function get_sample_video(): string {
		$video = DIR_TESTDATA . '/uploads/small-video.mp4';

		if ( ! file_exists( $video ) ) {
			$this->markTestSkipped( 'The test suite has no sample video.' );
		}

		return $video;
	}

	/**
	 * Uploads a GIF through an upload request, the way the pipeline would.
	 *
	 * Leaves the current user logged out, as the phone is.
	 *
	 * @param Upload_Request $upload_request The upload request.
	 * @return int Attachment ID.
	 */
	private function upload_gif( Upload_Request $upload_request ): int {
		wp_set_current_user( 0 );

		$response = $this->upload_file(
			self::MEDIA_ROUTE,
			$upload_request->get_token(),
			// The smallest GIF there is: one transparent pixel.
			(string) base64_decode( 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- A fixture, not obfuscation.
			'animated.gif',
			'image/gif',
			[ 'generate_sub_sizes' => false ]
		);

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		$attachment_id          = (int) $response->get_data()['id'];
		$this->attachment_ids[] = $attachment_id;

		return $attachment_id;
	}

	/**
	 * Sideloads a video as the `animated_video` companion of an attachment.
	 *
	 * @param Upload_Request $upload_request The upload request.
	 * @param int            $attachment_id  Attachment ID.
	 * @param string         $video          Path to the video.
	 * @return \WP_REST_Response Response object.
	 */
	private function sideload_video( Upload_Request $upload_request, int $attachment_id, string $video ) {
		return $this->upload_file(
			self::MEDIA_ROUTE . '/' . $attachment_id . '/sideload',
			$upload_request->get_token(),
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a fixture off local disk.
			(string) file_get_contents( $video ),
			'animated.mp4',
			'video/mp4',
			[
				'image_size'     => 'animated_video',
				'convert_format' => false,
			]
		);
	}

	/**
	 * Dispatches a file to one of core's media endpoints as a raw request body.
	 *
	 * @param string $route        Route to send it to.
	 * @param string $token        Upload request token.
	 * @param string $contents     File contents.
	 * @param string $filename     File name.
	 * @param string $content_type Mime type to send it as.
	 * @param array  $params       Optional. Extra parameters to send with it.
	 * @return \WP_REST_Response Response object.
	 *
	 * @phpstan-param array<string, mixed> $params
	 */
	private function upload_file( string $route, string $token, string $contents, string $filename, string $content_type, array $params = [] ) {
		$request = new WP_REST_Request( 'POST', $route );

		$request->set_header( 'Content-Type', $content_type );
		$request->set_header( 'Content-Disposition', 'attachment; filename=' . $filename );
		$request->set_body( $contents );
		$request->set_param( 'upload_request', $token );

		foreach ( $params as $name => $value ) {
			$request->set_param( $name, $value );
		}

		return rest_get_server()->dispatch( $request );
	}
}
