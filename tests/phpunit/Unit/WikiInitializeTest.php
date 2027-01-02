<?php

namespace Miraheze\CreateWiki\Tests\Unit;

use Generator;
use MediaWikiIntegrationTestCase;
use Miraheze\CreateWiki\WikiInitialize;
use function file_put_contents;
use function time;
use function var_export;

/**
 * @group CreateWiki
 * @coversDefaultClass \Miraheze\CreateWiki\WikiInitialize
 */
class WikiInitializeTest extends MediaWikiIntegrationTestCase {

	private const array SITE_MATCH = [
		'example.org' => 'wiki',
		'example.com' => 'wiki',
	];

	/**
	 * @covers ::getRedirect
	 * @dataProvider provideRedirects
	 */
	public function testGetRedirect( string $hostname, ?string $expected ): void {
		$cacheDir = $this->getNewTempDirectory();
		$files = [
			'databases' => [
				'mtime' => 0,
				'databases' => [
					'newwiki' => [ 's' => 'New', 'c' => 'c1' ],
					'customwiki' => [ 's' => 'Custom', 'c' => 'c1', 'u' => 'https://custom.example.net' ],
				],
			],
			'redirects' => [
				'mtime' => 0,
				'redirects' => [
					'old_namewiki' => [ 'd' => 'example.org', 't' => 'newwiki' ],
					'otherwiki' => [ 'd' => 'example.com', 't' => 'customwiki', 'e' => time() + 1000 ],
					'expiredwiki' => [ 'd' => 'example.org', 't' => 'newwiki', 'e' => time() - 1 ],
					'old.example.net' => [ 'd' => '', 't' => 'newwiki' ],
					'custom.example.net' => [ 'd' => '', 't' => 'newwiki' ],
					'expired.example.net' => [ 'd' => '', 't' => 'newwiki', 'e' => time() - 1 ],
					'brokenwiki' => [ 'd' => 'example.org', 't' => 'missingwiki' ],
				],
			],
		];

		foreach ( $files as $name => $data ) {
			file_put_contents( "$cacheDir/$name.php", '<?php return ' . var_export( $data, true ) . ';' );
		}

		$wikiInitialize = new WikiInitialize();
		$wikiInitialize->setVariables( $cacheDir, [ 'wiki' ], self::SITE_MATCH );
		$wikiInitialize->hostname = $hostname;

		$redirect = $wikiInitialize->getRedirect( self::SITE_MATCH );
		$this->assertSame( $expected, $redirect['url'] ?? null );
	}

	public static function provideRedirects(): Generator {
		yield 'hyphenated name' => [ 'old-name.example.org', 'https://new.example.com' ];
		yield 'www' => [ 'www.Old-Name.example.org', 'https://new.example.com' ];
		yield 'wrong domain' => [ 'old-name.example.com', null ];
		yield 'other domain to a custom domain' => [ 'other.example.com', 'https://custom.example.net' ];
		yield 'expired' => [ 'expired.example.org', null ];
		yield 'missing target' => [ 'broken.example.org', null ];
		yield 'no redirect' => [ 'unknown.example.org', null ];
		yield 'custom domain' => [ 'Old.example.net', 'https://new.example.com' ];
		yield 'expired custom domain' => [ 'expired.example.net', null ];
		yield 'www of a custom domain' => [ 'www.old.example.net', null ];
		yield 'database name as the host' => [ 'old_namewiki', null ];
		yield 'unknown domain' => [ 'old-name.example.net', null ];
	}
}
