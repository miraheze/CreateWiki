<?php

namespace Miraheze\CreateWiki;

use MediaWiki\Config\GlobalVarConfig;
use MediaWiki\Config\SiteConfiguration;
use MediaWiki\Registration\ExtensionProcessor;
use MediaWiki\Registration\ExtensionRegistry;
use Miraheze\CreateWiki\Helpers\SubdomainConverter;
use Wikimedia\StaticArrayWriter;
use function array_column;
use function array_fill_keys;
use function array_flip;
use function array_key_first;
use function array_keys;
use function array_merge;
use function array_search;
use function count;
use function defined;
use function explode;
use function file_exists;
use function file_put_contents;
use function glob;
use function header;
use function in_array;
use function is_bool;
use function min;
use function pathinfo;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function time;
use const CW_DB;
use const LOCK_EX;
use const MW_DB;
use const NS_PROJECT;
use const NS_PROJECT_TALK;
use const PHP_SAPI;

class WikiInitialize {

	/** How long a permanent redirect is cached by browsers, in seconds. */
	private const int REDIRECT_BROWSER_MAX_AGE = 2592000;

	/** The most a temporary redirect, or any redirect in the CDN, is cached for. */
	private const int REDIRECT_MAX_AGE = 86400;

	public SiteConfiguration $config;

	public ?string $dbname = null;

	public string $hostname;
	public string $server;
	public string $sitename;

	public array $wikiDBClusters = [];
	public array $disabledExtensions = [];

	public bool $missing = false;

	private string $cacheDir;

	public function __construct() {
		// Safeguard LocalSettings from being accessed
		if ( !defined( 'MEDIAWIKI' ) ) {
			die( 'Not an entry point.' );
		}

		$this->config = new SiteConfiguration();
	}

	public function setVariables(
		string $cacheDir,
		array $suffixes,
		array $siteMatch
	): void {
		$this->cacheDir = $cacheDir;
		$this->config->suffixes = $suffixes;
		$this->hostname = $_SERVER['HTTP_HOST'] ?? 'undefined';

		// Let's fake a database list - default config should suffice
		if ( !file_exists( $this->cacheDir . '/databases.php' ) ) {
			$databasesArray = [
				'mtime' => 0,
				'databases' => [],
			];
		} else {
			$databasesFile = include $this->cacheDir . '/databases.php';
			$databasesArray = $databasesFile ?: [
				'mtime' => 0,
				'databases' => [],
			];
		}

		if ( !file_exists( $this->cacheDir . '/deleted.php' ) ) {
			$deletedDatabases = [
				'databases' => [],
			];
		} else {
			$databaseDeletedFile = include $this->cacheDir . '/deleted.php';
			$deletedDatabases = $databaseDeletedFile ?: [
				'mtime' => 0,
				'databases' => [],
			];
		}

		// Assign all known wikis
		// @phan-suppress-next-line PhanPartialTypeMismatchProperty
		$this->config->wikis = array_keys( $databasesArray['databases'] );

		// Handle wgServer and wgSitename
		$suffixMatch = array_flip( $siteMatch );
		$this->config->settings['wgServer']['default'] = 'https://' . $suffixMatch[ array_key_first( $suffixMatch ) ];
		$this->config->settings['wgSitename']['default'] = 'No sitename set.';

		foreach ( $databasesArray['databases'] as $db => $data ) {
			foreach ( $suffixes as $suffix ) {
				if ( substr( $db, -strlen( $suffix ) ) === $suffix ) {
					$this->config->settings['wgServer'][$db] = $data['u'] ??
						'https://' . SubdomainConverter::fromDatabase( $db, $suffix ) . '.' .
						$suffixMatch[$suffix];
				}
			}

			$this->config->settings['wgSitename'][$db] = $data['s'];
			$this->wikiDBClusters[$db] = $data['c'];
		}

		foreach ( $deletedDatabases['databases'] as $db => $data ) {
			$this->config->settings['wgSitename'][$db] = $data['s'];
			$this->wikiDBClusters[$db] = $data['c'];
		}

		// We need the CLI to be able to access 'deleted' wikis
		if ( PHP_SAPI == 'cli' && file_exists( $this->cacheDir . '/deleted.php' ) ) {
			// @phan-suppress-next-line PhanPartialTypeMismatchProperty
			$this->config->wikis = array_merge( $this->config->wikis, array_keys( $deletedDatabases['databases'] ) );
		}

		// Now let's formalise our database list to the world
		$this->config->settings['wgLocalDatabases']['default'] = $this->config->wikis;

		// Let's found out what the database name is!
		if ( defined( 'MW_DB' ) ) {
			$this->dbname = MW_DB;
		} elseif ( defined( 'CW_DB' ) ) {
			$this->dbname = CW_DB;
		} elseif ( isset( array_flip( $this->config->settings['wgServer'] )['https://' . $this->hostname] ) ) {
			$this->dbname = (string)array_flip( $this->config->settings['wgServer'] )['https://' . $this->hostname];
		} else {
			$explode = explode( '.', $this->hostname, 2 );

			if ( $explode[0] === 'www' ) {
				$explode = explode( '.', $explode[1], 2 );
			}

			foreach ( $siteMatch as $site => $suffix ) {
				if ( $explode[1] === $site ) {
					$this->dbname = $explode[0] . $suffix;
					break;
				}
			}
		}

		// We use this quite a bit. If we don't have one, something is wrong
		if ( $this->dbname === null ) {
			$this->missing = true;
		} elseif ( !count( $databasesArray['databases'] ) ) {
			$databasesArray['databases'][$this->dbname] = [];
		}

		// As soon as we know the database name, let's assign it
		$this->config->settings['wgDBname'][$this->dbname] = $this->dbname;

		$this->server = (string)( $this->config->settings['wgServer'][$this->dbname] ??
			$this->config->settings['wgServer']['default'] );
		$this->sitename = (string)( $this->config->settings['wgSitename'][$this->dbname] ??
			$this->config->settings['wgSitename']['default'] );

		if ( !in_array( $this->dbname, $this->config->wikis, true ) ) {
			$this->missing = true;
		}

		if ( $this->missing && PHP_SAPI !== 'cli' && !defined( 'MW_DB' ) && !defined( 'CW_DB' ) ) {
			$this->sendRedirect( $siteMatch );
		}
	}

	/**
	 * Gets the URL and expiry of the redirect for the requested host, if it has one.
	 *
	 * @param array<string, string> $siteMatch
	 * @return ?array{url: string, expiry: ?int}
	 */
	public function getRedirect( array $siteMatch ): ?array {
		if ( !file_exists( $this->cacheDir . '/redirects.php' ) ) {
			return null;
		}

		$source = strtolower( $this->hostname );
		$parts = explode( '.', $source, 2 );
		if ( $parts[0] === 'www' ) {
			$parts = explode( '.', $parts[1] ?? '', 2 );
		}

		// Custom domains are stored in full and have no domain.
		$domain = $parts[1] ?? '';
		if ( isset( $siteMatch[$domain] ) ) {
			$source = SubdomainConverter::toDatabase( $parts[0], $siteMatch[$domain] );
		} else {
			$domain = '';
		}

		$redirects = include $this->cacheDir . '/redirects.php';
		$redirect = $redirects['redirects'][$source] ?? null;
		if ( $redirect === null || $redirect['d'] !== $domain ) {
			return null;
		}

		$expiry = $redirect['e'] ?? null;
		$url = $this->config->settings['wgServer'][$redirect['t']] ?? null;
		if ( $url === null || ( $expiry !== null && $expiry <= time() ) ) {
			return null;
		}

		return [
			'url' => $url,
			'expiry' => $expiry,
		];
	}

	private function sendRedirect( array $siteMatch ): void {
		$redirect = $this->getRedirect( $siteMatch );
		if ( $redirect === null ) {
			return;
		}

		$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
		if ( !str_starts_with( $requestUri, '/' ) ) {
			$requestUri = '/';
		}

		header( 'X-Wiki-Redirect: 1' );

		if ( !in_array( $_SERVER['REQUEST_METHOD'] ?? 'GET', [ 'GET', 'HEAD' ], true ) ) {
			// A 301 would turn the request into a GET and lose the body.
			header( 'Cache-Control: no-store' );
			header( 'Location: ' . $redirect['url'] . $requestUri, true, 308 );
			exit();
		}

		$sharedMaxAge = self::REDIRECT_MAX_AGE;
		$maxAge = self::REDIRECT_BROWSER_MAX_AGE;
		if ( $redirect['expiry'] !== null ) {
			// Never cache it for longer than it exists or the name can not be reused cleanly.
			$sharedMaxAge = $maxAge = min( $redirect['expiry'] - time(), self::REDIRECT_MAX_AGE );
		}

		header( "Cache-Control: public, s-maxage=$sharedMaxAge, max-age=$maxAge" );
		header( 'Location: ' . $redirect['url'] . $requestUri, true, 301 );
		exit();
	}

	public function readCache(): void {
		// If we don't have a cache file, let us exit here
		if ( !file_exists( $this->cacheDir . '/' . $this->dbname . '.php' ) ) {
			return;
		}

		// @phan-suppress-next-line SecurityCheck-PathTraversal
		$cacheArray = include $this->cacheDir . '/' . $this->dbname . '.php';

		// Assign top level variables first
		$this->config->settings['wgSitename'][$this->dbname] = $cacheArray['core']['wgSitename'] ??
			$this->config->settings['wgSitename']['default'];
		$this->config->settings['wgLanguageCode'][$this->dbname] = $cacheArray['core']['wgLanguageCode'] ?? 'en';
		if ( isset( $cacheArray['url'] ) && $cacheArray['url'] ) {
			$this->config->settings['wgServer'][$this->dbname] = $cacheArray['url'];
		}

		// Assign states
		if ( isset( $cacheArray['states']['private'] ) ) {
			$this->config->settings['cwPrivate'][$this->dbname] = (bool)$cacheArray['states']['private'];
		}

		if ( isset( $cacheArray['states']['closed'] ) ) {
			$this->config->settings['cwClosed'][$this->dbname] = (bool)$cacheArray['states']['closed'];
		}

		if ( isset( $cacheArray['states']['inactive'] ) ) {
			$this->config->settings['cwInactive'][$this->dbname] = (
				( $cacheArray['states']['inactive'] ?? false ) === 'exempt'
			) ? 'exempt' : (bool)$cacheArray['states']['inactive'];
		}

		$tags = [];
		foreach ( ( $cacheArray['states'] ?? [] ) as $state => $value ) {
			if ( $value !== 'exempt' && (bool)$value ) {
				$tags[] = $state;
			}
		}

		$this->config->siteParamsCallback = static fn (): array => [
			'suffix' => null,
			'lang' => $cacheArray['core']['wgLanguageCode'] ?? 'en',
			'tags' => array_merge( ( $cacheArray['extensions'] ?? [] ), $tags ),
			'params' => [],
		];

		// The following is ManageWiki additional code
		// If ManageWiki isn't installed, this does nothing

		// Assign settings
		if ( isset( $cacheArray['settings'] ) ) {
			foreach ( (array)$cacheArray['settings'] as $var => $val ) {
				$this->config->settings[$var][$this->dbname] = $val;
			}
		}

		// Assign extensions variables now
		if ( isset( $cacheArray['extensions'] ) ) {
			foreach ( (array)$cacheArray['extensions'] as $var ) {
				$this->config->settings[$var][$this->dbname] = true;
			}
		}

		// Handle namespaces - additional settings will be done in ManageWiki
		if ( isset( $cacheArray['namespaces'] ) ) {
			foreach ( (array)$cacheArray['namespaces'] as $name => $ns ) {
				if ( (int)$ns['id'] === NS_PROJECT ) {
					$this->config->settings['wgMetaNamespace'][$this->dbname] = $name;
				} elseif ( (int)$ns['id'] === NS_PROJECT_TALK ) {
					$this->config->settings['wgMetaNamespaceTalk'][$this->dbname] = $name;
				} else {
					$this->config->settings['wgExtraNamespaces'][$this->dbname][(int)$ns['id']] = $name;
				}
				$this->config->settings['wgNamespacesToBeSearchedDefault'][$this->dbname][(int)$ns['id']] =
					$ns['searchable'];
				$this->config->settings['wgNamespacesWithSubpages'][$this->dbname][(int)$ns['id']] =
					$ns['subpages'];
				$this->config->settings['wgNamespaceContentModels'][$this->dbname][(int)$ns['id']] =
					$ns['contentmodel'];

				if ( $ns['content'] ) {
					$this->config->settings['wgContentNamespaces'][$this->dbname][] = (int)$ns['id'];
				}

				if ( $ns['protection'] ) {
					$this->config->settings['wgNamespaceProtection'][$this->dbname][(int)$ns['id']] = [
						$ns['protection']
					];
				}

				foreach ( (array)$ns['aliases'] as $alias ) {
					$this->config->settings['wgNamespaceAliases'][$this->dbname][$alias] = (int)$ns['id'];
				}
			}
		}

		// Handle Permissions
		if ( isset( $cacheArray['permissions'] ) ) {
			foreach ( (array)$cacheArray['permissions'] as $group => $perm ) {
				foreach ( (array)$perm['permissions'] as $right ) {
					$this->config->settings['wgGroupPermissions'][$this->dbname][$group][$right] = true;
				}

				foreach ( (array)$perm['addgroups'] as $name ) {
					$this->config->settings['wgAddGroups'][$this->dbname][$group][] = $name;
				}

				foreach ( (array)$perm['removegroups'] as $name ) {
					$this->config->settings['wgRemoveGroups'][$this->dbname][$group][] = $name;
				}

				foreach ( (array)$perm['addself'] as $name ) {
					$this->config->settings['wgGroupsAddToSelf'][$this->dbname][$group][] = $name;
				}

				foreach ( (array)$perm['removeself'] as $name ) {
					$this->config->settings['wgGroupsRemoveFromSelf'][$this->dbname][$group][] = $name;
				}

				if ( (array)$perm['autopromote'] !== [] ) {
					$onceId = array_search( 'once', $perm['autopromote'], true );

					if ( !is_bool( $onceId ) ) {
						unset( $perm['autopromote'][$onceId] );
						$promoteVar = 'wgAutopromoteOnce';
					} else {
						$promoteVar = 'wgAutopromote';
					}

					$this->config->settings[$promoteVar][$this->dbname][$group] = $perm['autopromote'];
				}
			}
		}
	}

	public function loadExtensions(): void {
		// If we don't have a cache file, let us exit here
		if ( !file_exists( $this->cacheDir . '/' . $this->dbname . '.php' ) ) {
			return;
		}

		// @phan-suppress-next-line SecurityCheck-PathTraversal
		$cacheArray = include $this->cacheDir . '/' . $this->dbname . '.php';
		$config = new GlobalVarConfig( 'wg' );

		if ( !file_exists( "{$this->cacheDir}/extension-list.php" ) ) {
			$queue = array_fill_keys( array_merge(
					glob( $config->get( 'ExtensionDirectory' ) . '/*/extension*.json' ),
					glob( $config->get( 'StyleDirectory' ) . '/*/skin.json' )
				),
			true );

			$processor = new ExtensionProcessor();
			foreach ( $queue as $path => $_ ) {
				$processor->extractInfoFromFile( $path );
			}

			$data = $processor->getExtractedInfo();
			$list = array_column( $data['credits'], 'path', 'name' );

			$contents = StaticArrayWriter::write( $list, 'Auto-generated extension list cache.' );
			file_put_contents( "{$this->cacheDir}/extension-list.php", $contents, LOCK_EX );
		} else {
			$list = include "{$this->cacheDir}/extension-list.php";
		}

		if ( isset( $cacheArray['extensions'] ) ) {
			foreach ( $config->get( 'ManageWikiExtensions' ) as $name => $ext ) {
				$this->config->settings[ $ext['var'] ]['default'] = false;

				if ( in_array( $ext['var'], (array)$cacheArray['extensions'], true ) &&
					!in_array( $name, $this->disabledExtensions, true )
				) {
					$path = $list[ $ext['name'] ] ?? false;

					$pathInfo = pathinfo( $path )['extension'] ?? false;
					if ( $path && $pathInfo === 'json' ) {
						ExtensionRegistry::getInstance()->queue( $path );
					}
				}
			}
		}
	}
}
