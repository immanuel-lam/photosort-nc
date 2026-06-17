<?php

declare(strict_types=1);

namespace OCA\PhotoSort\AppInfo;

use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;

class Application extends App implements IBootstrap {
    public const APP_ID = 'photosort';

    public function __construct() {
        parent::__construct(self::APP_ID);
    }

    public function register(IRegistrationContext $context): void {
        // Controllers, services, mappers and the worker command are all
        // autowired from their type-hints — nothing to register explicitly.
    }

    public function boot(IBootContext $context): void {
    }
}
