<?php
/**
 * WP-CLI commands.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The browser has been the only way to run a backup, which makes the one thing this
 * plugin most needs — running the whole cycle repeatedly and checking the result —
 * a manual chore nobody does often enough.
 *
 * On the command line there is no execution limit and no tab to keep open, so a
 * backup is one blocking loop over the same `Runner::tick()` the browser calls.
 */
final class Cli {

	/**
	 * Creates a backup and runs it to completion.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitecarry backup
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function backup( $args, $assoc_args ) {
		if ( '' !== Background::running_job_id() ) {
			\WP_CLI::error( 'A backup is already running. Wait for it to finish, or delete its package.' );
		}

		$job = Job::create( Plugin::default_options(), false );

		if ( is_wp_error( $job ) ) {
			\WP_CLI::error( $job->get_error_message() );
		}

		$plan = (array) $job->get( 'chain', array() );

		\WP_CLI::log(
			sprintf(
				'Building a %s package: %s',
				isset( $plan['type'] ) ? $plan['type'] : 'full',
				$job->id()
			)
		);

		if ( ! empty( $plan['reason'] ) ) {
			\WP_CLI::log( 'Taking a full backup because ' . $plan['reason'] . '.' );
		}

		$runner = new Runner();
		$last   = '';

		while ( true ) {
			$progress = $runner->tick( $job );

			// One line per step rather than per tick, or a large site scrolls past
			// anything worth reading.
			if ( $progress['label'] !== $last ) {
				\WP_CLI::log( '  ' . $progress['label'] . '…' );
				$last = $progress['label'];
			}

			if ( 'error' === $progress['status'] ) {
				\WP_CLI::error( $progress['message'] );
			}

			if ( 'running' !== $progress['status'] ) {
				break;
			}
		}

		$result = (array) $job->get( 'result', array() );

		\WP_CLI::success(
			sprintf(
				'%s — %s, %s files.%s',
				$job->id(),
				size_format( isset( $result['bytes'] ) ? (int) $result['bytes'] : 0, 1 ),
				number_format_i18n( isset( $result['files'] ) ? (int) $result['files'] : 0 ),
				empty( $result['uploaded'] ) ? '' : ' Uploaded to ' . $result['uploaded'] . '.'
			)
		);
	}

	/**
	 * Lists packages.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json or yaml. Default table.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitecarry list
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function list_( $args, $assoc_args ) {
		$rows = array();

		foreach ( Chain::manifests() as $id => $manifest ) {
			$rows[] = array(
				'id'       => $id,
				'created'  => isset( $manifest['created_at'] ) ? (string) $manifest['created_at'] : '',
				'type'     => isset( $manifest['chain']['type'] ) ? (string) $manifest['chain']['type'] : 'full',
				'files'    => isset( $manifest['files']['count'] ) ? (int) $manifest['files']['count'] : 0,
				'size'     => size_format( isset( $manifest['archive']['bytes'] ) ? (int) $manifest['archive']['bytes'] : 0, 1 ),
				'uploaded' => empty( $manifest['remote']['key'] ) ? 'no' : 'yes',
			);
		}

		if ( ! $rows ) {
			\WP_CLI::log( 'No packages yet.' );

			return;
		}

		\WP_CLI\Utils\format_items(
			isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table',
			$rows,
			array( 'id', 'created', 'type', 'files', 'size', 'uploaded' )
		);
	}

	/**
	 * Checks that packages are intact.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : The package to check. Omit with --all.
	 *
	 * [--all]
	 * : Check every package.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitecarry verify --all
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function verify( $args, $assoc_args ) {
		$ids = ! empty( $assoc_args['all'] ) ? array_keys( Chain::manifests() ) : array_slice( $args, 0, 1 );

		if ( ! $ids ) {
			\WP_CLI::error( 'Give a package id, or --all.' );
		}

		$failed = 0;

		foreach ( $ids as $id ) {
			$result = Verifier::verify( $id );

			foreach ( $result['packages'] as $package => $report ) {
				foreach ( $report['checks'] as $check ) {
					if ( ! $check['ok'] ) {
						\WP_CLI::log(
							sprintf( '  %s: %s %s', $package, $check['label'], '' !== $check['detail'] ? '— ' . $check['detail'] : '' )
						);
					}
				}
			}

			if ( $result['ok'] ) {
				\WP_CLI::log( \WP_CLI::colorize( '%gOK%n  ' ) . $id );
			} else {
				++$failed;
				\WP_CLI::log( \WP_CLI::colorize( '%rBAD%n ' ) . $id . ' — ' . $result['message'] );
			}
		}

		if ( $failed > 0 ) {
			// A non-zero exit is the point: this is meant to run in a script.
			\WP_CLI::error( sprintf( '%d of %d packages did not verify.', $failed, count( $ids ) ) );
		}

		\WP_CLI::success( sprintf( '%d package(s) verified.', count( $ids ) ) );
	}

	/**
	 * Proves a package restores, by importing it into scratch tables.
	 *
	 * Verifying says the archive is intact. This says the database inside it will
	 * actually import — the one thing verifying cannot tell you. The scratch tables
	 * are dropped whether it passes or fails.
	 *
	 * There is no --all: a rehearsal reads every byte and imports the whole
	 * database, and doing that to every package at once is exactly the cost the
	 * design avoids. Exits non-zero on failure, so it works in a monitor.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : The package to rehearse. Defaults to the newest full backup.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitecarry rehearse
	 *     wp sitecarry rehearse 20260906_124919_64130362defccd47
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Flags.
	 */
	public function rehearse( $args, $assoc_args ) {
		$id = isset( $args[0] ) ? (string) $args[0] : Rehearsal::newest_full();

		if ( '' === $id ) {
			\WP_CLI::error( 'No full backup to rehearse. Take one first.' );
		}

		$started = Rehearsal::start( $id );

		if ( is_wp_error( $started ) ) {
			\WP_CLI::error( $started->get_error_message() );
		}

		\WP_CLI::log( 'Rehearsing ' . $id );

		$seen = 0;

		do {
			$progress = Rehearsal::tick( $id );

			if ( is_wp_error( $progress ) ) {
				\WP_CLI::error( $progress->get_error_message() );
			}

			// One line per level as it completes, rather than per tick — a big
			// import is hundreds of ticks and nobody wants to read them.
			for ( $i = $seen; $i < count( $progress['levels'] ); $i++ ) {
				$level = $progress['levels'][ $i ];

				\WP_CLI::log(
					\WP_CLI::colorize( $level['ok'] ? '%gOK%n  ' : '%rBAD%n ' ) . $level['level'] . '  ' . $level['detail']
				);
			}

			$seen = count( $progress['levels'] );
		} while ( empty( $progress['done'] ) );

		$report = Rehearsal::report( $id );

		if ( empty( $report['passed'] ) ) {
			\WP_CLI::error( 'Rehearsal failed. This package should not be relied on.' );
		}

		\WP_CLI::success( 'Restored on a scratch database. This package works.' );
	}

	/**
	 * Deletes a package and its files.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The package to delete.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function delete( $args, $assoc_args ) {
		$id = isset( $args[0] ) ? (string) $args[0] : '';

		if ( ! Paths::is_valid_job_id( $id ) ) {
			\WP_CLI::error( 'Give a valid package id. Run "wp sitecarry list" to see them.' );
		}

		\WP_CLI::confirm( sprintf( 'Delete package %s and its archive?', $id ), $assoc_args );

		Paths::delete_job( $id );

		\WP_CLI::success( 'Deleted ' . $id . '.' );
	}

	/**
	 * Stops a backup that is running, or one that has hung.
	 *
	 * ## OPTIONS
	 *
	 * [<id>]
	 * : The backup to stop. Defaults to whichever one is running.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitecarry stop
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function stop( $args, $assoc_args ) {
		$id = isset( $args[0] ) ? (string) $args[0] : Background::running_job_id();

		if ( ! Paths::is_valid_job_id( $id ) ) {
			\WP_CLI::error( 'Nothing is running. Give a backup id to stop a specific one.' );
		}

		if ( 'stopped' === Job::cancel( $id ) ) {
			\WP_CLI::success( 'Stopped ' . $id . '. The partial package has been removed.' );

			return;
		}

		\WP_CLI::success( 'Asked ' . $id . ' to stop. A request is mid-step and will clear it up shortly.' );
	}

	/**
	 * Shows how this site is protected.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitecarry status
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function status( $args, $assoc_args ) {
		$settings       = Settings::all();
		$manifests      = Chain::manifests();
		$newest         = $manifests ? reset( $manifests ) : array();
		$next           = Schedule::next_run();
		$next_rehearsal = Rehearsal_Schedule::next_run();

		$rows = array(
			array(
				'setting' => 'Last backup',
				'value'   => isset( $newest['created_at'] ) ? (string) $newest['created_at'] : 'never',
			),
			array(
				'setting' => 'Packages',
				'value'   => (string) count( $manifests ),
			),
			array(
				'setting' => 'Schedule',
				'value'   => 'off' === $settings['frequency'] ? 'off' : $settings['frequency'],
			),
			array(
				'setting' => 'Next run',
				'value'   => $next ? gmdate( 'Y-m-d H:i', $next ) . ' UTC' : 'not scheduled',
			),
			array(
				'setting' => 'Rehearsal',
				'value'   => 'weekly' === $settings['rehearse']
					? 'weekly, next ' . ( $next_rehearsal ? gmdate( 'Y-m-d H:i', $next_rehearsal ) . ' UTC' : 'not scheduled' )
					: 'off',
			),
			array(
				'setting' => 'Incremental',
				'value'   => $settings['incremental'] ? 'on, full every ' . $settings['full_every'] : 'off',
			),
			array(
				'setting' => 'Destination',
				'value'   => 's3' === $settings['destination'] ? 's3://' . $settings['s3_bucket'] : 'this server only',
			),
			array(
				'setting' => 'Notifications',
				'value'   => (string) $settings['notify'],
			),
		);

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'setting', 'value' ) );
	}

	/**
	 * Prints the standalone restore installer for a package to STDOUT.
	 *
	 * Redirect it to a file, then upload that file and the package archive to the
	 * server being restored and open it in a browser. A restore replaces the files
	 * WordPress is running from, so it cannot happen inside WordPress — or inside
	 * WP-CLI, which has just loaded them.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : The package to build an installer for.
	 *
	 * ## EXAMPLES
	 *
	 *     wp sitecarry installer 20260101_120000_abc123 > installer.php
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Associative arguments.
	 */
	public function installer( $args, $assoc_args ) {
		$id     = isset( $args[0] ) ? (string) $args[0] : '';
		$source = Installer::build( $id );

		if ( is_wp_error( $source ) ) {
			\WP_CLI::error( $source->get_error_message() );
		}

		// WP_CLI::warning() writes to STDERR, so redirecting STDOUT still gives a
		// working installer file while the operator sees what to type into it.
		\WP_CLI::warning( 'Restore passphrase: ' . Secret::read( $id ) );

		echo $source; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WP-CLI output of a PHP file, not markup.
	}
}
