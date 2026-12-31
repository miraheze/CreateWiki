<?php

namespace Miraheze\CreateWiki\Maintenance;

use MediaWiki\Maintenance\Maintenance;
use MediaWiki\User\UserFactory;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Services\CreateWikiDatabaseUtils;
use Miraheze\CreateWiki\Services\CreateWikiNotificationsManager;
use Miraheze\CreateWiki\Services\WikiManagerFactory;
use function ctype_digit;
use function strtolower;

class RenameWiki extends Maintenance {

	private CreateWikiDatabaseUtils $databaseUtils;
	private CreateWikiNotificationsManager $notificationsManager;
	private UserFactory $userFactory;
	private WikiManagerFactory $wikiManagerFactory;

	public function __construct() {
		parent::__construct();

		$this->addDescription(
			'Renames a wiki from it\'s original name to a new name. ' .
			'Will NOT perform core database operations so run AFTER new ' .
			'database exists and while old one still exists.'
		);

		$this->addOption( 'rename', 'Performs the rename. If not, will output rename information.' );
		$this->addOption( 'old', 'Old wiki database name', true, true );
		$this->addOption( 'new', 'New wiki database name', true, true );

		$this->addOption( 'user',
			'Username of the person running this script. ' .
			'Will be used in the log and notification.',
		true, true );

		$this->addOption( 'redirect-days',
			'How many days the old name redirects to the new one. ' .
			'Defaults to $wgCreateWikiRenameRedirectDays.',
		false, true );
		$this->addOption( 'no-redirect', 'Do not leave a redirect from the old name.' );

		$this->requireExtension( 'CreateWiki' );
	}

	private function initServices(): void {
		$services = $this->getServiceContainer();
		$this->databaseUtils = $services->get( 'CreateWikiDatabaseUtils' );
		$this->userFactory = $services->getUserFactory();
		$this->notificationsManager = $services->get( 'CreateWikiNotificationsManager' );
		$this->wikiManagerFactory = $services->get( 'WikiManagerFactory' );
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

	public function execute(): void {
		$this->initServices();
		$user = $this->getPerformer();
		$old = strtolower( $this->getOption( 'old' ) );
		$new = strtolower( $this->getOption( 'new' ) );

		$redirectDays = $this->hasOption( 'no-redirect' ) ? '0' : $this->getOption( 'redirect-days' );
		if ( $redirectDays !== null && !ctype_digit( $redirectDays ) ) {
			$this->fatalError( '--redirect-days must be a whole number.' );
		}

		if ( $this->hasOption( 'rename' ) ) {
			$this->output( "Renaming $old to $new. If this is wrong, Ctrl-C now!\n" );

			// let's count down JUST to be safe!
			$this->countDown( 10 );

			$wikiManager = $this->wikiManagerFactory->newInstance( $old );
			$rename = $wikiManager->rename(
				newDatabaseName: $new,
				redirectDomain: $this->getConfig()->get( ConfigNames::Subdomain ),
				redirectDays: $redirectDays === null ? null : (int)$redirectDays,
				performer: $user
			);

			if ( $rename ) {
				$this->fatalError( $rename );
			}
		} else {
			$this->output( "Wiki $old will be renamed to $new\n" );
		}

		$this->output( "Done.\n" );

		if ( $this->hasOption( 'rename' ) ) {
			$message = "Hello!\nThis is an automatic notification from CreateWiki notifying you that " .
				"just now $user has renamed the following wiki from CreateWiki and " .
				"associated extensions - From $old to $new.";

			$notificationData = [
				'type' => 'wiki-rename',
				'subject' => 'Wiki Rename Notification',
				'body' => $message,
			];

			$this->notificationsManager->sendNotification(
				data: $notificationData,
				// No receivers, it will send to configured email
				receivers: []
			);
		}
	}
}

// @codeCoverageIgnoreStart
return RenameWiki::class;
// @codeCoverageIgnoreEnd
