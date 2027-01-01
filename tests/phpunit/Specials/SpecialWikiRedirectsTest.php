<?php

namespace Miraheze\CreateWiki\Tests\Specials;

use Generator;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\RedirectManager;
use Miraheze\CreateWiki\Specials\SpecialWikiRedirects;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use function substr_count;
use function wfTimestampOrNull;
use const TS_MW;

/**
 * @group CreateWiki
 * @group Database
 * @group medium
 * @covers \Miraheze\CreateWiki\Specials\SpecialWikiRedirects
 * @covers \Miraheze\CreateWiki\Redirects\FormFields\InlineSelectField
 * @covers \Miraheze\CreateWiki\Redirects\FormFields\TextWithSelectField
 * @covers \Miraheze\CreateWiki\Redirects\WikiRedirectsPager
 */
class SpecialWikiRedirectsTest extends SpecialPageTestBase {

	protected function newSpecialPage(): SpecialWikiRedirects {
		$services = $this->getServiceContainer();
		return new SpecialWikiRedirects(
			$services->getCommentFormatter(),
			$services->get( 'CreateWikiDatabaseUtils' ),
			$services->get( 'CreateWikiRedirectManager' )
		);
	}

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
			ConfigNames::AdditionalDomains => [ 'example.com' ],
			ConfigNames::DatabaseSuffix => 'test',
			ConfigNames::Subdomain => 'example.org',
		] );
		$this->setGroupPermissions( 'sysop', 'createwiki-manageredirects', true );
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

	private function getRedirectManager(): RedirectManager {
		return $this->getServiceContainer()->get( 'CreateWikiRedirectManager' );
	}

	private function getRedirect( string $source ): ?stdClass {
		return $this->getRedirectManager()->get( $source, IDBAccessObject::READ_NORMAL );
	}

	private function addRedirect(): void {
		$this->assertStatusGood( $this->getRedirectManager()->add(
			'oldtest', 'example.com', 'targettest', RedirectType::Manual, 'infinity', 'Tester', 'Merged'
		) );
	}

	public function testPublicView(): void {
		$this->addRedirect();
		$anon = $this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' );
		foreach ( [ $anon, $this->getTestUser()->getUser() ] as $user ) {
			[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $user );
			$this->assertStringContainsString( 'old.example.com', $html );
			$this->assertStringContainsString( 'targettest', $html );
			$this->assertStringNotContainsString( 'wikiredirects-add-submit', $html );
			$this->assertStringNotContainsString( 'wikiredirects-remove', $html );
		}
	}

	public function testAddWithoutRight(): void {
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-add',
			'wpsource' => 'old',
			'wptarget' => 'targettest',
			'wpdomain' => 'example.org',
			'wpexpiry' => 'infinite',
			'wpreason' => 'Merged',
		], true ), 'qqx', $this->getTestUser()->getUser() );

		$this->assertStringNotContainsString( 'wikiredirects-add-success', $html );
		$this->assertNull( $this->getRedirect( 'oldtest' ) );
	}

	public function testRemoveWithoutRight(): void {
		$this->addRedirect();
		$this->expectException( PermissionsError::class );
		$this->executeSpecialPage( 'oldtest', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-remove',
			'wpreason' => 'Not needed',
		], true ), 'qqx', $this->getTestUser()->getUser() );
	}

	public function testBlockedUser(): void {
		$sysop = $this->getMutableTestUser( [ 'sysop' ] )->getUser();
		$this->getServiceContainer()->getBlockUserFactory()->newBlockUser(
			$sysop, $this->getTestSysop()->getAuthority(), 'infinity', 'Test'
		)->placeBlockUnsafe();

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $sysop );
		$this->assertStringNotContainsString( 'wikiredirects-add-submit', $html );
	}

	public function testAddAndRemove(): void {
		$sysop = $this->getTestSysop()->getUser();
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-add',
			'wpsource' => 'https://Old-Name.example.com/wiki/Page',
			'wptarget' => 'targettest',
			'wpdomain' => 'example.org',
			'wpexpiry' => 'infinite',
			'wpreason' => 'Merged',
		], true ), 'qqx', $sysop );

		$this->assertStringContainsString( 'wikiredirects-add-success', $html );
		$redirect = $this->getRedirect( 'old_nametest' );
		$this->assertSame( 'targettest', $redirect?->cr_target );
		$this->assertSame( 'example.com', $redirect?->cr_domain );
		$this->assertNull( $redirect?->cr_expiry );

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $sysop );
		$this->assertStringContainsString( 'old-name.example.com', $html );
		$this->assertStringContainsString( 'wikiredirects-permanent', $html );
		$this->assertStringContainsString( 'wikiredirects-remove', $html );
		$this->assertStringContainsString( 'wikiredirects-add-submit', $html );

		[ $html ] = $this->executeSpecialPage( 'old_nametest', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-remove',
			'wpreason' => 'Not needed',
		], true ), 'qqx', $sysop );

		$this->assertStringContainsString( 'wikiredirects-remove-success', $html );
		$this->assertNull( $this->getRedirect( 'old_nametest' ) );

		[ $html ] = $this->executeSpecialPage( 'old_nametest', null, 'qqx', $sysop );
		$this->assertStringContainsString( 'createwiki-error-redirectmissing', $html );
	}

	public function testCustomDomain(): void {
		$sysop = $this->getTestSysop()->getUser();
		$submit = fn ( string $source ): string => $this->executeSpecialPage( '', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-add',
			'wpsource' => $source,
			'wptarget' => 'targettest',
			'wpdomain' => '',
			'wpexpiry' => 'infinite',
			'wpreason' => 'Merged',
		], true ), 'qqx', $sysop )[0];

		$this->assertStringContainsString( 'createwiki-error-redirectcustomdomain', $submit( 'old' ) );
		$this->assertStringContainsString( 'wikiredirects-add-success', $submit( 'old.example.net' ) );
		$this->assertSame( '', $this->getRedirect( 'old.example.net' )?->cr_domain );

		[ $html ] = $this->executeSpecialPage( 'old.example.net', null, 'qqx', $sysop );
		$this->assertStringContainsString( 'wikiredirects-remove-text-custom', $html );
	}

	public function testDomainDropdown(): void {
		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $this->getTestSysop()->getUser() );

		$this->assertStringContainsString( 'ext-createwiki-textwithselect', $html );
		$this->assertStringContainsString( '.example.org', $html );
		$this->assertStringContainsString( '.example.com', $html );
		$this->assertSame( 1, substr_count( $html, "name='wpdomain'" ) );
	}

	public function testAddInvalid(): void {
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-add',
			'wpsource' => 'old',
			'wptarget' => 'missingtest',
			'wpdomain' => 'example.org',
			'wpexpiry' => '1 month',
			'wpreason' => 'Merged',
		], true ), 'qqx', $this->getTestSysop()->getUser() );

		$this->assertStringContainsString( 'createwiki-error-missingwiki', $html );
		$this->assertNull( $this->getRedirect( 'oldtest' ) );
	}

	/**
	 * @dataProvider provideExpiry
	 */
	public function testExpiry( string $expiry, string $other, ?string $expected ): void {
		ConvertibleTimestamp::setFakeTime( '20270101000000' );
		$this->executeSpecialPage( '', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-add',
			'wpsource' => 'old',
			'wpdomain' => 'example.com',
			'wptarget' => 'targettest',
			'wpexpiry' => $expiry,
			'wpexpiry-other' => $other,
			'wpreason' => 'Merged',
		], true ), 'qqx', $this->getTestSysop()->getUser() );

		$redirect = $this->getRedirect( 'oldtest' );
		$this->assertSame( 'example.com', $redirect?->cr_domain );
		$this->assertSame( $expected, wfTimestampOrNull( TS_MW, $redirect?->cr_expiry ) );
	}

	public static function provideExpiry(): Generator {
		yield 'indefinite' => [ 'infinite', '', null ];
		yield 'preset' => [ '3 months', '', '20270401000000' ];
		yield 'other duration' => [ 'other', '5 weeks', '20270205000000' ];
		yield 'date from the picker' => [ 'other', 'Thu, 10 Jun 2027 12:00:00 +0000', '20270610120000' ];
	}

	/**
	 * @dataProvider provideInvalidExpiry
	 */
	public function testInvalidExpiry( string $other ): void {
		$this->executeSpecialPage( '', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-add',
			'wpsource' => 'old',
			'wpdomain' => 'example.com',
			'wptarget' => 'targettest',
			'wpexpiry' => 'other',
			'wpexpiry-other' => $other,
			'wpreason' => 'Merged',
		], true ), 'qqx', $this->getTestSysop()->getUser() );

		$this->assertNull( $this->getRedirect( 'oldtest' ) );
	}

	public static function provideInvalidExpiry(): Generator {
		yield 'empty' => [ '' ];
		yield 'not a time' => [ 'soon' ];
		yield 'in the past' => [ '2020-01-01' ];
	}
}
