<?php

namespace App\Catalog;

use RuntimeException;

/** An outside source could not be fetched; the message is shown on the Sources screen. */
class FetchFailed extends RuntimeException {}
