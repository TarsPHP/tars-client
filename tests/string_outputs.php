<?php
// Run with the phptars extension loaded.
require_once __DIR__.'/../src/Consts.php';
require_once __DIR__.'/../src/Code.php';
require_once __DIR__.'/../src/TUPAPIWrapper.php';

use Tars\client\Consts;
use Tars\client\TUPAPIWrapper;

foreach (['', '-42', '0', '中文'] as $value) {
    $buffer = TUPAPIWrapper::putString('out', 5, $value, Consts::TARSVERSION);
    $actual = TUPAPIWrapper::getString('out', 5, $buffer, Consts::TARSVERSION);
    if ($actual !== $value) {
        throw new RuntimeException('Bad string output: '.var_export($actual, true));
    }
}
echo "PHP_STRING_OUTPUTS_OK\n";
