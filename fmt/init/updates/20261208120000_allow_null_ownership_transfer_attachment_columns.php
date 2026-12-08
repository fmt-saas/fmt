<?php

use equal\db\DBConnector;

if(constant('DB_DBMS') !== 'MYSQL') {
    return;
}

$db = DBConnector::getInstance()->connect();

$db->sendQuery(<<<'SQL'
ALTER TABLE `realestate_property_ownershiptransferattachment`
CHANGE `ownership_transfer_id` `ownership_transfer_id` INT(11) NULL,
CHANGE `document_id` `document_id` INT(11) NULL
SQL);
