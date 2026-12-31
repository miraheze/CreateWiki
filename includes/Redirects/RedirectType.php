<?php

namespace Miraheze\CreateWiki\Redirects;

enum RedirectType: string {
	case Manual = 'manual';
	case Rename = 'rename';
}
