<?php

declare(strict_types=1);

namespace App\Modules\Core\Contracts;

use RuntimeException;

/** La copia per il titolare non si può preparare adesso: il messaggio è da mostrare allo staff. */
final class OwnerExportFailed extends RuntimeException {}
