<?php

namespace Miraheze\CreateWiki\Helpers;

use function str_replace;
use function strlen;
use function substr;

class SubdomainConverter {

	public static function toDatabase( string $subdomain, string $suffix ): string {
		return str_replace( '-', '_', $subdomain ) . $suffix;
	}

	public static function fromDatabase( string $database, string $suffix ): string {
		return str_replace( '_', '-', substr( $database, 0, -strlen( $suffix ) ) );
	}
}
