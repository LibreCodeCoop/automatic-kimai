<?php
declare(strict_types=1);

namespace App\AutomaticKimai;

use RuntimeException;

/** The verified state is durable, but persistence of the final unblock is uncertain. */
final class LegacyResumeIndeterminate extends RuntimeException {}
