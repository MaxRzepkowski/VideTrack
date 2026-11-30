<?php

namespace App\Support\Database;

use RuntimeException;

/** A backup that could not be made whole: the copy is not sound, or it could not be written or read back. */
final class BackupFailed extends RuntimeException {}
