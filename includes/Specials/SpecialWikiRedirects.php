<?php

namespace Miraheze\CreateWiki\Specials;

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Permissions\PermissionStatus;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use Miraheze\CreateWiki\Redirects\RedirectType;
use Miraheze\CreateWiki\Redirects\WikiRedirectsPager;
use Miraheze\CreateWiki\Services\CreateWikiDatabaseUtils;
use Miraheze\CreateWiki\Services\CreateWikiValidator;
use Miraheze\CreateWiki\Services\RedirectManager;
use Wikimedia\Rdbms\IDBAccessObject;
use function strtolower;
use function trim;

class SpecialWikiRedirects extends SpecialPage {

	private const string MANAGE_RIGHT = 'createwiki-manageredirects';

	public function __construct(
		private readonly CreateWikiDatabaseUtils $databaseUtils,
		private readonly CreateWikiValidator $validator,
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
		$formDescriptor = [
			'source' => [
				'type' => 'text',
				'label-message' => 'wikiredirects-label-source-subdomain',
				'help-message' => 'wikiredirects-help-source',
				'required' => true,
				'maxlength' => 64,
			],
			'target' => [
				'type' => 'text',
				'label-message' => 'wikiredirects-label-target-dbname',
				'required' => true,
				'maxlength' => 64,
			],
			'days' => [
				'type' => 'int',
				'label-message' => 'wikiredirects-label-days',
				'help-message' => 'wikiredirects-help-days',
				'min' => 1,
				'max' => 36500,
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
		$source = $this->validator->getDatabaseFromSubdomain(
			$this->validator->getValidSubdomain( trim( $formData['source'] ) )
		);

		$target = strtolower( trim( $formData['target'] ) );
		$days = (string)$formData['days'] === '' ? null : (int)$formData['days'];

		$status = $this->redirectManager->add(
			source: $source,
			target: $target,
			type: RedirectType::Manual,
			days: $days,
			performer: $this->getUser()->getName(),
			reason: $formData['reason']
		);

		if ( $status->isOK() ) {
			$this->getOutput()->addHTML( Html::successBox(
				$this->msg( 'wikiredirects-add-success', $source, $target )->escaped()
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

		$formDescriptor = [
			'info' => [
				'type' => 'info',
				'default' => $this->msg(
					'wikiredirects-remove-text', $source, $redirect->cr_target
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
			->setSubmitCallback( fn ( array $formData ): Status => $this->onSubmitRemove( $source, $formData ) )
			->show();
	}

	private function onSubmitRemove( string $source, array $formData ): Status {
		$status = $this->redirectManager->remove(
			source: $source,
			performer: $this->getUser()->getName(),
			reason: $formData['reason']
		);

		if ( $status->isOK() ) {
			$this->getOutput()->addHTML( Html::successBox(
				$this->msg( 'wikiredirects-remove-success', $source )->escaped()
			) );
		}

		return Status::wrap( $status );
	}

	private function showRedirects( bool $canManage ): void {
		$pager = new WikiRedirectsPager(
			$this->getContext(),
			$this->getLinkRenderer(),
			$this->databaseUtils,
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
