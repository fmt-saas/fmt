<?php

use equal\db\DBConnector;
use realestate\tenancy\Tenancy;
use realestate\tenancy\Tenant;

$db = DBConnector::getInstance()->connect();

$db->beginTransaction();
try {
    $db->setRecords(
        Tenancy::getModelTable(),
        null,
        ['model' => Tenancy::class],
        [[['model', '=', 'realestate\property\Tenancy']]]
    );
    $db->setRecords(
        Tenant::getModelTable(),
        null,
        ['model' => Tenant::class],
        [[['model', '=', 'realestate\property\Tenant']]]
    );
    $db->setRecords(
        Tenant::getModelTable(),
        null,
        ['object_class' => Tenant::class],
        [[['object_class', '=', 'realestate\property\Tenant']]]
    );
    $db->commitTransaction();
}
catch(Throwable $error) {
    $db->rollbackTransaction();
    throw $error;
}
