<?php

namespace Miraheze\CreateWiki\Tests\Unit\Helpers;

use MediaWikiUnitTestCase;
use Miraheze\CreateWiki\Helpers\SubdomainConverter;

/**
 * @group CreateWiki
 * @coversDefaultClass \Miraheze\CreateWiki\Helpers\SubdomainConverter
 */
class SubdomainConverterTest extends MediaWikiUnitTestCase {

	/**
	 * @covers ::toDatabase
	 */
	public function testToDatabase(): void {
		$this->assertSame( 'testwiki', SubdomainConverter::toDatabase( 'test', 'wiki' ) );
		$this->assertSame( 'test_cleanwiki', SubdomainConverter::toDatabase( 'test-clean', 'wiki' ) );
	}

	/**
	 * @covers ::fromDatabase
	 */
	public function testFromDatabase(): void {
		$this->assertSame( 'test', SubdomainConverter::fromDatabase( 'testwiki', 'wiki' ) );
		$this->assertSame( 'test-clean', SubdomainConverter::fromDatabase( 'test_cleanwiki', 'wiki' ) );
		$this->assertSame( 'test-clean', SubdomainConverter::fromDatabase( 'test_cleanwikibeta', 'wikibeta' ) );
	}
}
