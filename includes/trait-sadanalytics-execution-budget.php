<?php
/**
 * Shared wall-clock + memory execution-budget guards for long-running
 * Action Scheduler work (fetch batches and post-sync stages).
 *
 * @package Sad_Subscription_Analytics
 * @since   1.1.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Trait SadAnalytics_Execution_Budget
 *
 * @since 1.1.0
 */
trait SadAnalytics_Execution_Budget {

	/** @var float Wall-clock deadline (microtime float) for the current action. */
	protected $deadline = 0.0;

	/** @var int Memory ceiling in bytes for the current action. */
	protected $memory_threshold = 0;

	/**
	 * Safe execution time budget in seconds: 60% of max_execution_time,
	 * clamped to [10, 20]; a 0 (CLI/unlimited) limit assumes 30.
	 *
	 * @since 1.1.0
	 * @return float
	 */
	protected function get_time_budget(): float {
		$max = (int) ini_get( 'max_execution_time' );
		if ( 0 === $max ) {
			$max = 30;
		}
		return max( 10.0, min( 20.0, $max * 0.6 ) );
	}

	/**
	 * Safe memory threshold in bytes — 80% of memory_limit; -1 assumes 256 MB.
	 *
	 * @since 1.1.0
	 * @return int
	 */
	protected function get_memory_threshold(): int {
		$raw = (string) ini_get( 'memory_limit' );
		if ( '-1' === trim( $raw ) ) {
			$limit = 256 * 1024 * 1024;
		} else {
			$limit = (int) wp_convert_hr_to_bytes( $raw );
			if ( $limit <= 0 ) {
				$limit = 256 * 1024 * 1024;
			}
		}
		return (int) ( $limit * 0.80 );
	}

	/**
	 * Start a budget window: set deadline + memory ceiling for this action.
	 *
	 * @since 1.1.0
	 * @return void
	 */
	protected function begin_budget(): void {
		$this->deadline         = microtime( true ) + $this->get_time_budget();
		$this->memory_threshold = $this->get_memory_threshold();
	}

	/**
	 * False once wall-clock time has exceeded the safe window.
	 *
	 * @since 1.1.0
	 * @return bool
	 */
	protected function is_time_safe(): bool {
		return microtime( true ) < $this->deadline;
	}

	/**
	 * False as process memory approaches the configured limit.
	 *
	 * @since 1.1.0
	 * @return bool
	 */
	protected function is_memory_safe(): bool {
		return memory_get_usage( true ) < $this->memory_threshold;
	}
}
