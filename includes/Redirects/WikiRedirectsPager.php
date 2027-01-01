<?php

namespace Miraheze\CreateWiki\Redirects;

use MediaWiki\CommentFormatter\CommentFormatter;
use MediaWiki\Context\IContextSource;
use MediaWiki\Linker\LinkRenderer;
use MediaWiki\Pager\TablePager;
use MediaWiki\SpecialPage\SpecialPage;
use Miraheze\CreateWiki\Services\CreateWikiDatabaseUtils;
use Miraheze\CreateWiki\Services\RedirectManager;
use function htmlspecialchars;

class WikiRedirectsPager extends TablePager {

	public function __construct(
		private readonly CommentFormatter $commentFormatter,
		IContextSource $context,
		LinkRenderer $linkRenderer,
		CreateWikiDatabaseUtils $databaseUtils,
		private readonly RedirectManager $redirectManager,
		private readonly bool $canManage,
	) {
		$this->mDb = $databaseUtils->getGlobalReplicaDB();
		parent::__construct( $context, $linkRenderer );
	}

	/** @inheritDoc */
	public function getFieldNames(): array {
		$fields = [
			'cr_source' => $this->msg( 'wikiredirects-label-source' )->text(),
			'cr_target' => $this->msg( 'wikiredirects-label-target' )->text(),
			'cr_type' => $this->msg( 'wikiredirects-label-type' )->text(),
			'cr_timestamp' => $this->msg( 'wikiredirects-label-timestamp' )->text(),
			'cr_expiry' => $this->msg( 'wikiredirects-label-expiry' )->text(),
			'cr_performer' => $this->msg( 'wikiredirects-label-performer' )->text(),
			'cr_reason' => $this->msg( 'wikiredirects-label-reason' )->text(),
		];

		if ( $this->canManage ) {
			$fields['actions'] = $this->msg( 'wikiredirects-label-actions' )->text();
		}

		return $fields;
	}

	/** @inheritDoc */
	public function formatValue( $name, $value ): string {
		return match ( $name ) {
			'cr_source' => htmlspecialchars( $this->redirectManager->getHostname(
				$value, $this->getCurrentRow()->cr_domain
			) ),
			// Messages used here: wikiredirects-type-manual, wikiredirects-type-rename
			'cr_type' => $this->msg( "wikiredirects-type-$value" )->escaped(),
			'cr_timestamp' => htmlspecialchars( $this->formatTimestamp( $value ) ),
			'cr_expiry' => $this->formatExpiry( $value ),
			'cr_reason' => $this->commentFormatter->format( (string)$value ),
			'actions' => $this->getLinkRenderer()->makeKnownLink(
				SpecialPage::getTitleValueFor(
					'WikiRedirects', $this->getCurrentRow()->cr_source
				),
				$this->msg( 'wikiredirects-remove' )->text()
			),
			default => htmlspecialchars( (string)$value ),
		};
	}

	private function formatExpiry( ?string $expiry ): string {
		return match ( true ) {
			$expiry === null => $this->msg( 'wikiredirects-permanent' )->escaped(),
			$expiry <= $this->getDatabase()->timestamp() => $this->msg(
				'wikiredirects-expired', $this->formatTimestamp( $expiry )
			)->escaped(),
			default => htmlspecialchars( $this->formatTimestamp( $expiry ) ),
		};
	}

	private function formatTimestamp( string $timestamp ): string {
		return $this->getLanguage()->userTimeAndDate( $timestamp, $this->getUser() );
	}

	/** @inheritDoc */
	public function getQueryInfo(): array {
		return [
			'tables' => [
				'cw_redirects',
			],
			'fields' => [
				'cr_source',
				'cr_domain',
				'cr_target',
				'cr_type',
				'cr_timestamp',
				'cr_expiry',
				'cr_performer',
				'cr_reason',
			],
			'conds' => [],
		];
	}

	/** @inheritDoc */
	public function getDefaultSort(): string {
		return 'cr_source';
	}

	/** @inheritDoc */
	public function isFieldSortable( $field ): bool {
		return $field === 'cr_source';
	}
}
