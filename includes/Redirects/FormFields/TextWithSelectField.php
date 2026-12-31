<?php

namespace Miraheze\CreateWiki\Redirects\FormFields;

use MediaWiki\HTMLForm\Field\HTMLTextField;
use MediaWiki\HTMLForm\HTMLFormActionFieldLayout;

class TextWithSelectField extends HTMLTextField {

	/** @inheritDoc */
	protected function getFieldLayoutOOUI( $inputField, $config ): HTMLFormActionFieldLayout {
		$name = $this->mParams['select'];
		$select = $this->mParent->getField( $name );
		$value = $this->mParent->mFieldData[$name] ?? $select->getDefault();
		$config['classes'][] = 'ext-createwiki-textwithselect';

		return new HTMLFormActionFieldLayout(
			$inputField, $select->getInputOOUI( $value ), $config
		);
	}

	/** @inheritDoc */
	protected function shouldInfuseOOUI(): true {
		return true;
	}
}
