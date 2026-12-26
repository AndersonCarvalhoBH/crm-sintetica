<?php
header('Content-Type: text/plain; charset=utf-8');

$dir = __DIR__ . '/uploads/invoices';
$files = glob($dir . '/*.pdf');

if (empty($files)) {
    echo "Nenhum arquivo PDF encontrado.\n";
    exit;
}

usort($files, function($a, $b) {
    return filemtime($b) - filemtime($a);
});

foreach ($files as $pdfPath) {
    echo "==================================================\n";
    echo "ARQUIVO: " . basename($pdfPath) . " (" . filesize($pdfPath) . " bytes)\n";
    $content = file_get_contents($pdfPath);
    preg_match_all('/stream[\r\n]+(.*?)[\r\n]+endstream/s', $content, $matches);
    echo "Encontrados " . count($matches[1]) . " streams.\n";

    $hasText = false;
    foreach ($matches[1] as $idx => $stream) {
        $decompressed = @gzuncompress($stream);
        if (!$decompressed) {
            $decompressed = @gzinflate($stream);
        }
        if ($decompressed) {
            if (strpos($decompressed, 'NFS-e') !== false || strpos($decompressed, 'Chave') !== false || strpos($decompressed, '3106') !== false || strpos($decompressed, 'BT') !== false) {
                echo "Stream #$idx contém comandos de texto/PDF!\n";
                echo mb_substr($decompressed, 0, 1000) . "\n\n";
                $hasText = true;
            }
        }
    }

    if (!$hasText) {
        echo "ESTE ARQUIVO É UMA IMAGEM SCANEADA / SEM STREAM DE TEXTO LEGÍVEL VETORIAL!\n\n";
    }
}
