<?php
/**
 * File to handle support for the Google Cloud Storage platform.
 *
 * @package external-files-from-google-cloud-storage
 */

namespace ExternalFilesFromGoogleCloudStorage;

// prevent direct access.
defined( 'ABSPATH' ) || exit;

use easySettingsForWordPress\Fields\Button;
use easySettingsForWordPress\Fields\Text;
use easySettingsForWordPress\Fields\Textarea;
use easySettingsForWordPress\Fields\TextInfo;
use easySettingsForWordPress\Page;
use easySettingsForWordPress\Section;
use easySettingsForWordPress\Tab;
use Exception;
use ExternalFilesFromGoogleCloudStorage\GoogleCloudStorage\Export;
use ExternalFilesInMediaLibrary\ExternalFiles\Export_Base;
use ExternalFilesInMediaLibrary\ExternalFiles\ImportDialog;
use ExternalFilesInMediaLibrary\Plugin\Admin\Directory_Listing;
use easyDirectoryListingForWordPress\Crypt;
use ExternalFilesInMediaLibrary\Plugin\Helper;
use ExternalFilesInMediaLibrary\Plugin\Log;
use ExternalFilesInMediaLibrary\Plugin\Settings;
use ExternalFilesInMediaLibrary\Services\Service;
use ExternalFilesInMediaLibrary\Services\Service_Base;
use Google\Cloud\Core\Exception\ServiceException;
use Google\Cloud\Storage\Bucket;
use Google\Cloud\Storage\StorageClient;
use Psr\Http\Client\NetworkExceptionInterface;
use WP_Error;
use WP_User;

/**
 * Object to handle support for this platform.
 */
class GoogleCloudStorage extends Service_Base implements Service {
	/**
	 * List of the callbacks to encrypt and decrypt settings with their context.
	 *
	 * @var array<string,callable>
	 */
	private array $crypt_callbacks = array();

	/**
	 * The sizes of the first files in the bucket during the connection test, with their names as key.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $connection_test_files = null;

	/**
	 * The error during listing the bucket for the connection test.
	 *
	 * @var Exception|null
	 */
	private ?Exception $connection_test_error = null;

	/**
	 * Return whether the user settings of this service are encrypted with a context.
	 *
	 * The main plugin saves the user settings with the context "usermeta:efml_<name>", if this returns true.
	 *
	 * @return bool
	 */
	public function is_crypt_context_supported(): bool {
		return true;
	}

	/**
	 * Return the callback to encrypt ("save") or decrypt ("read") a setting with its context.
	 *
	 * Values saved without context (by older versions) stay readable. With a main plugin, which does not
	 * support contexts, the callbacks without context are used.
	 *
	 * @param string $type    The type: "save" or "read".
	 * @param string $context The context, e.g. "option:" and the name of the option.
	 *
	 * @return callable
	 */
	protected function get_crypt_callback( string $type, string $context ): callable {
		// return the callback, if it has been created before (the same object is needed for has_filter()).
		$key = $type . ':' . $context;
		if ( isset( $this->crypt_callbacks[ $key ] ) ) {
			return $this->crypt_callbacks[ $key ];
		}

		// get the crypt object.
		$crypt_obj = Crypt::get_instance();

		// create the callback.
		if ( 'save' === $type ) {
			$callback = method_exists( $crypt_obj, 'get_save_callback' ) ? $crypt_obj->get_save_callback( $context ) : array( $this, 'encrypt_value' );
		} else {
			$callback = method_exists( $crypt_obj, 'get_read_callback' ) ? $crypt_obj->get_read_callback( $context ) : array( $this, 'decrypt_value' );
		}

		// remember and return it.
		$this->crypt_callbacks[ $key ] = $callback;
		return $callback;
	}

	/**
	 * The object name.
	 *
	 * @var string
	 */
	protected string $name = 'google-cloud-storage';

	/**
	 * List of fields, which identify the target of this service.
	 *
	 * If the credentials are defined via constants incl. a bucket, saved external sources for other buckets
	 * could not be used. Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @var array<int,string>
	 */
	protected array $constants_target_fields = array( 'bucket' );

	/**
	 * The public label.
	 *
	 * @var string
	 */
	protected string $label = 'Google Cloud Storage';

	/**
	 * Slug of settings tab.
	 *
	 * @var string
	 */
	protected string $settings_sub_tab = 'eml_googlecloudstorage';

	/**
	 * Instance of actual object.
	 *
	 * @var ?GoogleCloudStorage
	 */
	private static ?GoogleCloudStorage $instance = null;

	/**
	 * Constructor, not used as this a Singleton object.
	 */
	private function __construct() {}

	/**
	 * Prevent cloning of this object.
	 *
	 * @return void
	 */
	private function __clone() {}

	/**
	 * Return instance of this object as singleton.
	 *
	 * @return GoogleCloudStorage
	 */
	public static function get_instance(): GoogleCloudStorage {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Run during activation of the plugin.
	 *
	 * @return void
	 */
	public function activation(): void {}

	/**
	 * Initialize this object.
	 *
	 * @return void
	 */
	public function init(): void {
		// use parent initialization.
		parent::init();

		// add settings.
		add_action( 'init', array( $this, 'init_google_cloud_storage' ), 30 );

		// use the protocol in each request, e.g. for private files via the proxy and for exports of uploads by users
		// without the capability for this service. Only if the main plugin checks the capability for imports via the
		// protocol (External Files in Media Library 6.0.0 or newer), otherwise only for users with the capability.
		$protocol_in_each_request = method_exists( '\ExternalFilesInMediaLibrary\ExternalFiles\Protocol_Base', 'is_import_allowed_for_user' ); // @phpstan-ignore function.alreadyNarrowedType
		if ( $protocol_in_each_request ) {
			add_filter( 'efml_protocols', array( $this, 'add_protocol' ) );
		}

		// bail if user has no capability for this service.
		if ( ! $this->is_import_allowed() ) {
			return;
		}

		// set title.
		$this->title = __( 'Choose file(s) from your Google Cloud Storage', 'external-files-from-google-cloud-storage' ); // @phpstan-ignore property.notFound

		// use the protocol for users with the capability, if the main plugin does not check it for imports.
		if ( ! $protocol_in_each_request ) {
			add_filter( 'efml_protocols', array( $this, 'add_protocol' ) );
		}

		// use our own hooks.
		add_filter( 'efmlgcs_service_googlecloudstorage_hide_file', array( $this, 'prevent_not_allowed_files' ), 10, 3 );
		add_filter( 'efml_directory_listing', array( $this, 'prepare_tree_building' ), 20, 3 );

		// use hooks.
		add_action( 'show_user_profile', array( $this, 'add_user_settings' ) );
		add_action( 'personal_options_update', array( $this, 'save_user_settings' ) );
	}

	/**
	 * Add settings for Google Cloud Storage support.
	 *
	 * @return void
	 */
	public function init_google_cloud_storage(): void {
		// bail if user has no capability for this service.
		if ( ! Helper::is_cli() && ! current_user_can( 'efml_cap_' . $this->get_name() ) ) {
			return;
		}

		// bail if settings object is missing.
		if ( ! class_exists( '\easySettingsForWordPress\Settings' ) ) {
			return;
		}

		// get the settings object.
		$settings_obj = Settings::get_instance()->get_settings_obj();

		// get the settings page.
		$settings_page = $settings_obj->get_page( \ExternalFilesInMediaLibrary\Plugin\Settings::get_instance()->get_menu_slug() );

		// bail if page does not exist.
		if ( ! $settings_page instanceof Page ) {
			return;
		}

		// get tab for services.
		$services_tab = $settings_page->get_tab( $this->get_settings_tab_slug() );

		// bail if tab does not exist.
		if ( ! $services_tab instanceof Tab ) {
			return;
		}

		// add the new tab for settings.
		$tab = $services_tab->get_tab( $this->get_settings_subtab_slug() );

		// bail if tab does not exist.
		if ( ! $tab instanceof Tab ) {
			return;
		}

		// add the section for file statistics.
		$section = $tab->get_section( 'section_' . $this->get_name() . '_main' );

		// bail if tab does not exist.
		if ( ! $section instanceof Section ) {
			return;
		}

		// add setting for insert-field.
		if ( defined( 'EFML_ACTIVATION_RUNNING' ) || $this->is_mode( 'global' ) ) {
			// show hint if the value is defined via constant, otherwise the setting.
			if ( ! $this->show_constant_hint( $section, 'authentication_json', __( 'Authentication JSON', 'external-files-from-google-cloud-storage' ) ) ) {
				$setting = $settings_obj->add_setting( 'eml_google_cloud_storage_json' );
				$setting->set_section( $section );
				$setting->set_autoload( false );
				$setting->set_type( 'string' );
				$setting->set_read_callback( $this->get_crypt_callback( 'read', 'option:eml_google_cloud_storage_json' ) );
				$setting->set_save_callback( $this->get_crypt_callback( 'save', 'option:eml_google_cloud_storage_json' ) );
				$field = new Textarea( $settings_obj );
				$field->set_title( __( 'Authentication JSON', 'external-files-from-google-cloud-storage' ) );
				/* translators: %1$s will be replaced by a URL. */
				$field->set_description( sprintf( __( 'Get the authentication JSON by editing your service account <a href="%1$s" target="_blank">here (opens in a new window)</a>.', 'external-files-from-google-cloud-storage' ), $this->get_console_url() ) );
				$field->set_sanitize_callback( array( $this, 'validate_json' ) );
				$setting->set_field( $field );
			}

			// show hint if the value is defined via constant, otherwise the setting.
			if ( ! $this->show_constant_hint( $section, 'bucket', __( 'Bucket', 'external-files-from-google-cloud-storage' ) ) ) {
				// add setting for the bucket.
				$setting = $settings_obj->add_setting( 'eml_google_cloud_storage_bucket' );
				$setting->set_section( $section );
				$setting->set_autoload( false );
				$setting->set_type( 'string' );
				$setting->set_default( '' );
				$field = new Text( $settings_obj );
				$field->set_title( __( 'Bucket', 'external-files-from-google-cloud-storage' ) );
				$field->set_description( __( 'Set the name of the bucket to use for external files. Leave this field empty if you want to connect to different buckets.', 'external-files-from-google-cloud-storage' ) );
				$setting->set_field( $field );
			}

			// show button to go to the files.
			$setting = $settings_obj->add_setting( 'eml_google_cloud_storage_goto' );
			$setting->set_section( $section );
			$setting->prevent_export( true );
			$field = new Button( $settings_obj );
			$field->set_title( __( 'Files in storage', 'external-files-from-google-cloud-storage' ) );
			$field->set_button_title( __( 'View and import files', 'external-files-from-google-cloud-storage' ) );
			$field->set_button_url( Directory_Listing::get_instance()->get_view_directory_url( $this ) );
			$setting->set_field( $field );
		}

		if ( $this->is_mode( 'user' ) ) {
			$setting = $settings_obj->add_setting( 'eml_google_cloud_credential_location_hint' );
			$setting->set_section( $section );
			$setting->set_show_in_rest( false );
			$setting->prevent_export( true );
			$field = new TextInfo( $settings_obj );
			$field->set_title( __( 'Hint', 'external-files-from-google-cloud-storage' ) );
			/* translators: %1$s will be replaced by a URL. */
			$field->set_description( sprintf( __( 'Each user will find its settings in his own <a href="%1$s">user profile</a>.', 'external-files-from-google-cloud-storage' ), $this->get_config_url() ) );
			$setting->set_field( $field );
		}
	}

	/**
	 * Enable WP CLI for Google Cloud Storage tasks.
	 *
	 * @return void
	 */
	public function cli(): void {}

	/**
	 * Validate the given JSON-string.
	 *
	 * @param string|null $json The string to validate as JSON.
	 *
	 * @return string
	 */
	public function validate_json( ?string $json ): string {
		// convert to string.
		if ( ! is_string( $json ) ) {
			return '';
		}

		// bail if empty string is given.
		if ( empty( $json ) ) {
			return '';
		}

		// check for encrypted value.
		$decrypted_value = call_user_func( $this->get_crypt_callback( 'read', 'option:eml_google_cloud_storage_json' ), $json );
		if ( ! empty( $decrypted_value ) ) {
			$json = $decrypted_value;
		}

		// decode the string.
		$array = json_decode( $json, true );

		// bail on error.
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			// show error.
			add_settings_error( 'eml_google_cloud_storage_json', 'eml_google_cloud_storage_json', __( '<strong>Given JSON is not valid!</strong> Please use the JSON given to you by Google Cloud.', 'external-files-from-google-cloud-storage' ) );

			// return empty string.
			return '';
		}

		// bail if necessary data for Google Cloud Storage are not included in the array.
		if ( ! isset( $array['type'] ) ) {
			// show error.
			add_settings_error( 'eml_google_cloud_storage_json', 'eml_google_cloud_storage_json', __( '<strong>Given JSON is not valid!</strong> Please use the JSON given to you by Google Cloud.', 'external-files-from-google-cloud-storage' ) );

			// return empty string.
			return '';
		}

		// return the valid JSON.
		return $json;
	}

	/**
	 * Return the authentication JSON string.
	 *
	 * @return string
	 */
	private function get_authentication_json(): string {
		// use the value of the constant, if set.
		$constant_value = $this->get_constant_value_if_supported( 'authentication_json' );
		if ( ! is_null( $constant_value ) ) {
			return $constant_value;
		}

		// get from global setting, if this is enabled.
		if ( $this->is_mode( 'global' ) ) {
			// get the value.
			$json = (string) get_option( 'eml_google_cloud_storage_json' );

			// return the value, if it is already decrypted during reading (only if the setting is registered).
			if ( false !== has_filter( 'option_eml_google_cloud_storage_json', $this->get_crypt_callback( 'read', 'option:eml_google_cloud_storage_json' ) ) ) {
				return $json;
			}

			// return the decrypted value.
			return call_user_func( $this->get_crypt_callback( 'read', 'option:eml_google_cloud_storage_json' ), $json );
		}

		// get user-specific setting, if this is enabled.
		if ( $this->is_mode( 'user' ) ) {
			// get current user.
			$user = $this->get_user();

			// bail if user is not available.
			if ( ! $user instanceof WP_User ) { // @phpstan-ignore instanceof.alwaysTrue
				return '';
			}

			// get the value.
			return Crypt::get_instance()->decrypt( (string) get_user_meta( $user->ID, 'efml_google_cloud_storage_json', true ), 'usermeta:efml_google_cloud_storage_json' ); // @phpstan-ignore class.notFound
		}

		// return nothing.
		return '';
	}

	/**
	 * Return the bucket name.
	 *
	 * @return string
	 */
	public function get_bucket_name(): string {
		// use the setting from fields incl. the values of constants, if set.
		if ( ! empty( $this->fields ) ) {
			$fields = $this->get_fields();
			if ( ! empty( $fields['bucket']['value'] ) && is_string( $fields['bucket']['value'] ) ) {
				return $fields['bucket']['value'];
			}
		}

		// use the value of the constant, if set.
		$constant_value = $this->get_constant_value_if_supported( 'bucket' );
		if ( ! is_null( $constant_value ) ) {
			return $constant_value;
		}

		// get from global setting, if this is enabled.
		if ( $this->is_mode( 'global' ) ) {
			return (string) get_option( 'eml_google_cloud_storage_bucket' );
		}

		// get user-specific setting, if this is enabled.
		if ( $this->is_mode( 'user' ) ) {
			// get the user set on an object.
			$user = $this->get_user();

			// bail if user is not available.
			if ( ! $user instanceof WP_User ) { // @phpstan-ignore instanceof.alwaysTrue
				return '';
			}

			// return the value.
			return Crypt::get_instance()->decrypt( (string) get_user_meta( $user->ID, 'efml_google_cloud_storage_bucket', true ), 'usermeta:efml_google_cloud_storage_bucket' ); // @phpstan-ignore class.notFound
		}

		// return nothing.
		return '';
	}

	/**
	 * Return the list of required fields, which must all be defined via constants to use any constant.
	 *
	 * Only the authentication JSON is required, as the bucket is optional to connect to different buckets.
	 *
	 * @return array<int,string>
	 */
	public function get_required_fields_for_constants(): array {
		return array_values( array_diff( parent::get_required_fields_for_constants(), array( 'bucket' ) ) );
	}

	/**
	 * Return the value of a field defined via constant, if the main plugin supports this.
	 *
	 * Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @param string $field_name The name of the field.
	 *
	 * @return string|null
	 */
	private function get_constant_value_if_supported( string $field_name ): ?string {
		// bail if the main plugin does not support constants.
		if ( ! method_exists( $this, 'get_constant_value' ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return null;
		}

		// return the value.
		return $this->get_constant_value( $field_name );
	}

	/**
	 * Show a non-editable hint instead of a setting, if the value of the given field is defined via constant.
	 *
	 * @param Section $section    The section for the setting.
	 * @param string  $field_name The name of the field.
	 * @param string  $title      The title of the setting.
	 *
	 * @return bool True if the hint has been added, false if the setting should be added.
	 */
	protected function show_constant_hint( Section $section, string $field_name, string $title ): bool {
		// bail if the main plugin does not support this (requires "External Files in Media Library" 6.0.0 or newer).
		if ( ! method_exists( $this, 'add_constant_hint_setting' ) ) { // @phpstan-ignore function.alreadyNarrowedType
			return false;
		}

		// add the hint, if the value is defined via constant.
		return $this->add_constant_hint_setting( $section, $field_name, $title );
	}

	/**
	 * Set a pseudo-directory to force the directory listing.
	 *
	 * @return string
	 */
	public function get_directory(): string {
		// bail if directory is set on the object.
		if ( ! empty( $this->directory ) ) {
			return $this->directory;
		}

		// use default URL if no bucket is given.
		if ( empty( $this->get_bucket_name() ) ) {
			return 'https://www.googleapis.com/storage/';
		}

		// return the directory URL.
		return 'https://www.googleapis.com/storage/v1/b/' . $this->get_bucket_name() . '/';
	}

	/**
	 * Return directory listing from Google Cloud Storage.
	 *
	 * @param string $directory The given directory.
	 *
	 * @return array<int|string,mixed>
	 */
	public function get_directory_listing( string $directory ): array {
		// load necessary classes.
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php'; // @phpstan-ignore requireOnce.fileNotFound
		}

		// get fields.
		$fields = $this->get_fields();

		// get the storage object.
		$storage = $this->get_storage_object();

		// bail if storage could not be loaded.
		if ( ! $storage instanceof StorageClient ) {
			// create an error object.
			$error = new WP_Error();
			/* translators: %1$s will be replaced by a URL. */
			$error->add( 'efml_service_googlecloudstorage', sprintf( __( 'Google Cloud Storage object could not be loaded. Take a look at the <a href="%1$s" target="_blank">log</a> for more information.', 'external-files-from-google-cloud-storage' ), Helper::get_log_url() ) );
			$this->add_error( $error );

			// do nothing more.
			return array();
		}

		// get our bucket as object.
		$bucket = $storage->bucket( $fields['bucket']['value'] );

		// bail if bucket does not exist.
		try {
			if ( ! $bucket->exists() ) {
				// log this event.
				Log::get_instance()->create( __( 'Google Cloud Storage bucket does not exist.', 'external-files-from-google-cloud-storage' ), '', 'info' );

				// create an error object.
				$error = new WP_Error();
				$error->add( 'efml_service_googlecloudstorage', __( 'Given bucket does not exist.', 'external-files-from-google-cloud-storage' ) );
				$this->add_error( $error );

				// do nothing more.
				return array();
			}
		} catch ( Exception $e ) {
			// log this event.
			Log::get_instance()->create( __( 'Google Cloud Storage bucket could not be loaded:', 'external-files-from-google-cloud-storage' ) . ' <code>' . $e->getMessage() . '</code>', '', 'error' );

			// create an error object.
			$error = new WP_Error();
			/* translators: %1$s will be replaced by a URL. */
			$error->add( 'efml_service_googlecloudstorage', sprintf( __( 'Google Cloud Storage bucket could not be loaded. Take a look at the <a href="%1$s" target="_blank">log</a> for more information.', 'external-files-from-google-cloud-storage' ), Helper::get_log_url() ) );
			$this->add_error( $error );

			// do nothing more.
			return array();
		}

		// collect the list of files.
		$listing = array(
			'title' => basename( $directory ),
			'files' => array(),
			'dirs'  => array(),
		);

		// collect list of folders.
		$folders = array();

		// get the file list from the bucket.
		try {
			foreach ( $bucket->objects() as $file_obj ) {
				// get the file data.
				$file_data = $file_obj->info();

				$false = false;
				/**
				 * Filter whether given Google Cloud Storage file should be hidden.
				 *
				 * @since 1.0.0 Available since 1.0.0.
				 *
				 * @param bool $false True if it should be hidden.
				 * @param array<string,mixed> $file_data The object with the file data.
				 * @param string $directory The requested directory.
				 *
				 * @noinspection PhpConditionAlreadyCheckedInspection
				 */
				if ( apply_filters( 'efmlgcs_service_googlecloudstorage_hide_file', $false, $file_data, $directory ) ) {
					continue;
				}

				// get directory-data for this file and add the file in the given directories.
				$parts = explode( '/', $file_data['name'] );

				// collect the entry.
				$entry = array(
					'title' => basename( $file_data['name'] ),
				);

				// if array contains more than 1 entry, this entry is in a directory.
				if ( end( $parts ) ) {
					// get content type for this file.
					$mime_type = wp_check_filetype( $file_data['name'] );

					// bail if file type is not allowed.
					if ( empty( $mime_type['type'] ) ) {
						continue;
					}

					// create the directory structure for the file download URL.
					$subdir = '';
					foreach ( $parts as $part ) {
						if ( empty( $part ) ) {
							continue;
						}
						$subdir .= DIRECTORY_SEPARATOR . $part;
					}

					// add settings for entry.
					$entry['file']          = $this->get_url_mark() . $this->get_bucket_name() . $subdir;
					$entry['filesize']      = absint( $file_data['size'] );
					$entry['mime-type']     = $mime_type['type'];
					$entry['icon']          = '<span class="dashicons dashicons-media-default" data-type="' . esc_attr( $mime_type['type'] ) . '"></span>';
					$entry['last-modified'] = Helper::get_format_date_time( gmdate( 'Y-m-d H:i:s', absint( strtotime( $file_data['updated'] ) ) ) );
					$entry['preview']       = '';
				}

				// collect the directories.
				if ( count( $parts ) > 1 ) {
					$the_keys = array_keys( $parts );
					$last_key = end( $the_keys );
					$last_dir = '';
					$dir_path = '';

					// loop through all parent folders, add the directory if it does not exist in the list
					// and add the file to each.
					foreach ( $parts as $key => $dir ) {
						// bail if dir is empty.
						if ( empty( $dir ) ) {
							continue;
						}

						// bail for last entry (this is a file).
						if ( $key === $last_key ) {
							// add the file to the last iterated directory.
							$folders[ $last_dir ]['files'][] = $entry; // @phpstan-ignore offsetAssign.dimType
							continue;
						}

						// extend the directory path.
						$dir_path .= trailingslashit( $dir );

						// create the full path.
						$index = $dir_path;

						// add the directory if it does not exist atm in the main folder list.
						if ( ! isset( $folders[ $index ] ) ) {
							// add the directory to the list.
							$folders[ $index ] = array(
								'title' => $dir,
								'files' => array(),
								'dirs'  => array(),
							);
						}

						// add the directory if it does not exist atm in the main folder list.
						if ( ! empty( $last_dir ) && ! isset( $folders[ $last_dir ]['dirs'][ $index ] ) ) { // @phpstan-ignore isset.offset
							// add the directory to the list.
							$folders[ $last_dir ]['dirs'][ $index ] = array( // @phpstan-ignore offsetAssign.dimType
								'title' => $dir,
								'files' => array(),
								'dirs'  => array(),
							);
						}

						// mark this dir as last dir for file path.
						$last_dir = $index;
					}
				} else {
					// simply add the entry to the list if no directory data exist.
					$listing['files'][] = $entry;
				}
			}
		} catch ( Exception $e ) {
			Log::get_instance()->create( __( 'Google Cloud Storage bucket could not be loaded:', 'external-files-from-google-cloud-storage' ) . ' <code>' . $e->getMessage() . '</code>', '', 'error' );

			// create an error object.
			$error = new WP_Error();
			/* translators: %1$s will be replaced by a URL. */
			$error->add( 'efml_service_googlecloudstorage', sprintf( __( 'Google Cloud Storage bucket could not be loaded. Take a look at the <a href="%1$s" target="_blank">log</a> for more information.', 'external-files-from-google-cloud-storage' ), Helper::get_log_url() ) );
			$this->add_error( $error );

			// do nothing more.
			return array();
		}

		// return the resulting listing.
		return array_merge( array( 'completed' => true ), array( $this->get_directory() => $listing ), $folders );
	}

	/**
	 * Return the actions.
	 *
	 * @return array<int,array<string,string>>
	 */
	public function get_actions(): array {
		// get list of allowed mime types.
		$mimetypes = implode( ',', Helper::get_allowed_mime_types() );

		return array(
			array(
				'action' => 'efml_get_import_dialog( { "service": "' . $this->get_name() . '", "urls": file.file, "fields": config.fields, "term": term } );',
				'label'  => __( 'Import', 'external-files-from-google-cloud-storage' ),
				'show'   => 'let mimetypes = "' . $mimetypes . '";mimetypes.includes( file["mime-type"] )',
				'hint'   => '<span class="dashicons dashicons-editor-help" title="' . esc_attr__( 'File-type is not supported', 'external-files-from-google-cloud-storage' ) . '"></span>',
			),
		);
	}

	/**
	 * Return the URL of the web interface of Google Cloud Storage (the Google Cloud Console).
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @return string
	 */
	public function get_platform_url(): string {
		return 'https://console.cloud.google.com/storage/browser/';
	}

	/**
	 * Return global actions.
	 *
	 * @return array<int,array<string,string>>
	 */
	protected function get_global_actions(): array {
		return array_merge(
			parent::get_global_actions(),
			array(
				array(
					'action' => 'location.href="' . esc_url( $this->get_platform_url() ) . '";',
					'label'  => __( 'Go to your bucket', 'external-files-from-google-cloud-storage' ),
				),
				array(
					'action' => 'location.href="' . esc_url( $this->get_config_url() ) . '";',
					'label'  => __( 'Settings', 'external-files-from-google-cloud-storage' ),
				),
				array(
					'action' => 'efml_save_as_directory( "' . $this->get_name() . '", actualDirectoryPath, config.fields, config.term );',
					'label'  => __( 'Save active directory as your external source', 'external-files-from-google-cloud-storage' ),
				),
			)
		);
	}

	/**
	 * Return the URL mark, which identifies Google Cloud Storage URLs within this plugin.
	 *
	 * @return string
	 */
	public function get_url_mark(): string {
		return 'https://console.cloud.google.com/storage/browser/';
	}

	/**
	 * Prevent visibility of not allowed mime types.
	 *
	 * @param bool                $result The result - should be true to prevent the usage.
	 * @param array<string,mixed> $file_data   The file object.
	 * @param string              $url The used URL.
	 *
	 * @return bool
	 * @noinspection PhpUnusedParameterInspection
	 */
	public function prevent_not_allowed_files( bool $result, array $file_data, string $url ): bool {
		// bail if setting is disabled.
		if ( 1 !== absint( get_option( 'eml_directory_listing_hide_not_supported_file_types' ) ) ) {
			return $result;
		}

		// get content type for this file.
		$mime_type = wp_check_filetype( $file_data['name'] );

		// return whether this file type is allowed (false) or not (true).
		return ! in_array( $mime_type['type'], Helper::get_allowed_mime_types(), true );
	}

	/**
	 * Add our own protocol.
	 *
	 * @param array<string> $protocols List of protocols.
	 *
	 * @return array<string>
	 */
	public function add_protocol( array $protocols ): array {
		// add the Google Cloud Storage protocol before the HTTPS-protocol and return resulting list of protocols.
		array_unshift( $protocols, 'ExternalFilesFromGoogleCloudStorage\GoogleCloudStorage\Protocol' );

		// return the resulting list.
		return $protocols;
	}

	/**
	 * Return the StorageClient object for configured JSON.
	 *
	 * @return StorageClient|false
	 */
	public function get_storage_object(): StorageClient|false {
		// get the authentication JSON.
		$authentication_json = $this->get_fields()['authentication_json']['value'] ?? '';

		// get the JSON as array.
		$key_file = is_string( $authentication_json ) ? json_decode( $authentication_json, true ) : false;

		// bail if JSON is not valid.
		if ( ! is_array( $key_file ) ) {
			// log this event.
			Log::get_instance()->create( __( '<strong>Given JSON is not valid!</strong> Please use the JSON given to you by Google Cloud.', 'external-files-from-google-cloud-storage' ), '', 'error' );

			// do nothing more.
			return false;
		}

		// set the configuration for the client.
		// the credentials are used directly, so they are not saved in a file and do not affect other applications.
		$config = array(
			'keyFile' => $key_file,
		);

		/**
		 * Filter the configuration for the Google Cloud Storage client.
		 *
		 * E.g. to set a custom HTTP handler for the requests to Google Cloud Storage.
		 *
		 * @since 1.1.0 Available since 1.1.0.
		 * @param array<string,mixed> $config The configuration.
		 */
		$config = apply_filters( 'efmlgcs_storage_client_config', $config );

		// get the storage as object.
		try {
			return new StorageClient( $config );
		} catch ( Exception $e ) {
			// log this event.
			Log::get_instance()->create( __( 'The following error occurred during requesting the credential file for Google Cloud Storage:', 'external-files-from-google-cloud-storage' ) . ' <code>' . $e->getMessage() . '</code>', '', 'error' );

			// do nothing more.
			return false;
		}
	}

	/**
	 * Show option to connect to Google Cloud Storage on the user profile.
	 *
	 * @param WP_User $user The "WP_User" object for the actual user.
	 *
	 * @return void
	 */
	public function add_user_settings( WP_User $user ): void {
		// bail if settings are not user-specific.
		if ( ! $this->is_mode( 'user' ) ) {
			return;
		}

		// bail if customization for this user is not allowed.
		if ( ! ImportDialog::get_instance()->is_customization_allowed() ) {
			return;
		}

		?><h3 id="efml-<?php echo esc_attr( $this->get_name() ); ?>"><?php echo esc_html__( 'Google Cloud Storage', 'external-files-from-google-cloud-storage' ); ?></h3>
		<div class="efml-user-settings">
			<?php

			// show settings table.
			$this->get_user_settings_table( absint( $user->ID ) );

			?>
		</div>
		<?php
	}

	/**
	 * Return list of user settings.
	 *
	 * @return array<string,mixed>
	 */
	public function get_user_settings(): array {
		$list = array(
			'google_cloud_storage_json'   => array(
				'label'       => __( 'Authentication JSON', 'external-files-from-google-cloud-storage' ),
				/* translators: %1$s will be replaced by a URL. */
				'description' => sprintf( __( 'Get the authentication JSON by editing your service account <a href="%1$s" target="_blank">here (opens in a new window)</a>.', 'external-files-from-google-cloud-storage' ), $this->get_console_url() ),
				'field'       => 'textarea',
			),
			'google_cloud_storage_bucket' => array(
				'label'       => __( 'Bucket', 'external-files-from-google-cloud-storage' ),
				'description' => __( 'Set the name of the bucket to use for external files. Leave this field empty if you want to connect to different buckets.', 'external-files-from-google-cloud-storage' ),
				'field'       => 'text',
			),
		);

		/**
		 * Filter the list of possible user settings for Google Cloud Storage.
		 *
		 * @since 1.0.0 Available since 1.0.0.
		 * @param array<string,mixed> $list The list of settings.
		 */
		return apply_filters( 'efmlgcs_service_google_cloud_user_settings', $list );
	}

	/**
	 * Cleanup after tree has been build.
	 *
	 * @param array<string,mixed> $tree The tree.
	 * @param string              $directory The requested directory.
	 * @param string              $name The used service name.
	 *
	 * @return array<string,mixed>
	 * @noinspection PhpUnusedParameterInspection
	 */
	public function cleanup_on_rest( array $tree, string $directory, string $name ): array {
		// nothing to clean up, as the credentials are not saved in a temporary file anymore.
		// hint: the file from the environment variable "GOOGLE_APPLICATION_CREDENTIALS" must not be deleted, as it could be used by other applications.
		return $tree;
	}

	/**
	 * Cleanup after import of file from Google Cloud Storage.
	 *
	 * @return void
	 */
	public function cleanup_after_import(): void {
		// nothing to clean up, as the credentials are not saved in a temporary file anymore.
		// hint: the file from the environment variable "GOOGLE_APPLICATION_CREDENTIALS" must not be deleted, as it could be used by other applications.
	}

	/**
	 * Rebuild the resulting list to remove the pagination folders for clean view of the files.
	 *
	 * @param array<string,mixed> $listing The resulting list.
	 * @param string              $url The called URL.
	 * @param string              $service The used service.
	 *
	 * @return array<string,mixed>
	 * @noinspection PhpUnusedParameterInspection
	 */
	public function prepare_tree_building( array $listing, string $url, string $service ): array {
		// bail if this is not our service.
		if ( $this->get_name() !== $service ) {
			return $listing;
		}

		// move all directories in the tree.
		foreach ( $listing as $key => $value ) {
			// bail for the main entry.
			if ( $key === $url ) {
				continue;
			}

			// get the hierarchy.
			$parts = explode( '/', $key );

			// clean the URL.
			$cleaned_url = str_replace( $key, '', $url );

			// move the entry to the target entry in tree.
			foreach ( $parts as $part ) {
				// bail on empty part.
				if ( empty( $part ) ) {
					continue;
				}

				// copy this to the main tree.
				$listing[ $url ]['dirs'][ $cleaned_url . trailingslashit( $part ) ] = $value;

				// if this entry is identical to the main entry, use only this.
				if ( $url === $cleaned_url . trailingslashit( $part ) ) {
					return array(
						$url => $value,
					);
				}
			}

			// remove the original entry.
			unset( $listing[ $key ] );
		}

		// return the resulting listing.
		return $listing;
	}

	/**
	 * Return the name of the post meta, in which the name of an object in the bucket is saved.
	 *
	 * Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @return string
	 */
	public function get_offloaded_object_meta_key(): string {
		return 'efml_google_cloud_storage';
	}

	/**
	 * Return the URL of an object, which has been saved in the bucket by another plugin (e.g. by another offload
	 * plugin), to use it as external file.
	 *
	 * The fields of the external source must be set before. Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @param string $key        The name of the object.
	 * @param bool   $is_private Whether the object is not public available.
	 *
	 * @return string|WP_Error
	 */
	public function get_url_of_offloaded_object( string $key, bool $is_private ): string|WP_Error {
		// get the storage object.
		$storage = $this->get_storage_object();

		// bail if it could not be loaded.
		if ( ! $storage instanceof StorageClient ) {
			return new WP_Error( 'efmlgcs_no_storage', __( 'The connection to Google Cloud Storage could not be established.', 'external-files-from-google-cloud-storage' ) );
		}

		try {
			// check whether the object exists.
			$exists = $storage->bucket( $this->get_bucket_name() )->object( $key )->exists();
		} catch ( Exception $e ) {
			return new WP_Error( 'efmlgcs_object_check_failed', $e->getMessage() );
		}

		// bail if the object does not exist.
		if ( ! $exists ) {
			return new WP_Error( 'efmlgcs_object_missing', __( 'The object does not exist in the bucket.', 'external-files-from-google-cloud-storage' ) );
		}

		// return the URL, like it is used for exported files.
		return $this->get_public_url_for_file( $this->get_bucket_name(), $key );
	}

	/**
	 * Return the public URL for a given file ID.
	 *
	 * @param string $bucket_name The bucket name.
	 * @param string $file_name The file name.
	 *
	 * @return string
	 */
	public function get_public_url_for_file( string $bucket_name, string $file_name ): string {
		$url = 'https://storage.googleapis.com/' . $bucket_name . '/' . $file_name;

		/**
		 * Filter the public URL for a given bucket and file name.
		 *
		 * @since 1.0.0 Available since 1.0.0.
		 * @param string $url The URL.
		 * @param string $bucket_name The bucket name.
		 * @param string $file_name The file name.
		 */
		return apply_filters( 'efmlgcs_service_google_cloud_storage_public_url', $url, $bucket_name, $file_name );
	}

	/**
	 * Return list of fields we need for this listing.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function get_fields(): array {
		// set fields, if they are empty atm.
		if ( empty( $this->fields ) ) {
			// get the JSON.
			$authentication_json = $this->get_authentication_json();

			// get the bucket name.
			$bucket = $this->get_bucket_name();

			$this->fields = array( // @phpstan-ignore property.notFound
				'authentication_json' => array(
					'name'        => 'authentication_json',
					'type'        => 'textarea',
					'label'       => __( 'Authentication JSON', 'external-files-from-google-cloud-storage' ),
					'placeholder' => __( 'Enter your authentication JSON here', 'external-files-from-google-cloud-storage' ),
					'readonly'    => $this->is_mode( 'user' ) || $this->is_mode( 'global' ),
					'value'       => $authentication_json,
					'credential'  => true,
				),
				'bucket'              => array(
					'name'        => 'bucket',
					'type'        => 'text',
					'label'       => __( 'Bucket', 'external-files-from-google-cloud-storage' ),
					'placeholder' => __( 'Your bucket', 'external-files-from-google-cloud-storage' ),
					'readonly'    => ! empty( $bucket ),
					'value'       => $bucket,
				),
			);
		}

		// return the list of fields.
		return parent::get_fields();
	}

	/**
	 * Return the form title.
	 *
	 * @return string
	 */
	public function get_form_title(): string {
		// get the JSON.
		$authentication_json = $this->get_authentication_json();

		// show other title if access token is set.
		if ( ! empty( $authentication_json ) && ! $this->is_mode( 'manually' ) ) {
			return __( 'Connect to your Google Cloud Storage', 'external-files-from-google-cloud-storage' );
		}

		// return default title.
		return __( 'Enter your access credentials', 'external-files-from-google-cloud-storage' );
	}

	/**
	 * Return the form description.
	 *
	 * @return string
	 */
	public function get_form_description(): string {
		// get the JSON.
		$authentication_json = $this->get_authentication_json();

		// if access token is set in plugin settings.
		if ( $this->is_mode( 'global' ) ) {
			if ( ! empty( $authentication_json ) && ! current_user_can( 'manage_options' ) ) {
				return __( 'An authentication JSON has already been set by an administrator in the plugin settings. Just connect for show the files.', 'external-files-from-google-cloud-storage' );
			}

			if ( empty( $authentication_json ) && ! current_user_can( 'manage_options' ) ) {
				return __( 'An authentication JSON must be set by an administrator in the plugin settings.', 'external-files-from-google-cloud-storage' );
			}

			if ( empty( $authentication_json ) ) {
				/* translators: %1$s will be replaced by a URL. */
				return sprintf( __( 'Set your authentication JSON <a href="%1$s">here</a>.', 'external-files-from-google-cloud-storage' ), $this->get_config_url() );
			}

			/* translators: %1$s will be replaced by a URL. */
			return sprintf( __( 'Your access token is already set <a href="%1$s">here</a>. Just connect for show the files.', 'external-files-from-google-cloud-storage' ), $this->get_config_url() );
		}

		// if authentication JSON is set per user.
		if ( $this->is_mode( 'user' ) ) {
			if ( empty( $authentication_json ) ) {
				/* translators: %1$s will be replaced by a URL. */
				return sprintf( __( 'Set your authentication JSON <a href="%1$s">in your profile</a>.', 'external-files-from-google-cloud-storage' ), $this->get_config_url() );
			}

			/* translators: %1$s will be replaced by a URL. */
			return sprintf( __( 'Your authentication JSON is already set <a href="%1$s">in your profile</a>. Just connect for show the files.', 'external-files-from-google-cloud-storage' ), $this->get_config_url() );
		}

		/* translators: %1$s will be replaced by a URL. */
		return sprintf( __( 'Get the authentication JSON by editing your service account <a href="%1$s" target="_blank">here</a> and enter the name of the bucket you want to connect to.', 'external-files-from-google-cloud-storage' ), $this->get_console_url() );
	}

	/**
	 * Return the URL for the Google Cloud Console where credentials can be managed.
	 *
	 * @return string
	 */
	private function get_console_url(): string {
		$url = 'https://console.cloud.google.com/apis/credentials';

		/**
		 * Filter the URL for the Google Cloud Console where credentials can be managed.
		 *
		 * @since 1.0.0 Available since 1.0.0.
		 * @param string $url The URL.
		 */
		return apply_filters( 'efmlgcs_service_google_cloud_storage_console_url', $url );
	}

	/**
	 * Return the export object for this service.
	 *
	 * @return Export_Base|false
	 */
	public function get_export_object(): Export_Base|false {
		return Export::get_instance();
	}

	/**
	 * Return true if a given bucket is public, false if not.
	 *
	 * @param Bucket $bucket The bucket to check.
	 *
	 * @return bool
	 */
	public function is_bucket_public( Bucket $bucket ): bool {
		// check if public access is allowed in this bucket.
		$public_access_allowed = false;
		try {
			$iam = $bucket->iam();
		} catch ( Exception $e ) {
			Log::get_instance()->create( __( 'Error during request of Google Cloud Storage IAM infos:', 'external-files-from-google-cloud-storage' ) . ' <code>' . $e->getMessage() . '</code>', '', 'error', 1 );

			// do nothing more.
			return false;
		}

		if ( $iam ) { // @phpstan-ignore if.alwaysTrue
			try {
				$policy = $iam->policy();
				foreach ( $policy['bindings'] as $binding ) {
					// search for roles with allow public access.
					if ( in_array(
						$binding['role'],
						array(
							'roles/storage.objectViewer',
							'roles/storage.legacyObjectReader',
						),
						true
					) ) {
						$public_access_allowed = true;
					}
				}
			} catch ( Exception $e ) {
				Log::get_instance()->create( __( 'Error during request of Google Cloud Storage IAM binding data:', 'external-files-from-google-cloud-storage' ) . ' <code>' . $e->getMessage() . '</code>', '', 'error', 1 );

				// do nothing more.
				return false;
			}
		}

		// return the result.
		return $public_access_allowed;
	}

	/**
	 * Return the default roles to use for this service.
	 *
	 * @return array<int,string>
	 */
	public function get_default_roles(): array {
		return array( 'administrator', 'editor' );
	}

	/**
	 * Return whether this service supports the complete connection test (requires External Files in Media Library 6.0.0).
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @return bool
	 */
	public function supports_connection_test(): bool {
		return true;
	}

	/**
	 * Return the bucket for the connection test.
	 *
	 * @return Bucket
	 * @throws Exception If the bucket could not be loaded.
	 */
	private function get_connection_test_bucket(): Bucket {
		// get the storage object.
		$storage = $this->get_storage_object();

		// bail if storage could not be loaded or no bucket is set.
		if ( ! $storage instanceof StorageClient || '' === $this->get_bucket_name() ) {
			throw new Exception( esc_html__( 'No credentials or no bucket set for this Google Cloud Storage connection!', 'external-files-from-google-cloud-storage' ) );
		}

		// return the bucket.
		return $storage->bucket( $this->get_bucket_name() );
	}

	/**
	 * Log the given exception of the connection test and return a new exception with a short message.
	 *
	 * @param Exception $e       The exception.
	 * @param string    $message The short message.
	 *
	 * @return Exception
	 */
	private function get_connection_test_exception( Exception $e, string $message ): Exception {
		// log the details.
		Log::get_instance()->create( esc_html( $message ) . ' <code>' . esc_html( $e->getMessage() ) . '</code>', $this->get_directory(), 'error' );

		// name the missing permission, if Google returns it.
		$permission = $this->get_missing_permission( $e->getMessage() );
		if ( '' !== $permission ) {
			/* translators: %1$s will be replaced by the name of a permission, e.g. "storage.objects.list". */
			$message .= ' ' . sprintf( __( 'The service account is missing the permission %1$s.', 'external-files-from-google-cloud-storage' ), $permission );
		}

		// return the exception with the short message.
		return new Exception( $message, 0, $e );
	}

	/**
	 * Request the first files of the bucket and return the error, if this failed.
	 *
	 * This request shows also, whether Google Cloud Storage is reachable and accepts the service account.
	 *
	 * @return Exception|null
	 * @throws Exception If the bucket could not be loaded.
	 */
	private function load_connection_test_files(): ?Exception {
		// use the result of the steps before.
		if ( is_array( $this->connection_test_files ) ) {
			return $this->connection_test_error;
		}

		// get the bucket.
		$bucket = $this->get_connection_test_bucket();

		// list the first files with their size.
		$this->connection_test_files = array();
		$this->connection_test_error = null;
		try {
			foreach ( $bucket->objects( array( 'resultLimit' => 100 ) ) as $object ) {
				$this->connection_test_files[ $object->name() ] = absint( $object->info()['size'] ?? 0 );
			}
		} catch ( Exception $e ) {
			$this->connection_test_error = $e;
		}
		return $this->connection_test_error;
	}

	/**
	 * Check whether Google Cloud Storage is reachable.
	 *
	 * Requires "External Files in Media Library" 6.3.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return string|null
	 * @throws Exception If the step failed.
	 */
	protected function test_connection_connect(): ?string {
		// forget the result of the last test.
		$this->connection_test_files = null;

		// get the result of the request. If the settings are not complete, the next step reports it.
		try {
			$error = $this->load_connection_test_files();
		} catch ( Exception $e ) {
			return null;
		}

		// get the original error: the library of Google does not return it as previous exception.
		$reason = $error instanceof ServiceException ? $error->getServiceException() : $error;

		// bail if Google Cloud Storage could not be reached, does not answer or has a problem.
		if ( $error instanceof Exception && ( $reason instanceof NetworkExceptionInterface || $error->getCode() >= 500 ) ) {
			throw $this->get_connection_test_exception( $error, __( 'Google Cloud Storage could not be reached.', 'external-files-from-google-cloud-storage' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// return the message.
		return __( 'Google Cloud Storage is reachable.', 'external-files-from-google-cloud-storage' );
	}

	/**
	 * Check whether Google accepts the service account.
	 *
	 * Requires "External Files in Media Library" 6.3.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return string|null
	 * @throws Exception If the step failed.
	 */
	protected function test_connection_login(): ?string {
		// bail if the service account is not valid (anymore). A wrong key could not even be used to sign the request.
		$error = $this->load_connection_test_files();
		if ( $error instanceof Exception && ( 401 === $error->getCode() || $error instanceof \DomainException || $error->getPrevious() instanceof \DomainException || str_contains( $error->getMessage(), 'invalid_grant' ) || str_contains( $error->getMessage(), 'invalid_client' ) ) ) {
			throw $this->get_connection_test_exception( $error, __( 'Google does not accept the service account.', 'external-files-from-google-cloud-storage' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// return the message.
		return __( 'The access data are valid.', 'external-files-from-google-cloud-storage' );
	}

	/**
	 * Connect to the bucket and list its files for the connection test.
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @return string
	 * @throws Exception If the step failed.
	 */
	protected function test_connection_list(): string {
		// forget the result of the last test, as versions of the main plugin before 6.3.0 start with this step.
		if ( ! method_exists( parent::class, 'test_connection_connect' ) ) {
			$this->connection_test_files = null;
		}

		// bail if the bucket could not be listed.
		$error = $this->load_connection_test_files();
		if ( $error instanceof Exception ) {
			throw $this->get_connection_test_exception( $error, __( 'The bucket could not be listed.', 'external-files-from-google-cloud-storage' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// return the message.
		return __( 'The bucket could be listed.', 'external-files-from-google-cloud-storage' );
	}

	/**
	 * Upload the test file to the bucket.
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @param string $local_file The absolute path to the local test file.
	 * @param string $file_name  The name of the test file.
	 *
	 * @return string
	 * @throws Exception If the step failed.
	 */
	protected function test_connection_upload( string $local_file, string $file_name ): string {
		// get the bucket.
		$bucket = $this->get_connection_test_bucket();

		// upload the file.
		try {
			$object = $bucket->upload(
				(string) Helper::get_wp_filesystem()->get_contents( $local_file ),
				array(
					'name'     => $file_name,
					'metadata' => array(
						'contentType' => 'text/plain',
					),
				)
			);
		} catch ( Exception $e ) {
			throw $this->get_connection_test_exception( $e, __( 'The test file could not be uploaded to the bucket.', 'external-files-from-google-cloud-storage' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// return the public URL of the file.
		return $this->get_public_url_for_file( $bucket->name(), $object->name() );
	}

	/**
	 * Download the test file from the bucket.
	 *
	 * Requires "External Files in Media Library" 6.3.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @param string $url       The URL of the uploaded file.
	 * @param string $file_name The name of the test file.
	 *
	 * @return string|null
	 * @throws Exception If the step failed.
	 */
	protected function test_connection_download( string $url, string $file_name ): ?string {
		return $this->get_connection_test_content( $file_name );
	}

	/**
	 * Download a small existing file from the bucket.
	 *
	 * Requires "External Files in Media Library" 6.3.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @return string|null
	 * @throws Exception If the step failed.
	 */
	protected function test_connection_read(): ?string {
		$file_name = $this->get_connection_test_existing_file( (array) $this->connection_test_files );
		if ( ! is_null( $file_name ) ) {
			$this->get_connection_test_content( $file_name );
		}
		return $file_name;
	}

	/**
	 * Return the content of a file for the connection test.
	 *
	 * @param string $file_name The name of the file.
	 *
	 * @return string
	 * @throws Exception If the file could not be downloaded.
	 */
	private function get_connection_test_content( string $file_name ): string {
		try {
			return $this->get_connection_test_bucket()->object( $file_name )->downloadAsString();
		} catch ( Exception $e ) {
			/* translators: %1$s will be replaced by a file name. */
			throw $this->get_connection_test_exception( $e, sprintf( __( 'The file %1$s could not be downloaded.', 'external-files-from-google-cloud-storage' ), $file_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Return what the user could do to solve a problem, which the connection test has found.
	 *
	 * Requires "External Files in Media Library" 6.3.0 or newer.
	 *
	 * @since 2.2.0 Available since 2.2.0.
	 *
	 * @param string $name The problem.
	 *
	 * @return string
	 */
	protected function get_connection_test_hint( string $name ): string {
		return match ( $name ) {
			'connect' => __( 'Try it again later. If it still does not work, ask your hosting provider whether your website is allowed to connect to Google.', 'external-files-from-google-cloud-storage' ),
			'login', 'access' => __( 'Check the JSON of the service account and the name of the bucket, see "Where do I find these details?" in the form.', 'external-files-from-google-cloud-storage' ),
			'list', 'upload', 'download', 'delete' => __( 'Check the name of the bucket and the role of the service account for it, see "Where do I find these details?" in the form.', 'external-files-from-google-cloud-storage' ),
			default => parent::get_connection_test_hint( $name ),
		};
	}

	/**
	 * Return whether the bucket is public, like the export checks it for public files.
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @param string $url The URL of the uploaded file.
	 *
	 * @return bool|null
	 */
	protected function test_connection_public( string $url ): ?bool {
		try {
			return $this->is_bucket_public( $this->get_connection_test_bucket() );
		} catch ( Exception $e ) {
			return false;
		}
	}

	/**
	 * Delete the test file in the bucket.
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @param string $url       The URL of the uploaded file.
	 * @param string $file_name The name of the test file.
	 *
	 * @return void
	 * @throws Exception If the step failed.
	 */
	protected function test_connection_delete( string $url, string $file_name ): void {
		try {
			$this->get_connection_test_bucket()->object( $file_name )->delete();
		} catch ( Exception $e ) {
			throw $this->get_connection_test_exception( $e, __( 'The test file could not be deleted in the bucket.', 'external-files-from-google-cloud-storage' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Return further search terms of this service, separated by commas (e.g. for the command palette).
	 *
	 * Requires "External Files in Media Library" 6.0.0 or newer.
	 *
	 * @return string
	 */
	protected function get_keywords(): string {
		return 'Google, Google Cloud, GCS, bucket, cloud';
	}

	/**
	 * Return the help for the setup of this service.
	 *
	 * @return array{intro?: string, steps?: array<int,string>, hints?: array<int,string>, code?: array{label: string, content: string, hint?: string}, links?: array<int,array{label: string, url: string}>}
	 */
	public function get_setup_guide(): array {
		return array(
			'intro' => __( 'Google Cloud Storage uses a service account with a key as JSON file. You create both in the Google Cloud console of the project with your bucket.', 'external-files-from-google-cloud-storage' ),
			'steps' => array(
				__( 'Create a service account under IAM & Admin → Service accounts. It does not need a role for the whole project.', 'external-files-from-google-cloud-storage' ),
				__( 'Open your bucket under Cloud Storage → Buckets → Permissions → Grant access, enter the e-mail address of the service account and give it the role "Storage Admin" for this bucket.', 'external-files-from-google-cloud-storage' ),
				__( 'Open the service account, choose Keys → Add key → Create new key → JSON and download the file.', 'external-files-from-google-cloud-storage' ),
				__( 'Paste the complete content of the JSON file in the field for the authentication JSON and enter the name of the bucket.', 'external-files-from-google-cloud-storage' ),
			),
			'hints' => array(
				__( 'For the export, the files must be public readable: grant the role "Storage Object Viewer" for the bucket to "allUsers", or use private files.', 'external-files-from-google-cloud-storage' ),
				__( 'Some organizations forbid keys for service accounts by a policy (iam.disableServiceAccountKeyCreation). Then ask the administrator of your Google Cloud organization.', 'external-files-from-google-cloud-storage' ),
				__( 'Keep the JSON file secret: it allows access to your bucket.', 'external-files-from-google-cloud-storage' ),
			),
			'links' => array(
				array(
					'label' => __( 'Create service account keys', 'external-files-from-google-cloud-storage' ),
					'url'   => 'https://cloud.google.com/iam/docs/keys-create-delete',
				),
				array(
					'label' => __( 'Permissions for buckets', 'external-files-from-google-cloud-storage' ),
					'url'   => 'https://cloud.google.com/storage/docs/access-control/using-iam-permissions',
				),
			),
		);
	}

	/**
	 * Return the permission, which is missing according to the given error message of Google Cloud Storage.
	 *
	 * Google names it in its messages, e.g. "... does not have storage.objects.create access to ...".
	 *
	 * @since 1.2.0 Available since 1.2.0.
	 *
	 * @param string $message The error message.
	 *
	 * @return string
	 */
	public function get_missing_permission( string $message ): string {
		// bail if the message does not contain a permission.
		if ( ! preg_match( '/does not have ([a-z]+\.[a-zA-Z.]+) access/', $message, $matches ) ) {
			return '';
		}

		// return the permission.
		return $matches[1];
	}
}
