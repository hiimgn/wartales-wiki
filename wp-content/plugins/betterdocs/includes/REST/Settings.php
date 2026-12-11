<?php

namespace WPDeveloper\BetterDocs\REST;

use WP_Query;
use WP_REST_Request;
use WPDeveloper\BetterDocs\Admin\CSVExporter;
use WPDeveloper\BetterDocs\Admin\Importer\Parsers\CSV_Parser;
use WPDeveloper\BetterDocs\Admin\Importer\WPImport;
use WPDeveloper\BetterDocs\Admin\ReportEmail;
use WPDeveloper\BetterDocs\Admin\XMLExporter;
use WPDeveloper\BetterDocs\Abilities\Settings\SettingsSchema;
use WPDeveloper\BetterDocs\Core\BaseAPI;
use WPDeveloper\BetterDocs\Dependencies\DI\DependencyException;
use WPDeveloper\BetterDocs\Dependencies\DI\NotFoundException;
use WPDeveloper\BetterDocsChatbot\Core\AIChatbot;
use WPDeveloper\BetterDocs\Core\Settings as CoreSettings;
use WPDeveloper\BetterDocs\Utils\Helper;

class Settings extends BaseAPI {

	/**
	 * Routes that read or replace the whole settings option at once. They expose
	 * every stored secret and every key (role grants, enable_mcp) in one call,
	 * so they stay with administrators even where `edit_docs_settings` has been
	 * handed to other roles.
	 */
	const ADMIN_ONLY_ROUTES = [ 'export-settings', 'import-settings' ];

	public function permission_check( $request = null ): bool {
		if ( $request instanceof WP_REST_Request ) {
			// Lower-cased: WordPress matches routes case-insensitively, so
			// `/Import-Settings` reaches the same handler as `/import-settings`.
			$route = strtolower( basename( untrailingslashit( $request->get_route() ) ) );
			if ( in_array( $route, self::ADMIN_ONLY_ROUTES, true ) ) {
				return current_user_can( 'manage_options' );
			}
		}

		return current_user_can( 'edit_docs_settings' );
	}

    public function register() {
        $this->get( 'settings', [ $this, 'get_settings' ] );
        $this->post( 'dark-mode', [ $this, 'dark_mode' ] );
        $this->post( 'settings', [ $this, 'save_settings' ] );
        $this->post( 'plugin_insights', [ $this, 'plugin_insights' ] );
        $this->post( 'create-sample-docs', [$this, 'sample_docs'] );
        $this->post( 'reporting-test', [ $this, 'test_reporting' ] );
        $this->post( 'export-docs', [ $this, 'export_docs' ] );
        $this->post( 'export-settings', [ $this, 'export_settings' ] );
        $this->post( 'import-docs', [ $this, 'import_docs' ] );
        $this->post( 'import-settings', [ $this, 'import_settings' ] );
        $this->post( 'parse-xml', [ $this, 'parse_xml' ] );
        $this->post( 'parse-csv', [ $this, 'parse_csv' ] );
        $this->post( 'migrate', [ $this, 'migrate_plugins' ] );
        $this->post( 'helpscout-migration', [$this, 'helpscout_migration'] );
        $this->post( 'dashboard-mode', [$this, 'dashboard_mode'] );
        $this->post( 'quick-setup/skip', [ $this, 'skip_quick_setup' ] );
    }

	public function dashboard_mode( WP_REST_Request $request ) {
		$mode = $request->get_param( 'dashboard_mode' );
		return update_option( 'dashboard_mode', $mode );
	}

	/**
	 * Retire the Quick Setup wizard without running it: the wizard's
	 * "Exit Setup" link. Finishing the wizard does the same through
	 * Settings::save_settings() (#250).
	 */
	public function skip_quick_setup(): bool {
		update_option( 'betterdocs_quick_setup', 'done', false );

		return true;
	}

	public function dark_mode( WP_REST_Request $request ): bool {
		$dark_mode = rest_sanitize_boolean( $request->get_param( 'mode' ) );

		if ( betterdocs()->settings->save( 'dark_mode', $dark_mode ) ) {
			return true;
		}

		return false;
	}

	public function sample_docs( WP_REST_Request $request ) {
		$action = $request->get_param( 'action' );

		if ( $action == 'create-dummy-data' ) {
			$file             = BETTERDOCS_ABSPATH . 'assets/static/admin/images/BetterDocs-sample-data.csv';
			$args             = [
				'fetch_attachments' => true,
				'action'            => '',
				'existing_slug'     => '',
				'file_type'         => 'text/csv'
			];
			$wp_import_object = new WPImport( $file, $args );
			return $wp_import_object->run();
		}
	}

    public function export_docs( WP_REST_Request $request ) {
        $data = $request->get_params();

        // The Export screen posts every selection list, but one can arrive
        // missing or null while the form re-renders, and reading [0] off it was
        // a PHP warning (a 500 under stricter settings) and the "Could not get a
        // valid response from the server" toast (#105). A value that is missing
        // is the field's own default, which is what the screen showed: "all",
        // .xml and FAQs included.
        $export_type = $this->export_param( $data, 'export_type', 'docs' );
        $file_type   = $this->export_param( $data, 'file_type', 'xml' );
        $export_docs = $this->export_selection( $data, 'export_docs' );
        $categories  = $this->export_selection( $data, 'export_categories' );
        $kbs         = $this->export_selection( $data, 'export_kbs' );
        $glossaries  = $this->export_selection( $data, 'export_glossaries' );

        // There is an exporter for these two only; anything else left $exporter
        // undefined and fataled on ->run().
        if ( ! in_array( $file_type, [ 'xml', 'csv' ], true ) ) {
            return $this->import_export_error( __( 'Choose .xml or .csv as the export file type.', 'betterdocs' ) );
        }

        $args = [
            'include_post_featured_image_as_attachment' => true,
            'status'                                    => 'publish',
            'content'                                   => $export_type,
            'selected_docs'                             => $export_docs,
            'include_faq'                               => rest_sanitize_boolean( $data['enable_export_faq'] ?? true ),
        ];

		if ( 'docs' === $export_type && 'all' !== $export_docs[0] ) {
			$args['post__in'] = $export_docs;
		}

		if ( 'doc_category' === $export_type || 'knowledge_base' === $export_type ) {
			$args['content'] = 'docs';
		}

		if ( 'doc_category' === $export_type && 'all' !== $categories[0] ) {
			$args['category_terms'] = $categories;
		} else if ( 'knowledge_base' === $export_type && 'all' !== $kbs[0] ) {
			$args['kb_terms'] = $kbs;
		}

		if ( 'glossaries' === $export_type && 'all' !== $glossaries[0] ) {
			$args['glossary_terms'] = $glossaries;
			unset( $args['selected_docs'] );
		}

        $exporter = 'csv' === $file_type ? new CSVExporter( $args ) : new XMLExporter( $args );

		return $exporter->run();
	}

	/**
	 * A scalar Export screen value, or its default when missing or empty.
	 *
	 * @param array  $data
	 * @param string $key
	 * @param string $default
	 * @return string
	 */
	private function export_param( array $data, string $key, string $default ): string {
		$value = $data[ $key ] ?? null;

		return is_scalar( $value ) && '' !== (string) $value ? (string) $value : $default;
	}

	/**
	 * An Export screen selection list, never empty: `[ 'all' ]` (the field's
	 * default) when it is missing, null or empty. A lone value becomes a list.
	 *
	 * @param array  $data
	 * @param string $key
	 * @return array
	 */
	private function export_selection( array $data, string $key ): array {
		$value = $data[ $key ] ?? null;

		if ( is_array( $value ) ) {
			$value = array_values( array_filter( $value, 'is_scalar' ) );
		} elseif ( is_scalar( $value ) && '' !== (string) $value ) {
			$value = [ $value ];
		} else {
			$value = [];
		}

		return empty( $value ) ? [ 'all' ] : $value;
	}

	/**
	 * An Import/Export failure the screens can show. The Export and settings
	 * buttons read `status` / `message`; the docs importer's own replies carry
	 * `errors`, so both are set.
	 *
	 * @param string $message
	 * @return array
	 */
	private function import_export_error( string $message ): array {
		return [
			'status'  => 'error',
			'message' => $message,
			'errors'  => [ $message ],
		];
	}

	/**
	 * The uploaded `file` of an import request, or a message saying why there
	 * is none. A request with no file (or a failed upload) read
	 * $files['file']['tmp_name'] off null and fataled further down (#105).
	 *
	 * @param WP_REST_Request $request
	 * @return array|string The `file` entry of $_FILES, or an error message.
	 */
	private function uploaded_import_file( WP_REST_Request $request ) {
		$files = $request->get_file_params();
		$file  = $files['file'] ?? null;

		if ( ! is_array( $file ) || empty( $file['tmp_name'] ) ) {
			return __( 'Choose a file to import.', 'betterdocs' );
		}

		if ( isset( $file['error'] ) && UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return __( 'The file could not be uploaded. Please try again.', 'betterdocs' );
		}

		return $file;
	}

    public function export_settings( WP_REST_Request $request ): array {
        $betterdocs_settings = get_option( 'betterdocs_settings' );
        $betterdocs_settings = is_array( $betterdocs_settings ) ? $betterdocs_settings : [];

        // An export file gets shared, attached to tickets and moved between
        // sites: never put credentials in it. Secret keys are left out
        // entirely, and import_settings() keeps the stored ones.
        foreach ( self::secret_setting_keys() as $secret_key ) {
            unset( $betterdocs_settings[ $secret_key ] );
        }

        $json_str            = json_encode( $betterdocs_settings, JSON_PRETTY_PRINT );
        $file_name           = 'betterdocs-settings.json';

		return [
			'success' => true,
			'data'    => [
				'filename' => $file_name,
				'filetype' => 'text/json',
				'download' => $json_str,
			]
		];
	}

	public function import_settings( WP_REST_Request $request ): array {
		$settings = $request->get_param( 'settings' );
		// Decode the JSON data into a PHP array
		$settings = json_decode( (string) $settings, true );

		// An export is a JSON object of setting keys. Drop numeric keys: a JSON
		// list (or an object keyed "0", "1" …) is not settings, and used to be
		// merged in as keys 0, 1 … of the option.
		if ( is_array( $settings ) ) {
			$settings = array_filter( $settings, 'is_string', ARRAY_FILTER_USE_KEY );
		}

		// The Import button only reports a failure when the body says
		// `status: error`; anything else, the old `failed` included, showed
		// "Import completed successfully." (#240).
		if ( ! is_array( $settings ) || empty( $settings ) ) {
			return [
				'status'  => 'error',
				'message' => __( 'This file is not a BetterDocs settings export. Your settings were not changed.', 'betterdocs' )
			];
		}

		// Never take a secret from the file: exports leave secrets out, and the
		// stored ones stay. migration_step would start a KB migration on save.
		foreach ( self::secret_setting_keys() as $secret_key ) {
			unset( $settings[ $secret_key ] );
		}
		unset( $settings['migration_step'], $settings['_active_tab'] );

		// Save through the same path as the Settings screen: it merges over what is
		// stored, applies the role, Pro-key and secret rules, and fires
		// betterdocs::settings::saved, so imported slugs flush the rewrite rules.
		// Writing the option directly skipped all of that.
		$result = betterdocs()->settings->save_settings( $settings );

		if ( is_wp_error( $result ) ) {
			return [
				'status'  => 'error',
				'message' => $result->get_error_message()
			];
		}

		return [
			'status' => 'success'
		];
	}

	/**
	 * Every setting key that holds a credential: the AI provider keys, the MCP
	 * secret list (which Pro and add-ons extend) and their Git/OAuth secrets.
	 *
	 * @since 4.9.6
	 *
	 * @return string[]
	 */
	private static function secret_setting_keys(): array {
		return CoreSettings::secret_setting_keys();
	}

	public function import_docs( WP_REST_Request $request ): array {
		$existing_slug = $request->get_param( 'existing_slug' );
		$action        = $request->get_param( 'action' );

		$upload = $this->uploaded_import_file( $request );
		if ( ! is_array( $upload ) ) {
			return $this->import_export_error( $upload );
		}

		$args = [
			'fetch_attachments' => true,
			'existing_slug'     => $existing_slug,
			'action'            => $action,
			'file_type'         => $upload['type'] ?? '',
			// The original upload name (with its extension) is the reliable
			// signal for choosing the parser; the browser-reported MIME on
			// $upload['type'] is not.
			'file_name'         => $upload['name'] ?? ''
		];

		$wp_importer = new WPImport( $upload['tmp_name'], $args );

		return $wp_importer->run();
	}

	public function parse_xml( WP_REST_Request $request ): array {
		// The slugs from the uploaded file; none (or not a list) means none to
		// check, not array_intersect() on null (#105).
		$slugs               = $request->get_param( 'posts' );
		$slugs               = is_array( $slugs ) ? array_values( array_filter( $slugs, 'is_scalar' ) ) : [];
		$existing_post_slugs = $slugs ? $this->get_existing_slugs( $slugs ) : [];

		// Output the array of existing post slugs
		return [
			'status' => 'success',
			'data'   => $existing_post_slugs,
		];
	}

	public function parse_csv( WP_REST_Request $request ): array {
		$upload = $this->uploaded_import_file( $request );
		if ( ! is_array( $upload ) ) {
			return $this->import_export_error( $upload );
		}

		$parser = new CSV_Parser();
		$parsed = $parser->parse( $upload['tmp_name'] );

		$existing_post_slugs = [];

		if ( isset( $parsed['posts'] ) && is_array( $parsed['posts'] ) ) {
			$post_names = array_map(
				function ( $post ) {
					return $post['post_name'];
				},
				$parsed['posts']
			);

			$existing_post_slugs = $this->get_existing_slugs( $post_names );
		}

		return [
			'status' => 'success',
			'data'   => $existing_post_slugs,
		];
	}

	public function migrate_plugins( WP_REST_Request $request ): array {
		betterdocs()->kbmigration->migrate();

		return [
			'status' => 'success'
		];
	}

	public function helpscout_migration( WP_REST_Request $request ) {
		$api_key       = $request->get_param( 'helpscout_api_key' );
		$collection_id = $request->get_param( 'helpscout_collection_id' );

		if ( ! $api_key || ! $collection_id ) {
			return [
				'status'  => 'error',
				'message' => esc_html__( 'Please provide both API Key and Collection ID', 'betterdocs' )
			];
		}

		$api_endpoint = 'https://docsapi.helpscout.net/v1/collections/' . $collection_id . '/articles?pageSize=1';

		$headers = array(
			'Authorization' => 'Basic ' . base64_encode( $api_key . ':X' ),
			'Content-Type'  => 'application/json',
		);

		$initial_response = wp_remote_get( $api_endpoint, array( 'headers' => $headers ) );

		// Reading the response code off a WP_Error (HelpScout unreachable, DNS,
		// timeout) was a fatal error (#245).
		if ( is_wp_error( $initial_response ) ) {
			// The transport detail (cURL error text) is for the site's log, not the screen.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated diagnostic.
				error_log( '[BetterDocs] Help Scout migration request failed: ' . $initial_response->get_error_message() );
			}

			return [
				'status'  => 'error',
				'message' => esc_html__( 'Could not reach Help Scout. Please check that your site can connect to the internet and try again.', 'betterdocs' )
			];
		}

		$response_code = (int) wp_remote_retrieve_response_code( $initial_response );

		if ( in_array( $response_code, [ 401, 403, 404 ], true ) ) {
			return [
				'status'  => 'error',
				'message' => esc_html__( 'Unauthorized API Key or Collection ID', 'betterdocs' )
			];
		}

		// Only a 2xx proves the key and collection work. A 429 or 5xx used to fall
		// through and queue a background migration with credentials nobody had
		// checked, which then failed silently (#105).
		if ( 429 === $response_code ) {
			return [
				'status'  => 'error',
				'message' => esc_html__( 'Help Scout is limiting requests right now. Please wait a minute and try again.', 'betterdocs' )
			];
		}

		if ( $response_code < 200 || $response_code >= 300 ) {
			return [
				'status'  => 'error',
				'message' => sprintf(
					/* translators: %d: HTTP status code returned by the Help Scout API. */
					esc_html__( 'Help Scout returned an error (HTTP %d). Please try again later.', 'betterdocs' ),
					$response_code
				)
			];
		}

		// Enqueue migration task
		betterdocs()->backgroundProccessor->push_to_queue(
			array(
				'headers'          => $headers,
				'initial_response' => $initial_response,
				'api_key'          => $api_key,
				'collection_id'    => $collection_id,
				// The queue runs without a logged-in user; the docs belong to
				// whoever started the migration (#244).
				'author_id'        => get_current_user_id()
			)
		)->save();

		// Start processing the queue
		betterdocs()->backgroundProccessor->dispatch();

		return [
			'status'  => 'success',
			'message' => esc_html__( 'Migration process has started in the background.', 'betterdocs' )
		];
	}

	public function get_existing_slugs( $slugs ) {
		// Initialize the array for existing post slugs
		$existing_post_slugs = [];

		// Initialize the query arguments
		$args = [
			'post_type'      => [ 'docs', 'betterdocs_faq' ], // Change 'post' to your custom post type if applicable
			'post_status'    => 'publish',
			'posts_per_page' => -1, // Retrieve all posts
			'fields'         => 'ids', // Retrieve only post IDs to reduce memory usage
		];

		// Create a new instance of WP_Query
		$query = new WP_Query( $args );

		// Get an array of post slugs from the query
		$all_post_slugs = array_map(
			function ( $post_id ) {
				return get_post_field( 'post_name', $post_id );
			},
			$query->posts
		);

		// Restore original post data
		wp_reset_postdata();

		// Find the intersection of the two arrays to get existing post slugs
		return array_intersect( $slugs, $all_post_slugs );
	}

	public function insights(): bool {
		return true;
	}

	public function get_settings(): array {
		$settings = betterdocs()->settings->get_all( true );

		// Never hand raw API keys back over REST. The route is already gated to
		// `edit_docs_settings` (see permission_check() above), but get_all( true ) returned
		// UNMASKED values, so an authorized admin still received every key in full — the admin
		// UI only ever needs the masked form. Mask for managers, and strip entirely for anyone
		// else as defense-in-depth should that capability gate ever loosen. Mirrors the
		// admin-page localizer (Core\Settings::enqueue()) so the masked-key save round-trip
		// stays consistent.
		// Every stored secret, not only the AI keys: Pro's reCAPTCHA secret, Git token,
		// GA4 API secret and MaxMind licence key live in the same option.
		$sensitive_api_keys = self::secret_setting_keys();
		$can_manage         = current_user_can( 'edit_docs_settings' );
		foreach ( $sensitive_api_keys as $api_key_field ) {
			if ( ! isset( $settings[ $api_key_field ] ) ) {
				continue;
			}
			if ( ! $can_manage ) {
				unset( $settings[ $api_key_field ] );
				continue;
			}
			if ( ! empty( $settings[ $api_key_field ] ) ) {
				$settings[ $api_key_field ] = Helper::mask_api_key( $settings[ $api_key_field ] );
			}
		}

		return $settings;
	}

	public function save_settings( WP_REST_Request $request ) {
		$params = $request->get_params();
		$result = betterdocs()->settings->save_settings( $params );
		if ( is_wp_error( $result ) ) {
			return $this->error( $result->get_error_code(), $result->get_error_message(), 400 );
		}
		if ( $result ) {
			// Core\Settings::fallback_slugs() turns the built-in docs page back on when it
			// was switched off without a custom Docs Page. Say so instead of letting the
			// toggle silently flip back on the next load.
			if ( array_key_exists( 'builtin_doc_page', $params ) && ! rest_sanitize_boolean( $params['builtin_doc_page'] )
				&& rest_sanitize_boolean( betterdocs()->settings->get_raw_field( 'builtin_doc_page', true ) ) ) {
				return $this->success(
					[
						'notice'  => 'builtin_doc_page_restored',
						'message' => __( 'Settings saved, but the Built-in Documentation Page was turned back on because no Docs Page is selected. Select a page under "Docs Page" to use your own page instead.', 'betterdocs' )
					]
				);
			}

			return $this->success( __( 'Settings Saved!', 'betterdocs' ) );
		}

		return $this->error( 'nothing_changed', __( 'There are no changes to be saved.', 'betterdocs' ), 200 );
	}

	/**
	 * @throws NotFoundException
	 * @throws DependencyException
	 */
	public function test_reporting( $request ) {
		return $this->container->get( ReportEmail::class )->test_email_report( $request );
	}

	public function do_wizard_tracking(): bool {
		$insights = betterdocs()->admin->plugin_insights( true );
		// Get our data
		$insights->schedule_tracking();
		$insights->set_is_tracking_allowed( true, 'betterdocs' );
		if ( $insights->do_tracking( true ) ) {
			$insights->update_block_notice( 'betterdocs' );
		}
		if ( ! isset( $_COOKIE['betterdocs_insights_allowed'] ) ) {
			setcookie( 'betterdocs_insights_allowed', true, time() + ( 30 * 24 * 60 * 60 ), '/' );
		}
		return true;
	}

	public function plugin_insights( $request ) {
		if ( $this->do_wizard_tracking() ) {
			wp_send_json_success( 'done' );
		}
		wp_send_json_error( 'Something went wrong.' );
	}
}
