<?php
/**
 * Tests for the complete connection test of Google Cloud Storage.
 *
 * @package external-files-from-google-cloud-storage
 */

namespace ExternalFilesFromGoogleCloudStorage\Tests\Unit\GoogleCloudStorage;

use ExternalFilesFromGoogleCloudStorage\GoogleCloudStorage;
use ExternalFilesFromGoogleCloudStorage\Tests\externalFilesFromGoogleCloudStorageTests;

/**
 * Object to test the connection test of Google Cloud Storage.
 */
class ConnectionTest extends externalFilesFromGoogleCloudStorageTests {
	/**
	 * The URL for uploads.
	 *
	 * @var string
	 */
	private string $upload_url = 'https://storage.googleapis.com/upload/storage/v1/b/my-bucket/o';

	/**
	 * The name of the test file.
	 *
	 * @var string
	 */
	private string $file_name = 'efml-connection-test.txt';

	/**
	 * Prepare each test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		add_filter( 'efml_connection_test_file_name', array( $this, 'get_file_name' ) );
	}

	/**
	 * Cleanup after each test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'efml_connection_test_file_name', array( $this, 'get_file_name' ) );
		parent::tear_down();
	}

	/**
	 * Return the name of the test file.
	 *
	 * @return string
	 */
	public function get_file_name(): string {
		return $this->file_name;
	}

	/**
	 * Run the connection test and return the steps.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function run_test(): array {
		$this->connect();
		return array_column( GoogleCloudStorage::get_instance()->run_connection_test(), null, 'name' );
	}

	/**
	 * Test the connection test with a public bucket.
	 *
	 * @return void
	 */
	public function test_connection_test(): void {
		$this->assertTrue( GoogleCloudStorage::get_instance()->supports_connection_test() );
		$this->add_object_list( array( 'example.jpg' ) );
		$this->add_google_response( 'POST', $this->upload_url, 200, $this->get_object_data( $this->file_name ), array( 'uploadType' => 'multipart' ) );
		$this->add_download_response();
		$this->add_iam_policy( true );
		$this->add_google_response( 'DELETE', '/o/' . $this->file_name, 204 );

		$steps = $this->run_test();

		foreach ( $steps as $step ) {
			$this->assertTrue( $step['success'], $step['title'] . ': ' . $step['message'] );
		}
		$this->assertStringContainsString( 'https://storage.googleapis.com/my-bucket/' . $this->file_name, $steps['upload']['message'] );
		$this->assertEquals( array( 'GET', 'POST', 'GET', 'GET', 'DELETE' ), wp_list_pluck( $this->get_google_requests(), 'method' ) );
	}

	/**
	 * Test the connection test with a bucket, which is not public.
	 *
	 * @return void
	 */
	public function test_connection_test_with_private_bucket(): void {
		$this->add_object_list( array() );
		$this->add_google_response( 'POST', $this->upload_url, 200, $this->get_object_data( $this->file_name ), array( 'uploadType' => 'multipart' ) );
		$this->add_download_response();
		$this->add_iam_policy( false );
		$this->add_google_response( 'DELETE', '/o/' . $this->file_name, 204 );

		$steps = $this->run_test();

		$this->assertFalse( $steps['public']['success'] );
		$this->assertStringContainsString( 'Prevent direct access at the source', $steps['public']['message'] );
		$this->assertTrue( $steps['delete']['success'] );
	}

	/**
	 * Test the connection test with errors.
	 *
	 * @return void
	 */
	public function test_connection_test_with_errors(): void {
		// the bucket could not be listed.
		$this->add_google_response( 'GET', '/o', 403, $this->get_error_body( 403 ) );
		$steps = $this->run_test();
		$this->assertFalse( $steps['list']['success'] );
		$this->assertStringContainsString( 'could not be listed', $steps['list']['message'] );
		$this->assertTrue( $steps['upload']['skipped'] );
	}

	/**
	 * Test the connection test with an error during the deletion.
	 *
	 * @return void
	 */
	public function test_connection_test_with_error_during_deletion(): void {
		$this->add_object_list( array() );
		$this->add_google_response( 'POST', $this->upload_url, 200, $this->get_object_data( $this->file_name ), array( 'uploadType' => 'multipart' ) );
		$this->add_download_response();
		$this->add_iam_policy( true );
		$this->add_google_response( 'DELETE', '/o/' . $this->file_name, 403, $this->get_error_body( 403 ) );

		$steps = $this->run_test();

		$this->assertFalse( $steps['delete']['success'] );
		$this->assertStringContainsString( 'manually', $steps['delete']['message'] );
	}

	/**
	 * Test the global actions offer the connection test.
	 *
	 * @return void
	 */
	public function test_global_actions(): void {
		$actions = $this->call_method( GoogleCloudStorage::get_instance(), 'get_global_actions' );
		$this->assertContains( 'Run connection test', array_column( $actions, 'label' ) );
	}

	/**
	 * Add the response for the download of the test file.
	 *
	 * @return void
	 */
	private function add_download_response(): void {
		$this->add_google_response( 'GET', 'https://storage.googleapis.com/storage/v1/b/my-bucket/o/' . $this->file_name, 200, $this->call_method( GoogleCloudStorage::get_instance(), 'get_connection_test_file_content' ), array( 'alt' => 'media' ) );
	}

	/**
	 * Test the connection test, if Google declines the service account.
	 *
	 * @return void
	 */
	public function test_connection_test_names_the_reason(): void {
		$this->add_google_response( 'GET', '/o', 401, $this->get_error_body( 401 ) );
		$steps = $this->run_test();
		$this->assertTrue( $steps['connect']['success'] );
		$this->assertFalse( $steps['login']['success'] );
		$this->assertStringContainsString( 'JSON', $steps['login']['hint'] );

		// Google Cloud Storage does not answer.
		$this->add_google_response( 'GET', '/o', 0 );
		$steps = $this->run_test();
		$this->assertFalse( $steps['connect']['success'] );
		$this->assertStringContainsString( 'could not be reached', $steps['connect']['message'] );
	}

	/**
	 * Test the connection test without the permission to upload: an existing file is downloaded.
	 *
	 * @return void
	 */
	public function test_connection_test_reads_existing_file(): void {
		$this->add_object_list( array( 'example.jpg' ) );
		$this->add_google_response( 'POST', $this->upload_url, 403, $this->get_error_body( 403 ), array( 'uploadType' => 'multipart' ) );
		$this->add_google_response( 'GET', 'https://storage.googleapis.com/storage/v1/b/my-bucket/o/example.jpg', 200, 'content', array( 'alt' => 'media' ) );

		$steps = $this->run_test();

		$this->assertFalse( $steps['upload']['success'] );
		$this->assertTrue( $steps['download']['success'], $steps['download']['message'] );
		$this->assertStringContainsString( 'example.jpg', $steps['download']['message'] );
	}
}
