<?php

namespace Miraheze\CreateWiki\Logging;

use MediaWiki\Api\ApiResult;
use MediaWiki\Logging\LogFormatter;
use MediaWiki\Message\Message;
use MediaWiki\SpecialPage\SpecialPage;
use Wikimedia\Message\ScalarParam;

class FarmerLogFormatter extends LogFormatter {

	public const string TYPE_EXPIRY = 'expiry';
	public const string TYPE_REQUEST_LINK = 'request-link';

	/** @inheritDoc */
	protected function formatParameterValue( mixed $type, mixed $value ): mixed {
		return match ( $type ) {
			self::TYPE_EXPIRY => $this->context->getLanguage()->formatExpiry(
				$value, true, 'infinity', $this->context->getUser()
			),
			self::TYPE_REQUEST_LINK => $this->formatRequestLink( (int)$value ),
			default => parent::formatParameterValue( $type, $value ),
		};
	}

	/** @inheritDoc */
	protected function formatParameterValueForApi( $name, $type, $value ): array {
		return $type === self::TYPE_EXPIRY ?
			[ $name => ApiResult::formatExpiry( $value ) ] :
			parent::formatParameterValueForApi( $name, $type, $value );
	}

	private function formatRequestLink( int $requestId ): ScalarParam|string {
		$title = SpecialPage::getTitleFor( 'RequestWikiQueue', (string)$requestId );
		$link = $this->makePageLink( $title, [], "#$requestId" );

		return $this->plaintext ? $link : Message::rawParam( $link );
	}
}
