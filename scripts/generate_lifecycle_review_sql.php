<?php
require_once __DIR__.'/../src/runtime_gate.php';
growthGateCliAdmission(dirname(__DIR__));
require dirname(__DIR__).'/src/entry/generate_lifecycle_review_sql.php';
