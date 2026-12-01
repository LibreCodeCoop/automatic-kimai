<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use RuntimeException;

/** A lock was not acquired; the protected callback has not executed. */
final class MonitoringJobBusy extends RuntimeException {}
