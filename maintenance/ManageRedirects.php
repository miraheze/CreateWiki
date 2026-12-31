<?php

namespace Miraheze\CreateWiki\Maintenance;

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\User\UserFactory;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Services\CreateWikiDatabaseUtils;
use Miraheze\CreateWiki\Services\RedirectManager;
use StatusValue;
use function count;
use function file;
use function implode;
use function preg_split;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function trim;
use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;

class ManageRedirects extends Maintenance {

	private CreateWikiDatabaseUtils $databaseUtils;
	private RedirectManager $redirectManager;
	private UserFactory $userFactory;

	public function __construct() {
		parent::__construct();

		$this->addDescription( 'Lists, adds, removes, imports or purges redirects from old wiki names.' );

		$this->addOption( 'list', 'List all redirects.' );
		$this->addOption( 'add', 'Add a redirect from --source to --target.' );
		$this->addOption( 'remove', 'Remove the redirect for --source.' );
		$this->addOption( 'purge-expired', 'Delete all redirects that have expired.' );
		$this->addOption( 'import',
			'Add every redirect in a file. Each line is an old address and the database name ' .
			'to redirect to separated by whitespace. Lines starting with # are skipped.',
		false, true );

		$this->addOption( 'source', 'Old database name or full address, like old.example.org.', false, true );
		$this->addOption( 'domain',
			'Domain the redirect works on if --source is a database name. ' .
			'Defaults to $wgCreateWikiSubdomain.',
		false, true );
		$this->addOption( 'target', 'Database name of the wiki to redirect to.', false, true );
		$this->addOption( 'expiry',
			'When the redirect expires, like "3 months" or "2027-06-01". Permanent if not set.',
		false, true );
		$this->addOption( 'reason', 'Reason for the change.', false, true );
		$this->addOption( 'user', 'Username of the person running this script.', false, true );

		$this->requireExtension( 'CreateWiki' );
	}

	private function initServices(): void {
		$services = $this->getServiceContainer();
		$this->databaseUtils = $services->get( 'CreateWikiDatabaseUtils' );
		$this->redirectManager = $services->get( 'CreateWikiRedirectManager' );
		$this->userFactory = $services->getUserFactory();
	}

	public function execute(): bool {
		$this->initServices();

		if ( $this->hasOption( 'list' ) ) {
			$this->listRedirects();
			return true;
		}

		if ( $this->hasOption( 'purge-expired' ) ) {
			$sources = $this->redirectManager->purgeExpired();
			$this->output( 'Purged ' . count( $sources ) . " expired redirects.\n" );
			if ( $sources ) {
				$this->output( implode( "\n", $sources ) . "\n" );
			}

			return true;
		}

		if ( $this->hasOption( 'import' ) ) {
			return $this->import( $this->getOption( 'import' ) );
		}

		if ( $this->hasOption( 'add' ) ) {
			return $this->add(
				$this->getRequiredOption( 'source' ),
				$this->getRequiredOption( 'target' ),
				$this->getPerformer()
			);
		}

		if ( $this->hasOption( 'remove' ) ) {
			[ $source ] = $this->parseSource( $this->getRequiredOption( 'source' ) );
			$status = $this->redirectManager->remove(
				source: $source,
				performer: $this->getPerformer(),
				reason: $this->getOption( 'reason', '' )
			);

			return $this->report( $status, "Removed $source." );
		}

		$this->maybeHelp( true );
		return false;
	}

	/** @return array{0: string, 1: ?string} The database name and domain. */
	private function parseSource( string $source ): array {
		if ( str_contains( $source, '.' ) ) {
			return $this->redirectManager->parseHostname( $source );
		}

		$domain = $this->getOption( 'domain', $this->redirectManager->getDomains()[0] );
		return [ strtolower( $source ), strtolower( $domain ) ];
	}

	private function add( string $oldName, string $target, string $performer ): bool {
		[ $source, $domain ] = $this->parseSource( $oldName );
		if ( $domain === null ) {
			$this->error( "$oldName is not on a domain that wikis can use." );
			return false;
		}

		$target = strtolower( $target );
		$status = $this->redirectManager->add(
			source: $source,
			domain: $domain,
			target: $target,
			type: RedirectType::Manual,
			expiry: $this->getOption( 'expiry', 'infinity' ),
			performer: $performer,
			reason: $this->getOption( 'reason', '' )
		);

		$hostname = $this->redirectManager->getHostname( $source, $domain );
		return $this->report( $status, "Added $hostname to $target." );
	}

	private function getPerformer(): string {
		// The log is on the central wiki and needs the ID the user has there.
		if ( !$this->databaseUtils->isCurrentWikiCentral() ) {
			$this->fatalError( 'This script has to be run on ' . $this->databaseUtils->getCentralWikiID() . '.' );
		}

		$name = $this->getOption( 'user', '' );
		$user = $this->userFactory->newFromName( $name );
		if ( !$user || !$user->isRegistered() ) {
			$this->fatalError( "--user has to be an existing account but '$name' is not." );
		}

		return $user->getName();
	}

	private function import( string $path ): bool {
		// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
		$lines = @file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		if ( $lines === false ) {
			$this->fatalError( "Could not read $path." );
		}

		$performer = $this->getPerformer();
		$success = true;
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( $line === '' || str_starts_with( $line, '#' ) ) {
				continue;
			}

			$parts = preg_split( '/\s+/', $line );
			if ( count( $parts ) !== 2 ) {
				$this->error( "Skipped invalid line: $line" );
				$success = false;
				continue;
			}

			[ $oldName, $target ] = $parts;
			$success = $this->add( $oldName, $target, $performer ) && $success;
		}

		return $success;
	}

	private function listRedirects(): void {
		foreach ( $this->redirectManager->getAll() as $redirect ) {
			$expiry = $redirect->cr_expiry ?? 'permanent';
			$hostname = $this->redirectManager->getHostname( $redirect->cr_source, $redirect->cr_domain );
			$this->output( "$hostname -> {$redirect->cr_target} ({$redirect->cr_type}, $expiry)\n" );
		}
	}

	private function report( StatusValue $status, string $success ): bool {
		if ( $status->isOK() ) {
			$this->output( "$success\n" );
			return true;
		}

		$this->error( $status );
		return false;
	}

	private function getRequiredOption( string $name ): string {
		$value = $this->getOption( $name );
		if ( $value === null || $value === '' ) {
			$this->fatalError( "--$name is required." );
		}

		return $value;
	}
}

// @codeCoverageIgnoreStart
return ManageRedirects::class;
// @codeCoverageIgnoreEnd
