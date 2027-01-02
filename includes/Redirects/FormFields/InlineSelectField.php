<?php

namespace Miraheze\CreateWiki\Redirects\FormFields;

use MediaWiki\HTMLForm\Field\HTMLSelectField;
use OOUI\DropdownInputWidget;

class InlineSelectField extends HTMLSelectField {

	/** @inheritDoc */
	public function getInputOOUI( $value ): DropdownInputWidget {
		$widget = parent::getInputOOUI( $value );
		'@phan-var DropdownInputWidget $widget';
		// There is no visible label so screen readers need this.
		return $widget->setTitle( $this->mParams['title'] );
	}

	/** @inheritDoc */
	public function hasVisibleOutput(): false {
		return false;
	}
}
