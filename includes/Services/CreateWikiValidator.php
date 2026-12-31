<?php

namespace Miraheze\CreateWiki\Services;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\CreateWikiRegexConstraint;
use Miraheze\CreateWiki\Helpers\SubdomainConverter;
use Wikimedia\Rdbms\IDBAccessObject;
use function array_any;
use function array_find;
use function ctype_space;
use function in_array;
use function preg_match;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strtolower;

class CreateWikiValidator {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::DatabaseSuffix,
		ConfigNames::DisallowedSubdomains,
		ConfigNames::RequestWikiMinimumLength,
		ConfigNames::Subdomain,
		MainConfigNames::LocalDatabases,
	];

	public function __construct(
		private readonly MessageLocalizer $messageLocalizer,
		private readonly RedirectManager $redirectManager,
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	private function getDisallowedSubdomains(): string {
		return CreateWikiRegexConstraint::regexFromArray(
			$this->options->get( ConfigNames::DisallowedSubdomains ), '/^(', ')+$/',
			ConfigNames::DisallowedSubdomains
		);
	}

	private function isDisallowedRegex( string $text ): bool {
		$regexes = CreateWikiRegexConstraint::regexesFromMessage(
			'CreateWiki-disallowlist', '/', '/i'
		);

		return array_any(
			$regexes,
			static fn ( string $regex ): bool => (bool)preg_match( '/' . $regex . '/i', $text )
		);
	}

	public function databaseExists( string $database ): bool {
		return in_array( $database, $this->options->get( MainConfigNames::LocalDatabases ), true );
	}

	public function findSimilarDatabase( string $database ): ?string {
		$normalized = str_replace( '_', '', $database );
		return array_find(
			$this->options->get( MainConfigNames::LocalDatabases ),
			static fn ( string $existing ): bool =>
				$existing !== $database && str_replace( '_', '', $existing ) === $normalized
		);
	}

	public function getValidSubdomain( string $subdomain ): string {
		$subdomain = strtolower( $subdomain );
		$configSubdomain = $this->options->get( ConfigNames::Subdomain );

		if ( str_ends_with( $subdomain, '.' . $configSubdomain ) ) {
			$subdomain = str_replace( '.' . $configSubdomain, '', $subdomain );
		}

		return $subdomain;
	}

	public function isValidSubdomain( string $subdomain ): bool {
		return (bool)preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/i', $subdomain );
	}

	public function isValidDatabaseName( string $dbname ): bool {
		return (bool)preg_match( '/^[a-z0-9]+(_[a-z0-9]+)*$/i', $dbname );
	}

	public function getDatabaseFromSubdomain( string $subdomain ): string {
		return SubdomainConverter::toDatabase( $subdomain, $this->options->get( ConfigNames::DatabaseSuffix ) );
	}

	public function getValidUrl( string $dbname ): string {
		$domain = $this->options->get( ConfigNames::Subdomain );
		$subdomain = SubdomainConverter::fromDatabase(
			$dbname, $this->options->get( ConfigNames::DatabaseSuffix )
		);

		return "https://$subdomain.$domain";
	}

	public function validateAgreement( bool $agreement ): Message|true {
		if ( !$agreement ) {
			return $this->messageLocalizer->msg( 'createwiki-error-agreement' );
		}

		return true;
	}

	public function validateComment( ?string $comment, array $alldata ): Message|true {
		if ( isset( $alldata['submit-comment'] ) && ( !$comment || ctype_space( $comment ) ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		return true;
	}

	public function validateDatabaseEntry( ?string $dbname ): Message|string|true {
		if ( !$dbname || ctype_space( $dbname ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		$check = $this->validateDatabaseName(
			dbname: $dbname,
			exists: $this->databaseExists( $dbname ),
			ignoreRedirectsTo: null,
			flags: IDBAccessObject::READ_NORMAL
		);

		if ( $check ) {
			// Will return a string — the error it received
			return $check;
		}

		return true;
	}

	/**
	 * Redirects to the wiki in $ignoreRedirectsTo do not block the name.
	 */
	public function validateDatabaseName(
		string $dbname,
		bool $exists,
		?string $ignoreRedirectsTo,
		int $flags
	): ?string {
		$suffix = $this->options->get( ConfigNames::DatabaseSuffix );
		$suffixed = str_ends_with( $dbname, $suffix );
		if ( !$suffixed ) {
			return $this->messageLocalizer->msg(
				'createwiki-error-notsuffixed', $suffix
			)->parse();
		}

		if ( $exists ) {
			return $this->messageLocalizer->msg( 'createwiki-error-dbexists' )->parse();
		}

		if ( !$this->isValidDatabaseName( $dbname ) ) {
			return $this->messageLocalizer->msg( 'createwiki-error-notalnum' )->parse();
		}

		if ( strtolower( $dbname ) !== $dbname ) {
			return $this->messageLocalizer->msg( 'createwiki-error-notlowercase' )->parse();
		}

		if ( $this->redirectManager->isReserved( $dbname, $ignoreRedirectsTo, $flags ) ) {
			return $this->messageLocalizer->msg( 'createwiki-error-subdomaintaken' )->parse();
		}

		return null;
	}

	public function validateReason( ?string $reason, array $alldata ): Message|true {
		if ( !isset( $alldata['submit-edit'] ) && isset( $alldata['edit-reason'] ) ) {
			// If we aren't submitting an edit we don't want this to fail.
			return true;
		}

		if ( !$reason || ctype_space( $reason ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		$minLength = $this->options->get( ConfigNames::RequestWikiMinimumLength );
		if ( $minLength && strlen( $reason ) < $minLength ) {
			// This will automatically call ->parse().
			return $this->messageLocalizer->msg( 'requestwiki-error-minlength' )->numParams(
				$minLength, strlen( $reason )
			);
		}

		if ( $this->isDisallowedRegex( $reason ) ) {
			return $this->messageLocalizer->msg( 'requestwiki-error-invalidcomment' );
		}

		return true;
	}

	public function validateStatusComment( ?string $comment, array $alldata ): Message|true {
		if ( isset( $alldata['submit-handle'] ) && ( !$comment || ctype_space( $comment ) ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		return true;
	}

	public function validateSubdomain( ?string $subdomain, array $alldata ): Message|true {
		if ( !isset( $alldata['submit-edit'] ) && isset( $alldata['edit-url'] ) ) {
			// If we aren't submitting an edit we don't want this to fail.
			// For example, we don't want an invalid subdomain to block
			// adding a comment or declining the request.
			return true;
		}

		if ( !$subdomain || ctype_space( $subdomain ) ) {
			return $this->messageLocalizer->msg( 'htmlform-required' );
		}

		$subdomain = $this->getValidSubdomain( $subdomain );
		$database = $this->getDatabaseFromSubdomain( $subdomain );

		if ( $this->databaseExists( $database ) ) {
			return $this->messageLocalizer->msg( 'createwiki-error-subdomaintaken' );
		}

		if ( !$this->isValidSubdomain( $subdomain ) ) {
			return $this->messageLocalizer->msg( 'createwiki-error-notalnum' );
		}

		if ( $this->findSimilarDatabase( $database ) !== null ) {
			return $this->messageLocalizer->msg( 'createwiki-error-subdomainsimilar' );
		}

		if ( preg_match( $this->getDisallowedSubdomains(), $subdomain ) ) {
			return $this->messageLocalizer->msg( 'createwiki-error-disallowed' );
		}

		$isReserved = $this->redirectManager->isReserved(
			dbname: $database,
			ignoreTarget: null,
			flags: IDBAccessObject::READ_NORMAL
		);

		if ( $isReserved ) {
			return $this->messageLocalizer->msg( 'createwiki-error-subdomaintaken' );
		}

		return true;
	}
}
