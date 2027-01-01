<?php

namespace Miraheze\CreateWiki\Specials;

use MediaWiki\CommentFormatter\CommentFormatter;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Xml\XmlSelect;
use Miraheze\CreateWiki\Redirects\FormFields\InlineSelectField;
use Miraheze\CreateWiki\Redirects\FormFields\TextWithSelectField;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Redirects\WikiRedirectsPager;
use Miraheze\CreateWiki\Services\CreateWikiDatabaseUtils;
use Miraheze\CreateWiki\Services\RedirectManager;
use Wikimedia\Rdbms\IDBAccessObject;
use function array_combine;
use function array_map;
use function strtolower;
use function trim;

class SpecialWikiRedirects extends SpecialPage {

	private const string MANAGE_RIGHT = 'createwiki-manageredirects';

	public function __construct(
		private readonly CommentFormatter $commentFormatter,
		private readonly CreateWikiDatabaseUtils $databaseUtils,
		private readonly RedirectManager $redirectManager,
	) {
		parent::__construct( 'WikiRedirects' );
	}

	/**
	 * Everyone can see the list but changing it needs a right.
	 *
	 * @param ?string $par
	 * @throws ErrorPageError
	 */
	public function execute( $par ): void {
		if ( !$this->databaseUtils->isCurrentWikiCentral() ) {
			throw new ErrorPageError( 'errorpagetitle', 'createwiki-wikinotcentralwiki' );
		}

		$this->setHeaders();

		if ( $par ) {
			$this->assertCanManage();
			$this->checkReadOnly();
			$this->getOutput()->addBacklinkSubtitle( $this->getPageTitle() );
			$this->showRemoveForm( $par );
			return;
		}

		$this->getOutput()->addWikiMsg( 'wikiredirects-info' );

		// This also is false for blocked users.
		$canManage = $this->getAuthority()->isDefinitelyAllowed( self::MANAGE_RIGHT );
		if ( $canManage ) {
			$this->showAddForm();
		}

		$this->showRedirects( $canManage );
	}

	/** @throws PermissionsError */
	private function assertCanManage(): void {
		$status = PermissionStatus::newEmpty();
		if ( !$this->getAuthority()->authorizeAction( self::MANAGE_RIGHT, $status ) ) {
			throw new PermissionsError( self::MANAGE_RIGHT, $status );
		}
	}

	private function showAddForm(): void {
		$domains = $this->redirectManager->getDomains();
		$this->getOutput()->addModuleStyles( [
			'ext.createwiki.wikiredirects.oouiform.styles',
			// The expiry field uses icons from these but does not load them.
			'oojs-ui.styles.icons-editing-advanced',
			'oojs-ui.styles.icons-editing-core',
		] );

		$formDescriptor = [
			'source' => [
				'class' => TextWithSelectField::class,
				'select' => 'domain',
				'label-message' => 'wikiredirects-label-source-subdomain',
				'help-message' => 'wikiredirects-help-source',
				'required' => true,
				'maxlength' => 255,
			],
			'domain' => [
				'class' => InlineSelectField::class,
				'title' => $this->msg( 'wikiredirects-label-domain' )->text(),
				'options' => array_combine(
					array_map( static fn ( string $domain ): string => ".$domain", $domains ),
					$domains
				) + [ $this->msg( 'wikiredirects-custom-domain' )->text() => '' ],
				'default' => $domains[0],
			],
			'target' => [
				'type' => 'text',
				'label-message' => 'wikiredirects-label-target-dbname',
				'required' => true,
				'maxlength' => 64,
			],
			'expiry' => [
				'type' => 'expiry',
				'label-message' => 'wikiredirects-label-expires',
				'options' => XmlSelect::parseOptionsMessage(
					$this->msg( 'wikiredirects-expiry-options' )->text()
				),
				'default' => 'infinite',
				'required' => true,
			],
			'reason' => [
				'type' => 'text',
				'label-message' => 'wikiredirects-label-reason',
				'required' => true,
			],
		];

		HTMLForm::factory( 'ooui', $formDescriptor, $this->getContext(), 'wikiredirects-add' )
			->setFormIdentifier( 'wikiredirects-add' )
			->setTitle( $this->getPageTitle() )
			->setWrapperLegendMsg( 'wikiredirects-add-header' )
			->setSubmitTextMsg( 'wikiredirects-add-submit' )
			->setSubmitCallback( $this->onSubmitAdd( ... ) )
			->show();
	}

	private function onSubmitAdd( array $formData ): Status {
		// The domain in a full address is more specific than the dropdown.
		[ $source, $domain ] = $this->redirectManager->parseHostname( $formData['source'] );
		$domain ??= $formData['domain'];
		$target = strtolower( trim( $formData['target'] ) );

		$status = $this->redirectManager->add(
			source: $source,
			domain: $domain,
			target: $target,
			type: RedirectType::Manual,
			expiry: $formData['expiry'],
			performer: $this->getUser()->getName(),
			reason: $formData['reason']
		);

		if ( $status->isOK() ) {
			$this->getOutput()->addHTML( Html::successBox(
				$this->msg(
					'wikiredirects-add-success',
					$this->redirectManager->getHostname( $source, $domain ), $target
				)->escaped()
			) );
		}

		return Status::wrap( $status );
	}

	private function showRemoveForm( string $source ): void {
		$redirect = $this->redirectManager->get( $source, IDBAccessObject::READ_NORMAL );
		if ( !$redirect ) {
			$this->getOutput()->addHTML( Html::errorBox(
				$this->msg( 'createwiki-error-redirectmissing', $source )->escaped()
			) );
			return;
		}

		$hostname = $this->redirectManager->getHostname( $source, $redirect->cr_domain );
		$formDescriptor = [
			'info' => [
				'type' => 'info',
				'default' => $this->msg(
					$redirect->cr_domain === '' ?
						'wikiredirects-remove-text-custom' : 'wikiredirects-remove-text',
					$hostname, $redirect->cr_target
				)->text(),
			],
			'reason' => [
				'type' => 'text',
				'label-message' => 'wikiredirects-label-reason',
				'required' => true,
			],
		];

		HTMLForm::factory( 'ooui', $formDescriptor, $this->getContext(), 'wikiredirects-remove' )
			->setFormIdentifier( 'wikiredirects-remove' )
			->setTitle( $this->getPageTitle( $source ) )
			->setWrapperLegendMsg( 'wikiredirects-remove-header' )
			->setSubmitTextMsg( 'wikiredirects-remove' )
			->setSubmitDestructive()
			->setSubmitCallback(
				fn ( array $formData ): Status => $this->onSubmitRemove( $source, $hostname, $formData )
			)
			->show();
	}

	private function onSubmitRemove( string $source, string $hostname, array $formData ): Status {
		$status = $this->redirectManager->remove(
			source: $source,
			performer: $this->getUser()->getName(),
			reason: $formData['reason']
		);

		if ( $status->isOK() ) {
			$this->getOutput()->addHTML( Html::successBox(
				$this->msg( 'wikiredirects-remove-success', $hostname )->escaped()
			) );
		}

		return Status::wrap( $status );
	}

	private function showRedirects( bool $canManage ): void {
		$pager = new WikiRedirectsPager(
			$this->commentFormatter,
			$this->getContext(),
			$this->getLinkRenderer(),
			$this->databaseUtils,
			$this->redirectManager,
			$canManage
		);

		$this->getOutput()->addParserOutputContent(
			$pager->getFullOutput(),
			ParserOptions::newFromContext( $this->getContext() )
		);
	}

	/** @inheritDoc */
	protected function getGroupName(): string {
		return 'wiki';
	}

	/** @inheritDoc */
	public function doesWrites(): true {
		return true;
	}
}
