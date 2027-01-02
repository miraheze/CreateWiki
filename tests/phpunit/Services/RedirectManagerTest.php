<?php

namespace Miraheze\CreateWiki\Tests\Services;

use Generator;
use MediaWiki\Cache\HTMLCacheUpdater;
use MediaWikiIntegrationTestCase;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\RedirectManager;
use StatusValue;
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
			ConfigNames::AdditionalDomains => [ 'example.com' ],
			ConfigNames::DatabaseSuffix => 'test',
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

	private function addRedirect( string $source, string $expiry ): void {
		$this->assertStatusGood( $this->getRedirectManager()->add(
			$source, 'example.org', 'targettest', RedirectType::Manual, $expiry,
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
		$this->addRedirect( 'permanenttest', expiry: 'infinity' );
		$this->addRedirect( 'temporarytest', expiry: '2 days' );

		$permanent = $this->getRedirect( 'permanenttest' );
		$this->assertSame( 'targettest', $permanent?->cr_target );
		$this->assertSame( 'example.org', $permanent?->cr_domain );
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
		$this->assertSame(
			[ 'permanenttest' => 'example.org', 'temporarytest' => 'example.org' ],
			$this->getRedirectManager()->getSourcesForTarget( 'targettest' )
		);
		$this->assertCount( 0, $this->getRedirectManager()->getSourcesForTarget( 'othertest' ) );

		$this->newSelectQueryBuilder()
			->select( 'log_action' )
			->from( 'logging' )
			->where( [ 'log_type' => 'farmer' ] )
			->orderBy( 'log_id' )
			->assertFieldValues( [ 'redirectadd', 'redirectadd-expiry' ] );
	}

	/**
	 * @covers ::validate
	 * @covers ::wikiExists
	 * @dataProvider provideInvalid
	 */
	public function testAddInvalid(
		string $source,
		string $domain,
		string $target,
		string $expiry,
		string $expected
	): void {
		$this->addRedirect( 'usedtest', expiry: 'infinity' );
		$status = $this->getRedirectManager()->add(
			$source, $domain, $target, RedirectType::Manual, $expiry, '', ''
		);

		$this->assertStatusError( $expected, $status );
	}

	public static function provideInvalid(): Generator {
		yield 'no suffix' => [ 'old', 'example.org', 'targettest', 'infinity', 'createwiki-error-notsuffixed' ];
		yield 'only suffix' => [ 'test', 'example.org', 'targettest', 'infinity', 'createwiki-error-notsuffixed' ];
		yield 'invalid name' => [
			'old-nametest', 'example.org', 'targettest', 'infinity', 'createwiki-error-notalnum',
		];
		yield 'invalid domain' => [
			'oldtest', 'example.net', 'targettest', 'infinity', 'createwiki-error-redirectdomain',
		];
		yield 'no expiry' => [ 'oldtest', 'example.org', 'targettest', '', 'createwiki-error-redirectexpiry' ];
		yield 'invalid expiry' => [
			'oldtest', 'example.org', 'targettest', 'soon', 'createwiki-error-redirectexpiry',
		];
		yield 'expiry without a unit' => [
			'oldtest', 'example.org', 'targettest', '5', 'createwiki-error-redirectexpiry',
		];
		yield 'expiry in the past' => [
			'oldtest', 'example.org', 'targettest', '2020-01-01', 'createwiki-error-redirectexpiry',
		];
		yield 'expiry right now' => [
			'oldtest', 'example.org', 'targettest', 'now', 'createwiki-error-redirectexpiry',
		];
		yield 'source is a wiki' => [
			'othertest', 'example.org', 'targettest', 'infinity', 'createwiki-error-redirectsourceexists',
		];
		yield 'same wiki' => [
			'targettest', 'example.org', 'targettest', 'infinity', 'createwiki-error-redirectsourceexists',
		];
		yield 'target is not a wiki' => [
			'oldtest', 'example.org', 'missingtest', 'infinity', 'createwiki-error-missingwiki',
		];
		yield 'target is a redirect' => [
			'oldtest', 'example.org', 'usedtest', 'infinity', 'createwiki-error-missingwiki',
		];
		yield 'already exists' => [
			'usedtest', 'example.org', 'othertest', 'infinity', 'createwiki-error-redirectexists',
		];
		yield 'exists on another domain' => [
			'usedtest', 'example.com', 'othertest', 'infinity', 'createwiki-error-redirectexists',
		];
	}

	/**
	 * @covers ::getActiveExpression
	 * @covers ::isReserved
	 */
	public function testIsReserved(): void {
		$this->addRedirect( 'old_nametest', expiry: '1 day' );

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
		$this->addRedirect( 'permanenttest', expiry: 'infinity' );
		$this->addRedirect( 'firsttest', expiry: '1 day' );
		$this->addRedirect( 'secondtest', expiry: '1 day' );
		$this->assertSame( [], $this->getRedirectManager()->purgeExpired() );

		ConvertibleTimestamp::setFakeTime( (int)wfTimestamp() + 2 * 86400 );

		$this->assertFalse( $this->isReserved( 'firsttest', ignoreTarget: null ) );
		$this->assertTrue( $this->isReserved( 'permanenttest', ignoreTarget: null ) );

		// An expired redirect can be replaced before it is purged.
		$this->addRedirect( 'firsttest', expiry: 'infinity' );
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
		$this->addRedirect( 'firsttest', expiry: 'infinity' );
		$this->addRedirect( 'secondtest', expiry: 'infinity' );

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
	 * @covers ::add
	 * @covers ::getCustomDomains
	 * @covers ::getHostname
	 * @covers ::getWikiUsingDomain
	 * @covers ::validateCustomDomain
	 */
	public function testCustomDomain(): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'cw_wikis' )
			->set( [ 'wiki_url' => 'https://used.example.net' ] )
			->where( [ 'wiki_dbname' => 'othertest' ] )
			->caller( __METHOD__ )
			->execute();

		$manager = $this->getRedirectManager();
		$performer = $this->getTestSysop()->getUser()->getName();
		$add = static fn ( string $hostname ): StatusValue => $manager->add(
			$hostname, '', 'targettest', RedirectType::Manual, 'infinity', $performer, 'Test'
		);

		$this->assertSame( 'othertest', $manager->getWikiUsingDomain( 'used.example.net' ) );
		$this->assertNull( $manager->getWikiUsingDomain( 'old.example.net' ) );
		$this->assertSame( [ 'othertest' => 'https://used.example.net' ], $manager->getCustomDomains() );
		$this->assertStatusGood( $add( 'old.example.net' ) );
		$this->assertSame( '', $this->getRedirect( 'old.example.net' )?->cr_domain );
		$this->assertSame( 'old.example.net', $manager->getHostname( 'old.example.net', '' ) );
		$this->assertStatusError( 'createwiki-error-redirectexists', $add( 'old.example.net' ) );
		$this->assertStatusError( 'createwiki-error-redirectdomaininuse', $add( 'used.example.net' ) );

		foreach ( [ 'example.org', 'sub.old.example.com' ] as $hostname ) {
			$this->assertStatusError( 'createwiki-error-redirectdomain', $add( $hostname ) );
		}

		$invalid = [ '', 'oldtest', '-old.example.net', 'old..net', 'old.example.net/wiki', '192.0.2.1', "old.net\n" ];
		foreach ( $invalid as $hostname ) {
			$this->assertStatusError( 'createwiki-error-redirectcustomdomain', $add( $hostname ) );
		}

		$this->assertStatusGood( $manager->remove( 'old.example.net', $performer, 'Test' ) );
		$this->assertNull( $this->getRedirect( 'old.example.net' ) );
	}

	/**
	 * @covers ::getDomains
	 * @covers ::getHostname
	 * @covers ::parseHostname
	 * @dataProvider provideHostnames
	 */
	public function testParseHostname( string $hostname, string $source, ?string $domain ): void {
		$this->assertSame( [ $source, $domain ], $this->getRedirectManager()->parseHostname( $hostname ) );
	}

	public static function provideHostnames(): Generator {
		yield 'subdomain' => [ 'Old-Name', 'old_nametest', null ];
		yield 'main domain' => [ ' Old-Name.example.org ', 'old_nametest', 'example.org' ];
		yield 'additional domain' => [ 'old.example.com', 'oldtest', 'example.com' ];
		yield 'URL' => [ 'https://old.example.com/wiki/Page', 'oldtest', 'example.com' ];
		yield 'custom domain' => [ 'https://Old.example.net/', 'old.example.net', '' ];
		yield 'main domain without a subdomain' => [ 'example.org', 'example.org', '' ];
	}

	/**
	 * @covers ::purge
	 */
	public function testPurge(): void {
		$updater = $this->createMock( HTMLCacheUpdater::class );
		$updater->expects( $this->once() )->method( 'purgeUrls' )->with( [
			'https://old-name.example.com/',
			'https://old-name.example.com/wiki',
			'https://old-name.example.com/wiki/',
			'https://old-name.example.org/',
			'https://old-name.example.org/wiki',
			'https://old-name.example.org/wiki/',
			'https://old.example.net/',
			'https://old.example.net/wiki',
			'https://old.example.net/wiki/',
		] );

		$this->setService( 'HTMLCacheUpdater', $updater );
		$this->getRedirectManager()->purge( [
			'old_nametest' => 'example.com',
			'old.example.net' => '',
		] );
		$this->getRedirectManager()->purge( [] );
	}
}
