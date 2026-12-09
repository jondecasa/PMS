<?php

// Convierte los fallos de un informe JUnit de PHPUnit en anotaciones de GitHub
// Actions (::error), para verlos en el resumen de la ejecución sin abrir el log.
// Uso: php scripts/junit-annotations.php junit.xml

$file = $argv[1] ?? '';
if (! is_file($file)) {
    exit(0);
}

$xml = simplexml_load_file($file);
$shown = 0;
foreach ($xml->xpath('//testcase[failure or error]') as $case) {
    $problem = $case->failure ?? $case->error;
    $text = trim((string) $problem);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
    $where = '';
    foreach ($lines as $l) {
        if (preg_match('~(app|tests)/[^\s:]+\.php:\d+~', $l, $m)) {
            $where = $m[0];
            break;
        }
    }
    $message = implode(' | ', array_slice($lines, 0, 4)).($where ? ' @ '.$where : '');
    $message = str_replace(['%', "\r", "\n"], ['%25', '%0D', '%0A'], mb_substr($message, 0, 900));
    echo '::error title='.str_replace([',', ':'], ' ', (string) $case['class'].'::'.$case['name']).'::'.$message.PHP_EOL;
    if (++$shown >= 10) {
        break;
    }
}
