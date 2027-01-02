<?php

namespace Miraheze\CreateWiki\Services;

use InvalidArgumentException;
use MediaWiki\Cache\HTMLCacheUpdater;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\UserFactory;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Helpers\SubdomainConverter;
use Miraheze\CreateWiki\Logging\FarmerLogFormatter;
use Miraheze\CreateWiki\Redirects\RedirectType;
use StatusValue;
use stdClass;
use Wikimedia\ParamValidator\TypeDef\ExpiryDef;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use function array_any;
use function array_find;
use function array_keys;
use function array_unique;
use function array_values;
use function in_array;
use function parse_url;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use const PHP_URL_HOST;
use const TS_MW;

class RedirectManager {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::AdditionalDomains,
		ConfigNames::DatabaseSuffix,
		ConfigNames::Subdomain,
	];

	private const array FIELDS = [
		'cr_source',
		'cr_domain',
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
	 * Both the source and target are database names. The redirect only works on $domain
	 * but no wiki can use the name on any domain. If $domain is empty the source is a
	 * full custom domain instead. It follows the target if its URL changes.
	 * $expiry can be anything core accepts for a block, like 'infinity' or '90 days'.
	 */
	public function add(
		string $source,
		string $domain,
		string $target,
		RedirectType $type,
		string $expiry,
		string $performer,
		string $reason
	): StatusValue {
		$expiry = $this->normalizeExpiry( $expiry );
		if ( $expiry === null ) {
			return StatusValue::newFatal( 'createwiki-error-redirectexpiry' );
		}

		$status = $this->validate( $source, $domain, $target, $type );
		if ( !$status->isOK() ) {
			return $status;
		}

		$dbw = $this->databaseUtils->getGlobalPrimaryDB();
		$row = [
			'cr_source' => $source,
			'cr_domain' => $domain,
			'cr_target' => $target,
			'cr_type' => $type->value,
			'cr_expiry' => $expiry === 'infinity' ? null : $dbw->timestamp( $expiry ),
			'cr_timestamp' => $dbw->timestamp(),
			'cr_performer' => $performer,
			'cr_reason' => $reason,
		];

		// Only an expired redirect can still be in the way at this point.
		// It can have a different domain so make sure that is not cached.
		$this->release( $source );
		$dbw->newInsertQueryBuilder()
			->insertInto( 'cw_redirects' )
			->row( $row )
			->caller( __METHOD__ )
			->execute();

		$this->dataStore->resetDatabaseLists( isNewChanges: true );
		$this->purge( [ $source => $domain ] );

		if ( $type === RedirectType::Manual ) {
			$this->log(
				$row['cr_expiry'] === null ? 'redirectadd' : 'redirectadd-expiry',
				$performer, $reason,
				$this->getHostname( $source, $domain ), $target, $row['cr_expiry']
			);
		}

		return StatusValue::newGood();
	}

	public function remove( string $source, string $performer, string $reason ): StatusValue {
		$redirect = $this->get( $source, IDBAccessObject::READ_LATEST );
		if ( !$redirect ) {
			return StatusValue::newFatal( 'createwiki-error-redirectmissing', $source );
		}

		$this->delete( [ $source => $redirect->cr_domain ] );
		$this->dataStore->resetDatabaseLists( isNewChanges: true );
		$this->log(
			'redirectremove', $performer, $reason,
			$this->getHostname( $source, $redirect->cr_domain ), $redirect->cr_target,
			expiry: null
		);

		return StatusValue::newGood();
	}

	/**
	 * Clears whatever redirect is stored for a name that is about to become a wiki.
	 * Callers have to check isReserved first.
	 */
	public function release( string $dbname ): void {
		$redirect = $this->get( $dbname, IDBAccessObject::READ_LATEST );
		if ( $redirect ) {
			$this->delete( [ $dbname => $redirect->cr_domain ] );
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

	/** @return array<string, string> The domain of each source. */
	public function getSourcesForTarget( string $target ): array {
		return $this->getSources( [ 'cr_target' => $target ] );
	}

	/** @return array<string, string> The full URL of each wiki with a custom domain. */
	public function getCustomDomains(): array {
		$dbr = $this->databaseUtils->getGlobalReplicaDB();
		$rows = $dbr->newSelectQueryBuilder()
			->select( [ 'wiki_dbname', 'wiki_url' ] )
			->from( 'cw_wikis' )
			->where( [ 'wiki_deleted' => 0 ] )
			->andWhere( $dbr->expr( 'wiki_url', '!=', null ) )
			->caller( __METHOD__ )
			->fetchResultSet();

		$domains = [];
		foreach ( $rows as $row ) {
			if ( $row instanceof stdClass ) {
				$domains[$row->wiki_dbname] = $row->wiki_url;
			}
		}

		return $domains;
	}

	/** @return ?string The database name of the wiki with this custom domain. */
	public function getWikiUsingDomain( string $hostname ): ?string {
		$dbname = $this->databaseUtils->getGlobalPrimaryDB()->newSelectQueryBuilder()
			->select( 'wiki_dbname' )
			->from( 'cw_wikis' )
			->where( [ 'wiki_url' => "https://$hostname" ] )
			->caller( __METHOD__ )
			->fetchField();

		return $dbname === false ? null : (string)$dbname;
	}

	/** @return string[] The domains a redirect can use. The main one is first. */
	public function getDomains(): array {
		return array_values( array_unique( [
			$this->options->get( ConfigNames::Subdomain ),
			...$this->options->get( ConfigNames::AdditionalDomains ),
		] ) );
	}

	public function getHostname( string $source, string $domain ): string {
		if ( $domain === '' ) {
			return $source;
		}

		return SubdomainConverter::fromDatabase(
			$source, $this->options->get( ConfigNames::DatabaseSuffix )
		) . ".$domain";
	}

	/**
	 * Gets the source and domain from a subdomain, hostname or URL. The source is only a
	 * database name if it is on one of our domains. Otherwise it is a custom domain.
	 *
	 * @return array{0: string, 1: ?string} The domain is null if there is only a subdomain.
	 */
	public function parseHostname( string $hostname ): array {
		$hostname = strtolower( trim( $hostname ) );
		if ( str_contains( $hostname, '://' ) ) {
			$hostname = (string)parse_url( $hostname, PHP_URL_HOST );
		}

		$domain = array_find(
			$this->getDomains(),
			static fn ( string $domain ): bool => str_ends_with( $hostname, ".$domain" )
		);

		if ( $domain !== null ) {
			$hostname = substr( $hostname, 0, -strlen( ".$domain" ) );
		} elseif ( str_contains( $hostname, '.' ) ) {
			return [ $hostname, '' ];
		}

		$source = SubdomainConverter::toDatabase(
			$hostname, $this->options->get( ConfigNames::DatabaseSuffix )
		);

		return [ $source, $domain ];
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
		$sources = $this->getSources( $dbw->expr( 'cr_expiry', '<=', $dbw->timestamp() ) );

		if ( $sources ) {
			$this->delete( $sources );
			$this->dataStore->resetDatabaseLists( isNewChanges: true );
		}

		return array_keys( $sources );
	}

	/**
	 * Purges the main entry points of old subdomains from the CDN.
	 *
	 * @param array<string, string> $sources The domain of each source.
	 */
	public function purge( array $sources ): void {
		$urls = [];
		foreach ( $sources as $source => $domain ) {
			// New wikis are on the main domain so that can not have anything old either.
			$domains = $domain === '' ? [ '' ] : array_unique( [ $domain, $this->getDomains()[0] ] );
			foreach ( $domains as $name ) {
				$hostname = $this->getHostname( $source, $name );
				foreach ( [ '/', '/wiki', '/wiki/' ] as $path ) {
					$urls[] = "https://$hostname$path";
				}
			}
		}

		if ( $urls ) {
			$this->htmlCacheUpdater->purgeUrls( $urls );
		}
	}

	private function validate(
		string $source,
		string $domain,
		string $target,
		RedirectType $type
	): StatusValue {
		// Without a main domain in the config every redirect has an empty one.
		$status = $domain === '' && !in_array( '', $this->getDomains(), true ) ?
			$this->validateCustomDomain( $source ) :
			$this->validateSubdomain( $source, $domain, $type );

		if ( !$status->isOK() ) {
			return $status;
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

	private function validateCustomDomain( string $hostname ): StatusValue {
		if (
			strlen( $hostname ) > 253 ||
			!preg_match( '/^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D', $hostname )
		) {
			return StatusValue::newFatal( 'createwiki-error-redirectcustomdomain' );
		}

		$isOwnDomain = array_any(
			$this->getDomains(),
			static fn ( string $domain ): bool => str_ends_with( ".$hostname", ".$domain" )
		);

		if ( $isOwnDomain ) {
			return StatusValue::newFatal( 'createwiki-error-redirectdomain', $hostname );
		}

		$dbname = $this->getWikiUsingDomain( $hostname );
		if ( $dbname !== null ) {
			return StatusValue::newFatal( 'createwiki-error-redirectdomaininuse', $hostname, $dbname );
		}

		return StatusValue::newGood();
	}

	private function validateSubdomain(
		string $source,
		string $domain,
		RedirectType $type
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

		if ( !in_array( $domain, $this->getDomains(), true ) ) {
			return StatusValue::newFatal( 'createwiki-error-redirectdomain', $domain );
		}

		// A source is never a wiki and a target always is. That also rules out loops and chains.
		if ( $this->wikiExists( $source ) ) {
			return StatusValue::newFatal( 'createwiki-error-redirectsourceexists', $source );
		}

		return StatusValue::newGood();
	}

	/** @return ?string A timestamp or 'infinity'. Null if it is not valid or not in the future. */
	private function normalizeExpiry( string $expiry ): ?string {
		try {
			$timestamp = (string)ExpiryDef::normalizeExpiry( trim( $expiry ), TS_MW );
		} catch ( InvalidArgumentException ) {
			return null;
		}

		return $timestamp === 'infinity' || $timestamp > ConvertibleTimestamp::now() ? $timestamp : null;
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

	/** @return array<string, string> The domain of each source. */
	private function getSources( IExpression|array $conds ): array {
		$rows = $this->databaseUtils->getGlobalPrimaryDB()->newSelectQueryBuilder()
			->select( [ 'cr_source', 'cr_domain' ] )
			->from( 'cw_redirects' )
			->where( $conds )
			->caller( __METHOD__ )
			->fetchResultSet();

		$sources = [];
		foreach ( $rows as $row ) {
			if ( $row instanceof stdClass ) {
				$sources[$row->cr_source] = $row->cr_domain;
			}
		}

		return $sources;
	}

	/** @param array<string, string> $sources The domain of each source. */
	private function delete( array $sources ): void {
		$this->databaseUtils->getGlobalPrimaryDB()->newDeleteQueryBuilder()
			->deleteFrom( 'cw_redirects' )
			->where( [ 'cr_source' => array_keys( $sources ) ] )
			->caller( __METHOD__ )
			->execute();

		$this->purge( $sources );
	}

	private function log(
		string $action,
		string $performer,
		string $reason,
		string $source,
		string $target,
		?string $expiry
	): void {
		$user = $this->userFactory->newFromName( $performer );
		if ( !$user || !$user->isRegistered() ) {
			return;
		}

		$logEntry = new ManualLogEntry( 'farmer', $action );
		$logEntry->setPerformer( $user );
		$logEntry->setTarget( SpecialPage::getTitleValueFor( 'WikiRedirects' ) );
		$logEntry->setComment( $reason );

		$params = [
			'4::source' => $source,
			'5::target' => $target,
		];

		if ( $expiry !== null ) {
			$params['6:' . FarmerLogFormatter::TYPE_EXPIRY . ':expiry'] = $expiry;
		}

		$logEntry->setParameters( $params );

		$logId = $logEntry->insert( $this->databaseUtils->getCentralWikiPrimaryDB() );
		$logEntry->publish( $logId );
	}
}
