<?php
/**
 * Contract every backup step implements.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Steps;

use Dotance\Sitecarry\Budget;
use Dotance\Sitecarry\Job;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A step does as much work as the budget allows, persists nothing itself, and
 * reports whether it is finished. The runner owns saving and advancing.
 */
interface Step_Interface {

	/**
	 * @param Job    $job    Job being run; mutate its state freely.
	 * @param Budget $budget Stop as soon as this expires.
	 * @return bool True when this step has nothing left to do.
	 * @throws \RuntimeException When the job cannot continue.
	 */
	public function run( Job $job, Budget $budget );

	/**
	 * @return string Human-readable progress label.
	 */
	public function label();

	/**
	 * @param Job $job Job being run.
	 * @return int Completion of this step, 0-100.
	 */
	public function percent( Job $job );
}
