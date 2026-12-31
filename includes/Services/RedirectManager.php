<?php

namespace Miraheze\CreateWiki\Services;

use MediaWiki\Cache\HTMLCacheUpdater;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\UserFactory;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Helpers\SubdomainConverter;
use Miraheze\CreateWiki\Redirects\RedirectType;
use StatusValue;
use stdClass;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use function array_any;
use function array_unique;
use function preg_match;
use function str_ends_with;
use function str_replace;

class RedirectManager {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::DatabaseSuffix,
		ConfigNames::RedirectDomains,
		ConfigNames::Subdomain,
	];

	private const array FIELDS = [
		'cr_source',
		'cr_target',
		'cr_type',
		'cr_expiry',
		'cr_timestamp',
		'cr_performer',
		'cr_reason',
	];

	public function __construct(
		private readonly CreateWikiDatabaseUtils $databaseUtils,
		private readonly CreateWikiDataStore $dataStore,
		private readonly HTMLCacheUpdater $htmlCacheUpdater,
		private readonly UserFactory $userFactory,
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * Both the source and target are database names, so the redirect works on every
	 * domain we support and follows the target if its URL changes. It is permanent
	 * if $days is null.
	 */
	public function add(
		string $source,
		string $target,
		RedirectType $type,
		?int $days,
		string $performer,
		string $reason
	): StatusValue {
		$status = $this->validate( $source, $target, $type, $days );
		if ( !$status->isOK() ) {
			return $status;
		}

		$dbw = $this->databaseUtils->getGlobalPrimaryDB();
		$row = [
			'cr_target' => $target,
			'cr_type' => $type->value,
			'cr_expiry' => $days === null ? null : $dbw->timestamp( ConvertibleTimestamp::time() + $days * 86400 ),
			'cr_timestamp' => $dbw->timestamp(),
			'cr_performer' => $performer,
			'cr_reason' => $reason,
		];

		// Only an expired redirect can still be in the way at this point.
		$dbw->newInsertQueryBuilder()
			->insertInto( 'cw_redirects' )
			->row( [ 'cr_source' => $source ] + $row )
			->onDuplicateKeyUpdate()
			->uniqueIndexFields( [ 'cr_source' ] )
			->set( $row )
			->caller( __METHOD__ )
			->execute();

		$this->dataStore->resetDatabaseLists( isNewChanges: true );
		$this->purge( [ $source ] );

		if ( $type === RedirectType::Manual ) {
			$this->log( 'redirectadd', $performer, $reason, $source, $target );
		}

		return StatusValue::newGood();
	}

	public function remove( string $source, string $performer, string $reason ): StatusValue {
		$redirect = $this->get( $source, IDBAccessObject::READ_LATEST );
		if ( !$redirect ) {
			return StatusValue::newFatal( 'createwiki-error-redirectmissing', $source );
		}

		$this->delete( [ $source ] );
		$this->dataStore->resetDatabaseLists( isNewChanges: true );
		$this->log( 'redirectremove', $performer, $reason, $source, $redirect->cr_target );

		return StatusValue::newGood();
	}

	/**
	 * Clears whatever redirect is stored for a name that is about to become a wiki.
	 * Callers have to check isReserved first.
	 */
	public function release( string $dbname ): void {
		if ( $this->get( $dbname, IDBAccessObject::READ_LATEST ) ) {
			$this->delete( [ $dbname ] );
		}
	}

	/**
	 * Expired redirects are still returned until they are purged.
	 */
	public function get( string $source, int $flags ): ?stdClass {
		$row = $this->getDB( $flags )->newSelectQueryBuilder()
			->select( self::FIELDS )
			->from( 'cw_redirects' )
			->where( [ 'cr_source' => $source ] )
			->caller( __METHOD__ )
			->fetchRow();

		return $row ?: null;
	}

	/** @return stdClass[] */
	public function getAll(): array {
		$rows = $this->databaseUtils->getGlobalReplicaDB()->newSelectQueryBuilder()
			->select( self::FIELDS )
			->from( 'cw_redirects' )
			->orderBy( 'cr_source', SelectQueryBuilder::SORT_ASC )
			->caller( __METHOD__ )
			->fetchResultSet();

		$redirects = [];
		foreach ( $rows as $row ) {
			if ( $row instanceof stdClass ) {
				$redirects[] = $row;
			}
		}

		return $redirects;
	}

	/** @return string[] */
	public function getSourcesForTarget( string $target ): array {
		return $this->databaseUtils->getGlobalPrimaryDB()->newSelectQueryBuilder()
			->select( 'cr_source' )
			->from( 'cw_redirects' )
			->where( [ 'cr_target' => $target ] )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}

	/**
	 * Checks if an active redirect uses this name, or one that only differs by underscores.
	 * Redirects to $ignoreTarget are skipped so that wiki can take back an old name.
	 */
	public function isReserved(
		string $dbname,
		?string $ignoreTarget,
		int $flags
	): bool {
		$dbr = $this->getDB( $flags );
		$builder = $dbr->newSelectQueryBuilder()
			->select( 'cr_source' )
			->from( 'cw_redirects' )
			->where( $this->getActiveExpression( $dbr ) )
			->caller( __METHOD__ );

		if ( $ignoreTarget !== null ) {
			$builder->andWhere( $dbr->expr( 'cr_target', '!=', $ignoreTarget ) );
		}

		$normalized = str_replace( '_', '', $dbname );
		return array_any(
			$builder->fetchFieldValues(),
			static fn ( string $source ): bool => str_replace( '_', '', $source ) === $normalized
		);
	}

	/** @return string[] The names that were freed. */
	public function purgeExpired(): array {
		$dbw = $this->databaseUtils->getGlobalPrimaryDB();
		$sources = $dbw->newSelectQueryBuilder()
			->select( 'cr_source' )
			->from( 'cw_redirects' )
			->where( $dbw->expr( 'cr_expiry', '<=', $dbw->timestamp() ) )
			->caller( __METHOD__ )
			->fetchFieldValues();

		if ( $sources ) {
			$this->delete( $sources );
			$this->dataStore->resetDatabaseLists( isNewChanges: true );
		}

		return $sources;
	}

	/**
	 * Purges the main entry points of old subdomains from the CDN.
	 *
	 * @param string[] $sources
	 */
	public function purge( array $sources ): void {
		$domains = array_unique( [
			$this->options->get( ConfigNames::Subdomain ),
			...$this->options->get( ConfigNames::RedirectDomains ),
		] );

		$urls = [];
		foreach ( $sources as $source ) {
			$subdomain = SubdomainConverter::fromDatabase(
				$source, $this->options->get( ConfigNames::DatabaseSuffix )
			);

			foreach ( $domains as $domain ) {
				foreach ( [ '/', '/wiki', '/wiki/' ] as $path ) {
					$urls[] = "https://$subdomain.$domain$path";
				}
			}
		}

		if ( $urls ) {
			$this->htmlCacheUpdater->purgeUrls( $urls );
		}
	}

	private function validate(
		string $source,
		string $target,
		RedirectType $type,
		?int $days
	): StatusValue {
		$suffix = $this->options->get( ConfigNames::DatabaseSuffix );
		if ( !str_ends_with( $source, $suffix ) || $source === $suffix ) {
			return StatusValue::newFatal( 'createwiki-error-notsuffixed', $suffix );
		}

		// Some older wikis have names we no longer accept but they can still be renamed.
		if (
			$type === RedirectType::Manual &&
			!preg_match( '/^[a-z0-9]+(_[a-z0-9]+)*$/', $source )
		) {
			return StatusValue::newFatal( 'createwiki-error-notalnum' );
		}

		if ( $days !== null && $days < 1 ) {
			return StatusValue::newFatal( 'createwiki-error-redirectdays' );
		}

		// A source is never a wiki and a target always is. That also rules out loops and chains.
		if ( $this->wikiExists( $source ) ) {
			return StatusValue::newFatal( 'createwiki-error-redirectsourceexists', $source );
		}

		if ( !$this->wikiExists( $target ) ) {
			return StatusValue::newFatal( 'createwiki-error-missingwiki', $target );
		}

		$existing = $this->get( $source, IDBAccessObject::READ_LATEST );
		if ( $existing && !$this->isExpired( $existing ) ) {
			return StatusValue::newFatal(
				'createwiki-error-redirectexists', $source, $existing->cr_target
			);
		}

		return StatusValue::newGood();
	}

	private function wikiExists( string $dbname ): bool {
		return (bool)$this->databaseUtils->getGlobalPrimaryDB()->newSelectQueryBuilder()
			->select( 'wiki_dbname' )
			->from( 'cw_wikis' )
			->where( [ 'wiki_dbname' => $dbname ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	private function isExpired( stdClass $redirect ): bool {
		return $redirect->cr_expiry !== null &&
			$redirect->cr_expiry <= $this->databaseUtils->getGlobalPrimaryDB()->timestamp();
	}

	private function getActiveExpression( IReadableDatabase $db ): IExpression {
		return $db->expr( 'cr_expiry', '=', null )
			->or( 'cr_expiry', '>', $db->timestamp() );
	}

	private function getDB( int $flags ): IReadableDatabase {
		return ( $flags & IDBAccessObject::READ_LATEST ) ?
			$this->databaseUtils->getGlobalPrimaryDB() :
			$this->databaseUtils->getGlobalReplicaDB();
	}

	/** @param string[] $sources */
	private function delete( array $sources ): void {
		$this->databaseUtils->getGlobalPrimaryDB()->newDeleteQueryBuilder()
			->deleteFrom( 'cw_redirects' )
			->where( [ 'cr_source' => $sources ] )
			->caller( __METHOD__ )
			->execute();

		$this->purge( $sources );
	}

	private function log(
		string $action,
		string $performer,
		string $reason,
		string $source,
		string $target
	): void {
		$user = $this->userFactory->newFromName( $performer );
		if ( !$user || !$user->isRegistered() ) {
			return;
		}

		$logEntry = new ManualLogEntry( 'farmer', $action );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( SpecialPage::getTitleValueFor( 'WikiRedirects' ) );
		$logEntry->setComment( $reason );
		$logEntry->setParameters( [
			'4::source' => $source,
			'5::target' => $target,
		] );

		$logId = $logEntry->insert( $this->databaseUtils->getCentralWikiPrimaryDB() );
		$logEntry->publish( $logId );
	}
}
