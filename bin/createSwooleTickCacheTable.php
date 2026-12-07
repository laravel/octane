<?php

use Laravel\Octane\Tables\TableFactory;
use Swoole\Table;

require_once __DIR__.'/../src/Tables/TableFactory.php';

if (empty($serverState['octaneConfig']['cache']) && ($serverState['octaneConfig']['tick'] ?? true)) {
    $table = TableFactory::make(1000);

    $table->column('value', Table::TYPE_STRING, 32);
    $table->column('expiration', Table::TYPE_INT);

    $table->create();

    return $table;
}

return null;
