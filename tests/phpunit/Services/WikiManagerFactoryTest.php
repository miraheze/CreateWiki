<?php

namespace Miraheze\CreateWiki\Tests\Services;

use MediaWiki\Config\ConfigException;
use MediaWiki\Exception\FatalError;
use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\CreateWikiDatabaseUtils;
use Miraheze\CreateWiki\Services\RedirectManager;
use Miraheze\CreateWiki\Services\RemoteWikiFactory;
use Miraheze\CreateWiki\Services\WikiManagerFactory;
use RuntimeException;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\LBFactoryMulti;
use function array_merge;
use function serialize;
use function wfLoadConfiguration;
use function wfMessage;
use function wfTimestamp;
use const DBO_DEBUG;
use const DBO_DEFAULT;
use const MW_INSTALL_PATH;
use const TS_MW;
use const TS_UNIX;

/**
 * @group CreateWiki
 * @group Database
 * @group medium
 * @coversDefaultClass \Miraheze\CreateWiki\Services\WikiManagerFactory
 */
class WikiManagerFactoryTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			ConfigNames::DatabaseClusters => [ 'c1', 'c2' ],
			ConfigNames::DatabaseSuffix => 'test',
			ConfigNames::SQLFiles => [
				MW_INSTALL_PATH . '/sql/mysql/tables-generated.sql',
			],
		] );

		$db = $this->getServiceContainer()->getDatabaseFactory()->create( 'mysql', [
			'host' => $this->getConfVar( MainConfigNames::DBserver ),
			'user' => 'root',
		] );

		if ( $db === null ) {
			return;
		}

		$db->begin( __METHOD__ );
		$db->query( "GRANT ALL PRIVILEGES ON `createwikitest`.* TO 'wikiuser'@'localhost';", __METHOD__ );
		$db->query( "GRANT ALL PRIVILEGES ON `createwikiprivatetest`.* TO 'wikiuser'@'localhost';", __METHOD__ );
		$db->query( "GRANT ALL PRIVILEGES ON `deletewikitest`.* TO 'wikiuser'@'localhost';", __METHOD__ );
		$db->query( "GRANT ALL PRIVILEGES ON `recreatewikitest`.* TO 'wikiuser'@'localhost';", __METHOD__ );
		$db->query( "GRANT ALL PRIVILEGES ON `renamewikitest`.* TO 'wikiuser'@'localhost';", __METHOD__ );
		$db->query( 'FLUSH PRIVILEGES;', __METHOD__ );
		$db->commit( __METHOD__ );
	}

	public function addDBDataOnce(): void {
		$databaseUtils = $this->getServiceContainer()->get( 'CreateWikiDatabaseUtils' );
		'@phan-var CreateWikiDatabaseUtils $databaseUtils';
		$dbw = $databaseUtils->getGlobalPrimaryDB();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'cw_wikis' )
			->ignore()
			->row( [
				'wiki_dbname' => WikiMap::getCurrentWikiId(),
				'wiki_dbcluster' => 'c1',
				'wiki_sitename' => 'TestWiki',
				'wiki_language' => 'en',
				'wiki_private' => 0,
				'wiki_creation' => $dbw->timestamp(),
				'wiki_category' => 'test',
			] )
			->caller( __METHOD__ )
			->execute();
	}

	public function getFactoryService(): WikiManagerFactory {
		return $this->getServiceContainer()->get( 'WikiManagerFactory' );
	}

	public function getRedirectManager(): RedirectManager {
		return $this->getServiceContainer()->get( 'CreateWikiRedirectManager' );
	}

	public function getRemoteWikiFactory(): RemoteWikiFactory {
		return $this->getServiceContainer()->get( 'RemoteWikiFactory' );
	}

	/**
	 * @covers ::__construct
	 */
	public function testConstructor(): void {
		$this->assertInstanceOf( WikiManagerFactory::class, $this->getFactoryService() );
	}

	/**
	 * @covers ::newInstance
	 */
	public function testNewInstanceException(): void {
		$this->expectException( ConfigException::class );
		$this->expectExceptionMessage( 'Must use LBFactoryMulti when using clusters with CreateWiki.' );
		$this->getFactoryService()->newInstance( 'newwiki' );
	}

	/**
	 * @covers ::newInstance
	 */
	public function testNewInstance(): void {
		$this->setupLBFactory();
		$factory = $this->getFactoryService()->newInstance( 'newwiki' );

		$this->assertInstanceOf( WikiManagerFactory::class, $factory );
		$this->assertFalse( $factory->exists() );

		$factory = $this->getFactoryService()->newInstance( WikiMap::getCurrentWikiId() );
		$this->assertInstanceOf( WikiManagerFactory::class, $factory );
		$this->assertTrue( $factory->exists() );
	}

	/**
	 * @covers ::create
	 * @covers ::doAfterCreate
	 * @covers ::doCreateDatabase
	 * @covers ::exists
	 * @covers ::logEntry
	 */
	public function testCreateSuccess(): void {
		$this->assertNull( $this->createWiki( dbname: 'createwikitest', private: false ) );
		$this->assertTrue( $this->wikiExists( 'createwikitest' ) );
	}

	/**
	 * @covers ::create
	 * @covers ::doAfterCreate
	 * @covers ::doCreateDatabase
	 * @covers ::exists
	 */
	public function testCreatePrivate(): void {
		$this->assertNull( $this->createWiki( dbname: 'createwikiprivatetest', private: true ) );
		$this->assertTrue( $this->wikiExists( 'createwikiprivatetest' ) );
	}

	/**
	 * @covers ::create
	 * @covers ::doAfterCreate
	 * @covers ::doCreateDatabase
	 * @covers ::exists
	 */
	public function testCreateExists(): void {
		$this->expectException( FatalError::class );
		$this->expectExceptionMessage( 'Wiki \'createwikitest\' already exists.' );

		$this->createWiki( dbname: 'createwikitest', private: false );
	}

	/**
	 * @covers ::create
	 * @covers ::doAfterCreate
	 * @covers ::doCreateDatabase
	 */
	public function testCreateErrors(): void {
		$notsuffixed = wfMessage( 'createwiki-error-notsuffixed', 'test' )->parse();
		$notalnum = wfMessage( 'createwiki-error-notalnum' )->parse();
		$notlowercase = wfMessage( 'createwiki-error-notlowercase' )->parse();

		$this->assertSame( $notsuffixed, $this->createWiki( dbname: 'createwiki', private: false ) );
		$this->assertSame( $notalnum, $this->createWiki( dbname: 'create.wikitest', private: false ) );
		$this->assertSame( $notlowercase, $this->createWiki( dbname: 'Createwikitest', private: false ) );
	}

	/**
	 * @covers ::rename
	 */
	public function testRenameErrors(): void {
		$wikiManager = $this->getFactoryService()->newInstance( 'createwikitest' );

		$error = 'Can not rename createwikitest to renamewiki because: ';
		$notsuffixed = $error . wfMessage( 'createwiki-error-notsuffixed', 'test' )->parse();

		$error = 'Can not rename createwikitest to rename.wikitest because: ';
		$notalnum = $error . wfMessage( 'createwiki-error-notalnum' )->parse();

		$error = 'Can not rename createwikitest to Renamewikitest because: ';
		$notlowercase = $error . wfMessage( 'createwiki-error-notlowercase' )->parse();

		$this->assertSame( $notsuffixed, $this->renameWiki( $wikiManager, 'renamewiki' ) );
		$this->assertSame( $notalnum, $this->renameWiki( $wikiManager, 'rename.wikitest' ) );
		$this->assertSame( $notlowercase, $this->renameWiki( $wikiManager, 'Renamewikitest' ) );
	}

	/**
	 * @covers ::compileTables
	 * @covers ::rename
	 */
	public function testRenameSuccess(): void {
		$this->createWiki( dbname: 'renamewikitest', private: false );

		$this->getDb()->newDeleteQueryBuilder()
			->deleteFrom( 'cw_wikis' )
			->where( [ 'wiki_dbname' => 'renamewikitest' ] )
			->caller( __METHOD__ )
			->execute();

		$wikiManager = $this->getFactoryService()->newInstance( 'createwikitest' );

		$this->assertNull( $this->renameWiki( $wikiManager, 'renamewikitest' ) );
		$this->assertFalse( $this->wikiExists( 'createwikitest' ) );
		$this->assertTrue( $this->wikiExists( 'renamewikitest' ) );
		$this->assertNull( $this->getRedirect( 'createwikitest' ) );

		$this->getDb()->query( 'DROP DATABASE `createwikitest`;', __METHOD__ );
	}

	/**
	 * @covers ::delete
	 */
	public function testDeleteForce(): void {
		$this->setupLBFactory();
		$wikiManager = $this->getFactoryService()->newInstance( 'renamewikitest' );

		$this->assertNull( $wikiManager->delete( force: true, keepRedirects: false ) );
		$this->assertFalse( $this->wikiExists( 'renamewikitest' ) );

		$this->getDb()->query( 'DROP DATABASE `renamewikitest`;', __METHOD__ );
	}

	/**
	 * @covers ::delete
	 */
	public function testDeleteIneligible(): void {
		$this->createWiki( dbname: 'deletewikitest', private: false );

		$remoteWiki = $this->getRemoteWikiFactory()->newInstance( 'deletewikitest' );

		$remoteWiki->delete();
		$remoteWiki->commit();

		$this->assertTrue( $remoteWiki->isDeleted() );

		$wikiManager = $this->getFactoryService()->newInstance( 'deletewikitest' );

		$this->assertSame(
			'Wiki deletewikitest can not be deleted yet.',
			$wikiManager->delete( force: false, keepRedirects: false )
		);
		$this->assertTrue( $this->wikiExists( 'deletewikitest' ) );

		$remoteWiki->undelete();
		$remoteWiki->commit();
	}

	/**
	 * @covers ::compileTables
	 * @covers ::delete
	 */
	public function testDeleteEligible(): void {
		$this->setupLBFactory();
		$wikiManager = $this->getFactoryService()->newInstance( 'deletewikitest' );
		$this->assertSame(
			'Wiki deletewikitest can not be deleted yet.',
			$wikiManager->delete( force: false, keepRedirects: false )
		);

		$remoteWiki = $this->getRemoteWikiFactory()->newInstance( 'deletewikitest' );

		$remoteWiki->delete();
		$remoteWiki->commit();

		$this->assertTrue( $remoteWiki->isDeleted() );

		$eligibleTimestamp = wfTimestamp( TS_MW, (int)wfTimestamp(
			TS_UNIX,
			$remoteWiki->getDeletedTimestamp()
		) - ( 86400 * 8 ) );

		$this->getDb()->newUpdateQueryBuilder()
			->update( 'cw_wikis' )
			->set( [ 'wiki_deleted_timestamp' => $eligibleTimestamp ] )
			->where( [ 'wiki_dbname' => 'deletewikitest' ] )
			->caller( __METHOD__ )
			->execute();

		$this->assertNull( $wikiManager->delete( force: false, keepRedirects: false ) );
		$this->assertFalse( $this->wikiExists( 'deletewikitest' ) );

		$this->getDb()->query( 'DROP DATABASE `deletewikitest`;', __METHOD__ );
	}

	/**
	 * @covers ::create
	 * @covers ::delete
	 */
	public function testDeleteRecreate(): void {
		$this->createWiki( dbname: 'recreatewikitest', private: false );

		$wikiManager = $this->getFactoryService()->newInstance( 'recreatewikitest' );

		$this->assertNull( $wikiManager->delete( force: true, keepRedirects: false ) );
		$this->assertFalse( $this->wikiExists( 'recreatewikitest' ) );

		$this->getDb()->query( 'DROP DATABASE `recreatewikitest`;', __METHOD__ );

		$this->assertNull( $this->createWiki( dbname: 'recreatewikitest', private: false ) );
		$this->assertTrue( $this->wikiExists( 'recreatewikitest' ) );

		$wikiManager->delete( force: true, keepRedirects: false );

		$this->getDb()->query( 'DROP DATABASE `recreatewikitest`;', __METHOD__ );
	}

	/**
	 * @covers ::rename
	 */
	public function testRenameRedirects(): void {
		$this->setupLBFactory();
		$this->insertWiki( 'firstnametest' );
		$this->assertStatusGood( $this->getRedirectManager()->add(
			'manualtest', $this->getDomain(), 'firstnametest', RedirectType::Manual, 'infinity', '', ''
		) );

		$this->assertNull( $this->renameRow( 'firstnametest', 'secondnametest', 5 ) );

		$redirect = $this->getRedirect( 'firstnametest' );
		$this->assertSame( 'secondnametest', $redirect?->cr_target );
		$this->assertSame( RedirectType::Rename->value, $redirect?->cr_type );
		$this->assertSame( 'Tester', $redirect?->cr_performer );
		$this->assertEqualsWithDelta(
			(int)wfTimestamp() + 5 * 86400,
			(int)wfTimestamp( TS_UNIX, $redirect?->cr_expiry ),
			10
		);

		// Existing redirects follow the wiki.
		$this->assertSame( 'secondnametest', $this->getRedirect( 'manualtest' )?->cr_target );

		// Nobody else can use the old name.
		$this->assertSame(
			wfMessage( 'createwiki-error-subdomaintaken' )->parse(),
			$this->createWiki( dbname: 'firstnametest', private: false )
		);
		$this->assertStringContainsString(
			wfMessage( 'createwiki-error-subdomaintaken' )->parse(),
			(string)$this->renameRow( WikiMap::getCurrentWikiId(), 'firstnametest', 5 )
		);

		// Going back is how RenameDatabase rolls back.
		$this->assertNull( $this->renameRow( 'secondnametest', 'firstnametest', 0 ) );
		$this->assertNull( $this->getRedirect( 'firstnametest' ) );
		$this->assertNull( $this->getRedirect( 'secondnametest' ) );
		$this->assertSame( 'firstnametest', $this->getRedirect( 'manualtest' )?->cr_target );
	}

	/**
	 * @covers ::rename
	 */
	public function testRenameDefaultRedirectDays(): void {
		$this->setupLBFactory();
		$this->overrideConfigValue( ConfigNames::RenameRedirectDays, 90 );
		$this->insertWiki( 'firstnametest' );

		$this->assertNull( $this->getFactoryService()->newInstance( 'firstnametest' )->rename(
			'secondnametest', $this->getDomain(), redirectDays: null, performer: ''
		) );
		$this->assertEqualsWithDelta(
			(int)wfTimestamp() + 90 * 86400,
			(int)wfTimestamp( TS_UNIX, $this->getRedirect( 'firstnametest' )?->cr_expiry ),
			10
		);
	}

	/**
	 * @covers ::create
	 * @covers ::delete
	 */
	public function testDeleteRedirects(): void {
		$this->createWiki( dbname: 'recreatewikitest', private: false );
		$this->assertStatusGood( $this->getRedirectManager()->add(
			'manualtest', $this->getDomain(), 'recreatewikitest', RedirectType::Manual, 'infinity', '', ''
		) );

		// This is what ResetWiki does.
		$wikiManager = $this->getFactoryService()->newInstance( 'recreatewikitest' );
		$this->assertNull( $wikiManager->delete( force: true, keepRedirects: true ) );
		$this->getDb()->query( 'DROP DATABASE `recreatewikitest`;', __METHOD__ );
		$this->assertNull( $this->createWiki( dbname: 'recreatewikitest', private: false ) );
		$this->assertNotNull( $this->getRedirect( 'manualtest' ) );

		$wikiManager = $this->getFactoryService()->newInstance( 'recreatewikitest' );
		$this->assertNull( $wikiManager->delete( force: true, keepRedirects: false ) );
		$this->assertNull( $this->getRedirect( 'manualtest' ) );
		$this->getDb()->query( 'DROP DATABASE `recreatewikitest`;', __METHOD__ );
	}

	private function getDomain(): string {
		return $this->getConfVar( ConfigNames::Subdomain );
	}

	private function getRedirect( string $source ): ?stdClass {
		return $this->getRedirectManager()->get( $source, IDBAccessObject::READ_NORMAL );
	}

	/**
	 * @covers ::logEntry
	 * @covers ::rename
	 */
	public function testRenameLog(): void {
		$this->setupLBFactory();
		$this->insertWiki( 'firstnametest' );
		$performer = $this->getTestSysop()->getUser()->getName();
		$rename = fn ( string $old, string $new, int $days ): ?string =>
			$this->getFactoryService()->newInstance( $old )->rename(
				$new, $this->getDomain(), $days, $performer
			);

		$assertLogs = function ( string $action, int $expected ): void {
			$this->newSelectQueryBuilder()
				->select( 'COUNT(*)' )
				->from( 'logging' )
				->where( [ 'log_type' => 'farmer', 'log_action' => $action ] )
				->assertFieldValue( $expected );
		};

		// Without a redirect the old name has to stay out of the log.
		$this->assertNull( $rename( 'firstnametest', 'secondnametest', 0 ) );
		$assertLogs( 'renamewiki', 0 );
		$assertLogs( 'renamewiki-noredirect', 1 );
		$this->newSelectQueryBuilder()
			->select( 'log_params' )
			->from( 'logging' )
			->where( [ 'log_action' => 'renamewiki-noredirect' ] )
			->assertFieldValue( serialize( [ '4::new' => 'secondnametest' ] ) );

		$this->assertNull( $rename( 'secondnametest', 'firstnametest', 5 ) );
		$assertLogs( 'renamewiki', 1 );

		$this->setTemporaryHook( 'CreateWikiRename', static function (): never {
			throw new RuntimeException( 'Failed' );
		} );

		try {
			$rename( 'firstnametest', 'secondnametest', 5 );
			$this->fail( 'The hook was not called.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Failed', $e->getMessage() );
		}

		$assertLogs( 'renamewiki', 1 );
		$assertLogs( 'renamewiki-noredirect', 1 );
	}

	private function renameWiki( WikiManagerFactory $wikiManager, string $new ): ?string {
		return $wikiManager->rename( $new, $this->getDomain(), redirectDays: null, performer: '' );
	}

	private function renameRow( string $old, string $new, int $days ): ?string {
		return $this->getFactoryService()->newInstance( $old )->rename(
			$new, $this->getDomain(), redirectDays: $days, performer: 'Tester'
		);
	}

	private function insertWiki( string $dbname ): void {
		// The other tests here depend on each other so this can not rely on a clean table.
		$this->getDb()->newDeleteQueryBuilder()
			->deleteFrom( 'cw_wikis' )
			->where( [ 'wiki_dbname' => [ 'firstnametest', 'secondnametest' ] ] )
			->caller( __METHOD__ )
			->execute();
		$this->getDb()->newDeleteQueryBuilder()
			->deleteFrom( 'cw_redirects' )
			->where( [ 'cr_target' => [ 'firstnametest', 'secondnametest' ] ] )
			->caller( __METHOD__ )
			->execute();

		$this->getDb()->newInsertQueryBuilder()
			->insertInto( 'cw_wikis' )
			->row( [
				'wiki_dbname' => $dbname,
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

	private function createWiki( string $dbname, bool $private ): ?string {
		$testUser = $this->getTestUser()->getUser();
		$testSysop = $this->getTestSysop()->getUser();

		$this->setupLBFactory();
		$wikiManager = $this->getFactoryService()->newInstance( $dbname );

		$this->overrideConfigValue( MainConfigNames::LocalDatabases, array_merge(
			[ $dbname ], $this->getConfVar( MainConfigNames::LocalDatabases )
		) );

		return $wikiManager->create(
			'TestWiki', 'en', $private, 'test',
			$testUser->getName(), $testSysop->getName(),
			'Test', []
		);
	}

	private function wikiExists( string $dbname ): bool {
		$wikiManager = $this->getFactoryService()->newInstance( $dbname );
		return $wikiManager->exists();
	}

	private function setupLBFactory(): void {
		wfLoadConfiguration();
		$this->overrideConfigValue( MainConfigNames::LBFactoryConf, [
			'class' => LBFactoryMulti::class,
			'secret' => $this->getConfVar( MainConfigNames::SecretKey ),
			'sectionsByDB' => $this->getConfVar( 'WikiInitialize' )->wikiDBClusters,
			'sectionLoads' => [
				'DEFAULT' => [
					'c1' => 0,
				],
				'c1' => [
					'c1' => 0,
				],
				'c2' => [
					'c2' => 0,
				],
			],
			'serverTemplate' => [
				'dbname' => $this->getConfVar( MainConfigNames::DBname ),
				'user' => 'root',
				'type' => 'mysql',
				'flags' => DBO_DEFAULT | DBO_DEBUG,
			],
			'hostsByName' => [
				'c1' => $this->getConfVar( MainConfigNames::DBserver ),
				'c2' => $this->getConfVar( MainConfigNames::DBserver ),
			],
		] );
	}
}
