<?php

namespace Miraheze\CreateWiki\Tests\Services;

use Generator;
use MediaWiki\Cache\HTMLCacheUpdater;
use MediaWikiIntegrationTestCase;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\RedirectManager;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use function array_map;
use function wfTimestamp;
use const TS_UNIX;

/**
 * @group CreateWiki
 * @group Database
 * @group medium
 * @coversDefaultClass \Miraheze\CreateWiki\Services\RedirectManager
 */
class RedirectManagerTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			ConfigNames::DatabaseSuffix => 'test',
			ConfigNames::RedirectDomains => [ 'example.com' ],
			ConfigNames::Subdomain => 'example.org',
		] );

		foreach ( [ 'targettest', 'othertest' ] as $dbname ) {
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
	}

	private function getRedirectManager(): RedirectManager {
		return $this->getServiceContainer()->get( 'CreateWikiRedirectManager' );
	}

	private function getRedirect( string $source ): ?stdClass {
		return $this->getRedirectManager()->get( $source, IDBAccessObject::READ_NORMAL );
	}

	private function isReserved( string $dbname, ?string $ignoreTarget ): bool {
		return $this->getRedirectManager()->isReserved(
			$dbname, $ignoreTarget, IDBAccessObject::READ_NORMAL
		);
	}

	private function addRedirect( string $source, ?int $days ): void {
		$this->assertStatusGood( $this->getRedirectManager()->add(
			$source, 'targettest', RedirectType::Manual, $days,
			$this->getTestSysop()->getUser()->getName(), 'Test'
		) );
	}

	/**
	 * @covers ::__construct
	 * @covers ::add
	 * @covers ::get
	 * @covers ::getAll
	 * @covers ::getSourcesForTarget
	 * @covers ::log
	 */
	public function testAdd(): void {
		$this->addRedirect( 'permanenttest', days: null );
		$this->addRedirect( 'temporarytest', days: 2 );

		$permanent = $this->getRedirect( 'permanenttest' );
		$this->assertSame( 'targettest', $permanent?->cr_target );
		$this->assertNull( $permanent?->cr_expiry );

		$this->assertEqualsWithDelta(
			(int)wfTimestamp() + 2 * 86400,
			(int)wfTimestamp( TS_UNIX, $this->getRedirect( 'temporarytest' )?->cr_expiry ),
			10
		);

		$this->assertSame(
			[ 'permanenttest', 'temporarytest' ],
			array_map(
				static fn ( object $row ): string => $row->cr_source,
				$this->getRedirectManager()->getAll()
			)
		);
		$this->assertCount( 2, $this->getRedirectManager()->getSourcesForTarget( 'targettest' ) );
		$this->assertCount( 0, $this->getRedirectManager()->getSourcesForTarget( 'othertest' ) );

		$this->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'logging' )
			->where( [ 'log_type' => 'farmer', 'log_action' => 'redirectadd' ] )
			->assertFieldValue( 2 );
	}

	/**
	 * @covers ::validate
	 * @covers ::wikiExists
	 * @dataProvider provideInvalid
	 */
	public function testAddInvalid(
		string $source,
		string $target,
		?int $days,
		string $expected
	): void {
		$this->addRedirect( 'usedtest', days: null );
		$status = $this->getRedirectManager()->add(
			$source, $target, RedirectType::Manual, $days, '', ''
		);

		$this->assertStatusError( $expected, $status );
	}

	public static function provideInvalid(): Generator {
		yield 'no suffix' => [ 'old', 'targettest', null, 'createwiki-error-notsuffixed' ];
		yield 'only suffix' => [ 'test', 'targettest', null, 'createwiki-error-notsuffixed' ];
		yield 'invalid name' => [ 'old-nametest', 'targettest', null, 'createwiki-error-notalnum' ];
		yield 'no lifetime' => [ 'oldtest', 'targettest', 0, 'createwiki-error-redirectdays' ];
		yield 'source is a wiki' => [ 'othertest', 'targettest', null, 'createwiki-error-redirectsourceexists' ];
		yield 'same wiki' => [ 'targettest', 'targettest', null, 'createwiki-error-redirectsourceexists' ];
		yield 'target is not a wiki' => [ 'oldtest', 'missingtest', null, 'createwiki-error-missingwiki' ];
		yield 'target is a redirect' => [ 'oldtest', 'usedtest', null, 'createwiki-error-missingwiki' ];
		yield 'already exists' => [ 'usedtest', 'othertest', null, 'createwiki-error-redirectexists' ];
	}

	/**
	 * @covers ::getActiveExpression
	 * @covers ::isReserved
	 */
	public function testIsReserved(): void {
		$this->addRedirect( 'old_nametest', days: 1 );

		$this->assertTrue( $this->isReserved( 'old_nametest', ignoreTarget: null ) );
		$this->assertTrue( $this->isReserved( 'oldnametest', ignoreTarget: null ) );
		$this->assertTrue( $this->isReserved( 'old_nametest', ignoreTarget: 'othertest' ) );
		$this->assertFalse( $this->isReserved( 'old_nametest', ignoreTarget: 'targettest' ) );
		$this->assertFalse( $this->isReserved( 'unrelatedtest', ignoreTarget: null ) );
	}

	/**
	 * @covers ::add
	 * @covers ::delete
	 * @covers ::isExpired
	 * @covers ::isReserved
	 * @covers ::purgeExpired
	 */
	public function testExpiry(): void {
		$this->addRedirect( 'permanenttest', days: null );
		$this->addRedirect( 'firsttest', days: 1 );
		$this->addRedirect( 'secondtest', days: 1 );
		$this->assertSame( [], $this->getRedirectManager()->purgeExpired() );

		ConvertibleTimestamp::setFakeTime( (int)wfTimestamp() + 2 * 86400 );

		$this->assertFalse( $this->isReserved( 'firsttest', ignoreTarget: null ) );
		$this->assertTrue( $this->isReserved( 'permanenttest', ignoreTarget: null ) );

		// An expired redirect can be replaced before it is purged.
		$this->addRedirect( 'firsttest', days: null );
		$this->assertTrue( $this->isReserved( 'firsttest', ignoreTarget: null ) );

		$this->assertSame( [ 'secondtest' ], $this->getRedirectManager()->purgeExpired() );
		$this->assertNull( $this->getRedirect( 'secondtest' ) );
		$this->assertNotNull( $this->getRedirect( 'permanenttest' ) );
	}

	/**
	 * @covers ::release
	 * @covers ::remove
	 */
	public function testRemove(): void {
		$this->addRedirect( 'firsttest', days: null );
		$this->addRedirect( 'secondtest', days: null );

		$this->assertStatusGood( $this->getRedirectManager()->remove( 'firsttest', '', '' ) );
		$this->assertFalse( $this->isReserved( 'firsttest', ignoreTarget: null ) );
		$this->assertStatusError(
			'createwiki-error-redirectmissing',
			$this->getRedirectManager()->remove( 'firsttest', '', '' )
		);

		$this->getRedirectManager()->release( 'secondtest' );
		$this->assertNull( $this->getRedirect( 'secondtest' ) );
	}

	/**
	 * @covers ::purge
	 */
	public function testPurge(): void {
		$updater = $this->createMock( HTMLCacheUpdater::class );
		$updater->expects( $this->once() )->method( 'purgeUrls' )->with( [
			'https://old-name.example.org/',
			'https://old-name.example.org/wiki',
			'https://old-name.example.org/wiki/',
			'https://old-name.example.com/',
			'https://old-name.example.com/wiki',
			'https://old-name.example.com/wiki/',
		] );

		$this->setService( 'HTMLCacheUpdater', $updater );
		$this->getRedirectManager()->purge( [ 'old_nametest' ] );
		$this->getRedirectManager()->purge( [] );
	}
}
