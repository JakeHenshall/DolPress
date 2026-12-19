<?php
/**
 * Build a production ZIP that installs without Composer or Node.
 *
 * Usage: php bin/package.php   (run `npm run build` first, or use `npm run package`)
 * Prints the ZIP path on success; exits non-zero with a message on failure.
 *
 * @package DolPress
 */

declare(strict_types=1);

$root = dirname( __DIR__ );

/**
 * Prints an error and stops the build.
 */
function dolpress_package_fail( string $message ): never {
	fwrite( STDERR, 'package: ' . $message . PHP_EOL );
	exit( 1 );
}

// Version comes from the plugin header so the ZIP name can never drift from it.
$header = (string) file_get_contents( $root . '/dolpress.php', false, null, 0, 8192 );
if ( ! preg_match( '/^[ \t\/*#@]*Version:\s*([0-9A-Za-z.\-+]+)\s*$/mi', $header, $match ) ) {
	dolpress_package_fail( 'could not read "Version:" from the dolpress.php plugin header.' );
}
$version = $match[1];

// The plugin ships prebuilt assets; refuse to package without them.
$required = array( 'editor.js', 'parser-worker.js', 'frontend.js', 'editor.css', 'frontend.css' );
$missing  = array();
foreach ( $required as $asset ) {
	$path = $root . '/assets/dist/' . $asset;
	if ( ! is_file( $path ) || 0 === filesize( $path ) ) {
		$missing[] = 'assets/dist/' . $asset;
	}
}
if ( array() !== $missing ) {
	dolpress_package_fail( 'missing built assets (' . implode( ', ', $missing ) . '). Run `npm run build` first.' );
}

$dist = $root . '/dist';
$zip  = $dist . '/dolpress-' . $version . '.zip';

if ( ! is_dir( $dist ) && ! mkdir( $dist, 0755, true ) ) {
	dolpress_package_fail( 'could not create ' . $dist );
}

// Top-level entries never shipped. Dotfiles and dot-directories are always skipped.
$exclude_top = array(
	'bin',
	'dist',
	'node_modules',
	'playwright-report',
	'src',
	'TempleOS-archive',
	'test-results',
	'tests',
	'vendor',
	'composer.json',
	'composer.lock',
	'package.json',
	'package-lock.json',
	'phpcs.xml',
	'phpcs.xml.dist',
	'phpstan.neon',
	'phpstan.neon.dist',
	'phpunit.xml',
	'phpunit.xml.dist',
	'playwright.config.ts',
	'tsconfig.json',
	'CLAUDE.md',
	'AGENTS.md',
);

// File names skipped anywhere in the tree.
$exclude_any = array( 'Thumbs.db', 'desktop.ini' );

$iterator = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		static function ( SplFileInfo $current ) use ( $root, $exclude_top, $exclude_any ): bool {
			$relative = substr( $current->getPathname(), strlen( $root ) + 1 );
			$top      = explode( DIRECTORY_SEPARATOR, $relative )[0];
			$name     = $current->getFilename();
			if ( str_starts_with( $name, '.' ) || in_array( $name, $exclude_any, true ) ) {
				return false; // .git, .github, .DS_Store, .phpunit.cache, .claude, .env, ...
			}
			if ( in_array( $top, $exclude_top, true ) ) {
				return false;
			}
			return ! ( $current->isFile() && preg_match( '/\.(map|log|zip)$/i', $name ) );
		}
	)
);

$archive = new ZipArchive();
if ( true !== $archive->open( $zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
	dolpress_package_fail( 'could not create ' . $zip );
}

$count = 0;
foreach ( $iterator as $file ) {
	if ( ! $file->isFile() ) {
		continue;
	}
	$relative = substr( $file->getPathname(), strlen( $root ) + 1 );
	$archive->addFile( $file->getPathname(), 'dolpress/' . str_replace( '\\', '/', $relative ) );
	++$count;
}

if ( ! $archive->close() || 0 === $count ) {
	dolpress_package_fail( 'failed to write ' . $zip );
}

echo $zip, PHP_EOL;
