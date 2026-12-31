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
		$this->overrideConfigValue( ConfigNames::DatabaseSuffix, 'test' );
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
			"Added oldtest to targettest.\n" .
			"oldtest -> targettest (manual, permanent)\n" .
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
			"# Old redirects\n\nfirsttest targettest\nsecondtest\ttargettest\nthirdtest missingtest\n"
		);

		$this->maintenance->loadWithArgv( [ "--import=$file", $this->getUserOption() ] );
		$this->assertFalse( $this->maintenance->execute() );
		$this->assertNotNull( $this->getRedirect( 'firsttest' ) );
		$this->assertNotNull( $this->getRedirect( 'secondtest' ) );
		$this->assertNull( $this->getRedirect( 'thirdtest' ) );
		$this->expectOutputRegex( '/Added firsttest to targettest/' );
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
