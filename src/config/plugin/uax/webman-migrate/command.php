<?php

use Uax\WebmanMigrate\Command\MakeMigrationCommand;
use Uax\WebmanMigrate\Command\MigrateCommand;
use Uax\WebmanMigrate\Command\MigratePublishCommand;
use Uax\WebmanMigrate\Command\MigrateRollbackCommand;
use Uax\WebmanMigrate\Command\MigrateStatusCommand;

return [
    MakeMigrationCommand::class,
    MigrateCommand::class,
    MigrateRollbackCommand::class,
    MigrateStatusCommand::class,
    MigratePublishCommand::class,
];
