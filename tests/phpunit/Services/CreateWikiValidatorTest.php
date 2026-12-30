<?php

namespace Miraheze\CreateWiki\Tests\Services;

use Generator;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWikiIntegrationTestCase;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Services\CreateWikiValidator;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * @group CreateWiki
 * @group medium
 * @coversDefaultClass \Miraheze\CreateWiki\Services\CreateWikiValidator
 */
class CreateWikiValidatorTest extends MediaWikiIntegrationTestCase {

	private CreateWikiValidator $validator;
	private MockObject $messageLocalizerMock;
	private MockObject $messageMock;

	protected function setUp(): void {
		parent::setUp();
		$this->messageLocalizerMock = $this->createMock( MessageLocalizer::class );
		$this->messageMock = $this->createMock( Message::class );

		$options = $this->createMock( ServiceOptions::class );
		$options->method( 'get' )->willReturnMap( [
			[ ConfigNames::DatabaseSuffix, 'db' ],
			[ ConfigNames::Subdomain, 'example.org' ],
			[ ConfigNames::DisallowedSubdomains, [ 'badsub' ] ],
			[ ConfigNames::RequestWikiMinimumLength, 10 ],
			[ MainConfigNames::LocalDatabases, [ 'existdb', 'foo_bardb' ] ],
		] );

		$options->method( 'assertRequiredOptions' )->willReturn( null );
		'@phan-var ServiceOptions $options';

		$messageLocalizer = $this->messageLocalizerMock;
		'@phan-var MessageLocalizer $messageLocalizer';
		$this->validator = new CreateWikiValidator(
			$messageLocalizer,
			$options
		);
	}

	/**
	 * @covers ::__construct
	 */
	public function testConstructor(): void {
		$this->assertInstanceOf( CreateWikiValidator::class, $this->validator );
	}

	/**
	 * @covers ::databaseExists
	 */
	public function testDatabaseExists(): void {
		$this->assertTrue( $this->validator->databaseExists( 'existdb' ) );
		$this->assertFalse( $this->validator->databaseExists( 'nonexistdb' ) );
	}

	/**
	 * @covers ::getValidSubdomain
	 */
	public function testGetValidSubdomain(): void {
		$this->assertEquals( 'sub', $this->validator->getValidSubdomain( 'sub.example.org.example.org' ) );
		$this->assertEquals( 'sub', $this->validator->getValidSubdomain( 'sub.example.org' ) );
		$this->assertEquals( 'sub', $this->validator->getValidSubdomain( 'sub' ) );
	}

	/**
	 * @covers ::getValidUrl
	 */
	public function testGetValidUrl(): void {
		$this->assertEquals( 'https://test.example.org', $this->validator->getValidUrl( 'testdb' ) );
		$this->assertEquals( 'https://test-wiki.example.org', $this->validator->getValidUrl( 'test_wikidb' ) );
	}

	/**
	 * @covers ::isValidSubdomain
	 * @dataProvider provideIsValidSubdomainData
	 */
	public function testIsValidSubdomain( string $subdomain, bool $expected ): void {
		$this->assertSame( $expected, $this->validator->isValidSubdomain( $subdomain ) );
	}

	public static function provideIsValidSubdomainData(): Generator {
		yield 'plain' => [ 'test', true ];
		yield 'single hyphen' => [ 'test-wiki', true ];
		yield 'multiple single hyphens' => [ 'a-b-c', true ];
		yield 'leading hyphen' => [ '-test', false ];
		yield 'trailing hyphen' => [ 'test-', false ];
		yield 'double hyphen' => [ 'te--st', false ];
		yield 'underscore' => [ 'te_st', false ];
		yield 'empty' => [ '', false ];
	}

	/**
	 * @covers ::isValidDatabaseName
	 * @dataProvider provideIsValidDatabaseNameData
	 */
	public function testIsValidDatabaseName( string $dbname, bool $expected ): void {
		$this->assertSame( $expected, $this->validator->isValidDatabaseName( $dbname ) );
	}

	public static function provideIsValidDatabaseNameData(): Generator {
		yield 'plain' => [ 'testdb', true ];
		yield 'single underscore' => [ 'test_wikidb', true ];
		yield 'leading underscore' => [ '_testdb', false ];
		yield 'trailing underscore' => [ 'testdb_', false ];
		yield 'double underscore' => [ 'test__db', false ];
		yield 'hyphen' => [ 'test-db', false ];
		yield 'empty' => [ '', false ];
	}

	/**
	 * @covers ::getDatabaseFromSubdomain
	 */
	public function testGetDatabaseFromSubdomain(): void {
		$this->assertEquals( 'testdb', $this->validator->getDatabaseFromSubdomain( 'test' ) );
		$this->assertEquals( 'test_wikidb', $this->validator->getDatabaseFromSubdomain( 'test-wiki' ) );
	}

	/**
	 * @covers ::validateAgreement
	 * @dataProvider provideValidateAgreementData
	 */
	public function testValidateAgreement(
		bool $agreement,
		string|true $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( 'error' );
		$this->messageLocalizerMock->method( 'msg' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( 'createwiki-error-agreement' )
			->willReturn( $this->messageMock );

		$result = $this->validator->validateAgreement( $agreement );
		if ( $expected === true ) {
			$this->assertSame( true, $result );
		} else {
			$this->assertInstanceOf( Message::class, $result );
		}
	}

	public static function provideValidateAgreementData(): Generator {
		yield 'agreement false' => [ false, 'error' ];
		yield 'agreement true' => [ true, true ];
	}

	/**
	 * @covers ::validateRequired
	 * @dataProvider provideValidateRequired
	 */
	public function testValidateRequired(
		?string $value,
		string|true $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( 'parsed' );
		$this->messageMock->method( 'numParams' )->willReturn( $this->messageMock );
		$this->messageLocalizerMock->method( 'msg' )->willReturn( $this->messageMock );

		$result = $this->validator->validateRequired( $value );
		if ( $expected === true ) {
			$this->assertSame( true, $result );
		} elseif ( $expected === 'parsed' ) {
			// @phan-suppress-next-line PhanPossiblyNonClassMethodCall
			$this->assertIsString( $result->parse() );
		} else {
			$this->assertIsString( $result );
		}
	}

	public static function provideValidateRequired(): Generator {
		yield 'null value' => [ null, 'parsed' ];
		yield 'empty value' => [ '', 'parsed' ];
		yield 'whitespace value' => [ '   ', 'parsed' ];
		yield 'valid value' => [ 'valid', true ];
	}

	/**
	 * @covers ::validateComment
	 * @dataProvider provideValidateCommentData
	 */
	public function testValidateComment(
		string $comment,
		array $data,
		string|true $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( 'error' );
		$this->messageLocalizerMock->method( 'msg' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( 'htmlform-required' )
			->willReturn( $this->messageMock );

		$result = $this->validator->validateComment( $comment, $data );
		if ( $expected === true ) {
			$this->assertSame( true, $result );
		} else {
			$this->assertInstanceOf( Message::class, $result );
		}
	}

	public static function provideValidateCommentData(): Generator {
		yield 'submit-comment empty' => [ '', [ 'submit-comment' => true ], 'error' ];
		yield 'submit-comment whitespace' => [ '   ', [ 'submit-comment' => true ], 'error' ];
		yield 'submit-comment valid' => [ 'Valid comment', [ 'submit-comment' => true ], true ];
		yield 'no submit-comment empty' => [ '', [], true ];
		yield 'no submit-comment whitespace' => [ '   ', [], true ];
		yield 'no submit-comment valid' => [ 'Some comment', [], true ];
	}

	/**
	 * @covers ::validateDatabaseEntry
	 * @dataProvider provideValidateDatabaseEntryData
	 */
	public function testValidateDatabaseEntry(
		string $dbname,
		string|true $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( 'parsed' );
		$this->messageMock->method( 'numParams' )->willReturn( $this->messageMock );
		$this->messageLocalizerMock->method( 'msg' )->willReturn( $this->messageMock );

		$result = $this->validator->validateDatabaseEntry( $dbname );
		if ( $expected === true ) {
			$this->assertSame( true, $result );
		} elseif ( $expected === 'parsed' ) {
			// @phan-suppress-next-line PhanPossiblyNonClassMethodCall
			$this->assertIsString( $result->parse() );
		} else {
			$this->assertIsString( $result );
		}
	}

	public static function provideValidateDatabaseEntryData(): Generator {
		yield 'empty dbname' => [ '', 'parsed' ];
		yield 'whitespace dbname' => [ '   ', 'parsed' ];
		yield 'not suffixed' => [ 'dbname', 'error' ];
		yield 'database exists' => [ 'existdb', 'error' ];
		yield 'not alnum' => [ '!validdb', 'error' ];
		yield 'not lowercase' => [ 'Validdb', 'error' ];
		yield 'valid dbname' => [ 'validdb', true ];
		yield 'valid dbname with underscore' => [ 'valid_db', true ];
		yield 'leading underscore dbname' => [ '_validdb', 'error' ];
		yield 'double underscore dbname' => [ 'valid__db', 'error' ];
	}

	/**
	 * @covers ::validateDatabaseName
	 * @dataProvider provideValidateDatabaseNameData
	 */
	public function testValidateDatabaseName(
		string $dbname,
		bool $exists,
		?string $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( 'parsed' );
		$this->messageMock->method( 'numParams' )->willReturn( $this->messageMock );
		$this->messageLocalizerMock->method( 'msg' )->willReturn( $this->messageMock );

		$result = $this->validator->validateDatabaseName( $dbname, $exists );
		if ( $expected === null ) {
			$this->assertNull( $result );
		} else {
			$this->assertIsString( $result );
		}
	}

	public static function provideValidateDatabaseNameData(): Generator {
		yield 'not suffixed' => [ 'dbname', false, 'error' ];
		yield 'database exists' => [ 'validdb', true, 'error' ];
		yield 'not alnum' => [ '!validdb', false, 'error' ];
		yield 'not lowercase' => [ 'Validdb', false, 'error' ];
		yield 'valid dbname' => [ 'validdb', false, null ];
		yield 'valid dbname with underscore' => [ 'valid_db', false, null ];
		yield 'leading underscore dbname' => [ '_validdb', false, 'error' ];
		yield 'trailing underscore dbname' => [ 'validdb_', false, 'error' ];
		yield 'double underscore dbname' => [ 'valid__db', false, 'error' ];
	}

	/**
	 * @covers ::isDisallowedRegex
	 * @covers ::validateReason
	 * @dataProvider provideValidateReasonData
	 */
	public function testValidateReason(
		string $reason,
		array $data,
		string|true $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( $expected );
		$this->messageMock->method( 'numParams' )->willReturn( $this->messageMock );
		$this->messageLocalizerMock->method( 'msg' )->willReturn( $this->messageMock );

		$result = $this->validator->validateReason( $reason, $data );
		if ( $expected === true ) {
			$this->assertSame( true, $result );
		} elseif ( $expected === 'parsed' ) {
			// @phan-suppress-next-line PhanPossiblyNonClassMethodCall
			$this->assertIsString( $result->parse() );
		} else {
			$this->assertInstanceOf( Message::class, $result );
		}
	}

	public static function provideValidateReasonData(): Generator {
		yield 'not submitting edit via edit-reason' => [ 'any reason', [ 'edit-reason' => 'test' ], true ];
		yield 'empty reason with submit-edit' => [ '', [ 'submit-edit' => true ], 'parsed' ];
		yield 'short reason with submit-edit' => [ 'short', [ 'submit-edit' => true ], 'parsed' ];
		yield 'valid reason with submit-edit' => [ 'this is a valid reason', [ 'submit-edit' => true ], true ];
		yield 'whitespace reason with submit-edit' => [ '   ', [ 'submit-edit' => true ], 'parsed' ];
		yield 'valid reason without submit-edit or edit keys' => [ 'this is valid reason', [], true ];
		yield 'short reason without submit-edit or edit keys' => [ 'short', [], 'parsed' ];
	}

	/**
	 * @covers ::validateStatusComment
	 * @dataProvider provideValidateStatusCommentData
	 */
	public function testValidateStatusComment(
		string $comment,
		array $data,
		string|true $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( 'error' );
		$this->messageLocalizerMock->method( 'msg' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( 'htmlform-required' )
			->willReturn( $this->messageMock );

		$result = $this->validator->validateStatusComment( $comment, $data );
		if ( $expected === true ) {
			$this->assertSame( true, $result );
		} else {
			$this->assertInstanceOf( Message::class, $result );
		}
	}

	public static function provideValidateStatusCommentData(): Generator {
		yield 'submit-handle empty' => [ '', [ 'submit-handle' => true ], 'error' ];
		yield 'submit-handle whitespace' => [ '   ', [ 'submit-handle' => true ], 'error' ];
		yield 'submit-handle valid' => [ 'Valid status comment', [ 'submit-handle' => true ], true ];
		yield 'no submit-handle empty' => [ '', [], true ];
		yield 'no submit-handle whitespace' => [ '   ', [], true ];
		yield 'no submit-handle valid' => [ 'Some comment', [], true ];
	}

	/**
	 * @covers ::findSimilarDatabase
	 */
	public function testFindSimilarDatabase(): void {
		$this->assertSame( 'foo_bardb', $this->validator->findSimilarDatabase( 'foobardb' ) );
		$this->assertSame( 'foo_bardb', $this->validator->findSimilarDatabase( 'f_oobardb' ) );
		$this->assertNull( $this->validator->findSimilarDatabase( 'foo_bardb' ) );
		$this->assertNull( $this->validator->findSimilarDatabase( 'unrelateddb' ) );
	}

	/**
	 * @covers ::getDisallowedSubdomains
	 * @covers ::validateSubdomain
	 * @dataProvider provideValidateSubdomainData
	 */
	public function testValidateSubdomain(
		string $subdomain,
		array $data,
		string|true $expected
	): void {
		$this->messageMock->method( 'parse' )->willReturn( 'error' );
		$this->messageMock->method( 'numParams' )->willReturn( $this->messageMock );
		$this->messageLocalizerMock->method( 'msg' )->willReturn( $this->messageMock );

		$result = $this->validator->validateSubdomain( $subdomain, $data );
		if ( $expected === true ) {
			$this->assertSame( true, $result );
		} else {
			$this->assertInstanceOf( Message::class, $result );
		}
	}

	public static function provideValidateSubdomainData(): Generator {
		yield 'not submitting edit via edit-url' => [ 'anything', [ 'edit-url' => 'test' ], true ];
		yield 'empty subdomain with submit-edit' => [ '', [ 'submit-edit' => true ], 'error' ];
		yield 'database exists with submit-edit' => [ 'exist.example.org', [ 'submit-edit' => true ], 'error' ];
		yield 'non alnum subdomain with submit-edit' => [ 'sub#', [ 'submit-edit' => true ], 'error' ];
		yield 'disallowed subdomain with submit-edit' => [ 'badsub', [ 'submit-edit' => true ], 'error' ];
		yield 'hyphenless match of hyphenated wiki' => [ 'foobar', [ 'submit-edit' => true ], 'error' ];
		yield 'differently hyphenated match' => [ 'f-oobar', [ 'submit-edit' => true ], 'error' ];
		yield 'hyphenated match of existing wiki' => [ 'foo-bar', [ 'submit-edit' => true ], 'error' ];
		yield 'valid subdomain with submit-edit' => [ 'validsub', [ 'submit-edit' => true ], true ];
		yield 'hyphenated subdomain with submit-edit' => [ 'valid-sub', [ 'submit-edit' => true ], true ];
		yield 'leading hyphen subdomain with submit-edit' => [ '-validsub', [ 'submit-edit' => true ], 'error' ];
		yield 'trailing hyphen subdomain with submit-edit' => [ 'validsub-', [ 'submit-edit' => true ], 'error' ];
		yield 'double hyphen subdomain with submit-edit' => [ 'valid--sub', [ 'submit-edit' => true ], 'error' ];
		yield 'underscore subdomain with submit-edit' => [ 'valid_sub', [ 'submit-edit' => true ], 'error' ];
		yield 'uppercase disallowed subdomain with submit-edit' => [ 'BADSUB', [ 'submit-edit' => true ], 'error' ];
		yield 'subdomain with config domain included with submit-edit' => [
			'sub.example.org', [ 'submit-edit' => true ], true
		];
		yield 'subdomain with spaces with submit-edit' => [ '   ', [ 'submit-edit' => true ], 'error' ];
		yield 'valid subdomain without submit-edit or edit keys' => [ 'validsub', [], true ];
		yield 'empty subdomain without submit-edit or edit keys' => [ '', [], 'error' ];
		yield 'database exists without submit-edit or edit keys' => [ 'exist.example.org', [], 'error' ];
		yield 'non alnum subdomain without submit-edit or edit keys' => [ 'sub#', [], 'error' ];
		yield 'disallowed subdomain without submit-edit or edit keys' => [ 'badsub', [], 'error' ];
	}
}
