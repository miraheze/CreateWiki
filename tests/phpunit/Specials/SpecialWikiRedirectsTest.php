<?php

namespace Miraheze\CreateWiki\Tests\Specials;

use MediaWiki\Exception\PermissionsError;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\RedirectManager;
use Miraheze\CreateWiki\Specials\SpecialWikiRedirects;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * @group CreateWiki
 * @group Database
 * @group medium
 * @covers \Miraheze\CreateWiki\Specials\SpecialWikiRedirects
 * @covers \Miraheze\CreateWiki\Redirects\WikiRedirectsPager
 */
class SpecialWikiRedirectsTest extends SpecialPageTestBase {

	protected function newSpecialPage(): SpecialWikiRedirects {
		$services = $this->getServiceContainer();
		return new SpecialWikiRedirects(
			$services->get( 'CreateWikiDatabaseUtils' ),
			$services->get( 'CreateWikiValidator' ),
			$services->get( 'CreateWikiRedirectManager' )
		);
	}

	protected function setUp(): void {
		parent::setUp();
		$this->overrideConfigValues( [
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
			'oldtest', 'targettest', RedirectType::Manual, null, 'Tester', 'Merged'
		) );
	}

	public function testPublicView(): void {
		$this->addRedirect();
		$anon = $this->getServiceContainer()->getUserFactory()->newAnonymous( '127.0.0.1' );
		foreach ( [ $anon, $this->getTestUser()->getUser() ] as $user ) {
			[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $user );
			$this->assertStringContainsString( 'oldtest', $html );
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
			'wpdays' => '',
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
			'wpsource' => 'Old-Name.example.org',
			'wptarget' => 'targettest',
			'wpdays' => '',
			'wpreason' => 'Merged',
		], true ), 'qqx', $sysop );

		$this->assertStringContainsString( 'wikiredirects-add-success', $html );
		$redirect = $this->getRedirect( 'old_nametest' );
		$this->assertSame( 'targettest', $redirect?->cr_target );
		$this->assertNull( $redirect?->cr_expiry );

		[ $html ] = $this->executeSpecialPage( '', null, 'qqx', $sysop );
		$this->assertStringContainsString( 'old_nametest', $html );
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

	public function testAddInvalid(): void {
		[ $html ] = $this->executeSpecialPage( '', new FauxRequest( [
			'wpFormIdentifier' => 'wikiredirects-add',
			'wpsource' => 'old',
			'wptarget' => 'missingtest',
			'wpdays' => '5',
			'wpreason' => 'Merged',
		], true ), 'qqx', $this->getTestSysop()->getUser() );

		$this->assertStringContainsString( 'createwiki-error-missingwiki', $html );
		$this->assertNull( $this->getRedirect( 'oldtest' ) );
	}
}
