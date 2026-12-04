<?php

$config = dirname(__DIR__) . '/config';
(new waModel())->createSchema(require $config . '/db.php');
require $config . '/install.php';
