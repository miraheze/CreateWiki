<?php

namespace Miraheze\CreateWiki\Tests\Maintenance;

use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Maintenance\ManageRedirects;
use Miraheze\CreateWiki\Services\RedirectManager;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;
use function file_put_contents;

/**
 * @group CreateWiki
 * @group Database
 * @group medium
 * @coversDefaultClass \Miraheze\CreateWiki\Maintenance\ManageRedirects
 */
class ManageRedirectsTest extends MaintenanceBaseTestCase {

	protected function getMaintenanceClass(): string {
		return ManageRedirects::class;
	}

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			ConfigNames::AdditionalDomains => [ 'example.com' ],
			ConfigNames::DatabaseSuffix => 'test',
			ConfigNames::Subdomain => 'example.org',
		] );

		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'cw_wikis' )
			->row( [
				'wiki_dbname' => 'targettest',
				'wiki_dbcluster' => 'c1',
				'wiki_sitename' => 'TestWiki',
				'wiki_language' => 'en',
				'wiki_private' => 0,
				'wiki_creation' => $this->getDb()->timestamp(),
				'wiki_category' => 'test',
			] )
			->caller( __METHOD__ )
			->execute();
	}

	private function getUserOption(): string {
		return '--user=' . $this->getTestSysop()->getUser()->getName();
	}

	private function getRedirectManager(): RedirectManager {
		return $this->getServiceContainer()->get( 'CreateWikiRedirectManager' );
	}

	private function getRedirect( string $source ): ?stdClass {
		return $this->getRedirectManager()->get( $source, IDBAccessObject::READ_NORMAL );
	}

	/**
	 * @covers ::add
	 * @covers ::execute
	 * @covers ::listRedirects
	 * @covers ::report
	 */
	public function testAddListRemove(): void {
		$this->maintenance->loadWithArgv( [
			'--add', '--source=oldtest', '--target=targettest', $this->getUserOption(),
		] );
		$this->assertTrue( $this->maintenance->execute() );
		$this->assertNotNull( $this->getRedirect( 'oldtest' ) );
		$this->assertNull( $this->getRedirect( 'oldtest' )?->cr_expiry );

		$this->maintenance->loadWithArgv( [ '--list' ] );
		$this->assertTrue( $this->maintenance->execute() );

		$this->maintenance->loadWithArgv( [ '--remove', '--source=oldtest', $this->getUserOption() ] );
		$this->assertTrue( $this->maintenance->execute() );
		$this->assertNull( $this->getRedirect( 'oldtest' ) );

		$this->maintenance->loadWithArgv( [ '--purge-expired' ] );
		$this->assertTrue( $this->maintenance->execute() );

		$this->expectOutputString(
			"Added old.example.org to targettest.\n" .
			"old.example.org -> targettest (manual, permanent)\n" .
			"Removed oldtest.\n" .
			"Purged 0 expired redirects.\n"
		);
	}

	/**
	 * @covers ::import
	 */
	public function testImport(): void {
		$file = $this->getNewTempFile();
		file_put_contents( $file,
			"# Old redirects\n\nfirst.example.com targettest\nsecondtest\ttargettest\n" .
			"thirdtest missingtest\nold.example.net targettest\nexample.org targettest\n"
		);

		$this->maintenance->loadWithArgv( [ "--import=$file", $this->getUserOption() ] );
		$this->assertFalse( $this->maintenance->execute() );
		$this->assertSame( 'example.com', $this->getRedirect( 'firsttest' )?->cr_domain );
		$this->assertSame( 'example.org', $this->getRedirect( 'secondtest' )?->cr_domain );
		$this->assertNull( $this->getRedirect( 'thirdtest' ) );
		$this->assertSame( '', $this->getRedirect( 'old.example.net' )?->cr_domain );
		$this->assertNull( $this->getRedirect( 'example.org' ) );
		$this->expectOutputRegex( '/Added first\.example\.com to targettest/' );
	}

	/**
	 * @covers ::parseSource
	 */
	public function testDomainAndExpiryOptions(): void {
		$this->maintenance->loadWithArgv( [
			'--add', '--source=oldtest', '--domain=example.com', '--target=targettest',
			'--expiry=3 months', $this->getUserOption(),
		] );
		$this->assertTrue( $this->maintenance->execute() );
		$this->assertSame( 'example.com', $this->getRedirect( 'oldtest' )?->cr_domain );
		$this->assertNotNull( $this->getRedirect( 'oldtest' )?->cr_expiry );

		$this->maintenance->loadWithArgv( [ '--remove', '--source=old.example.com', $this->getUserOption() ] );
		$this->assertTrue( $this->maintenance->execute() );
		$this->assertNull( $this->getRedirect( 'oldtest' ) );
		$this->expectOutputRegex( '/Added old\.example\.com to targettest/' );
	}

	/**
	 * @covers ::getPerformer
	 */
	public function testInvalidUser(): void {
		$this->maintenance->loadWithArgv( [
			'--add', '--source=oldtest', '--target=targettest', '--user=Not an account',
		] );
		$this->expectCallToFatalError();
		$this->expectOutputRegex( '/has to be an existing account/' );
		$this->maintenance->execute();
	}
}
