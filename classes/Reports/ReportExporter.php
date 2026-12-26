<?php

class ReportExporter {
    private array $manifest;

    public function __construct(array $manifest) {
        $this->manifest = $manifest;
    }

    public function toPdf(ReportResult $report, string $filename = null): void {
        $typeStr = $report->meta['type'] ?? 'relatorio';
        $filename = $filename ?? "relatorio_{$typeStr}_" . date('Y-m-d_H-i-s') . ".pdf";

        // Se mPDF estiver instalado no ambiente PHP, gera o PDF binário
        if (class_exists('\\Mpdf\\Mpdf')) {
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="' . $filename . '"');
            try {
                $mpdf = new \Mpdf\Mpdf([
                    'tempDir' => sys_get_temp_dir(),
                    'margin_left' => 10,
                    'margin_right' => 10,
                    'margin_top' => 15,
                    'margin_bottom' => 15
                ]);
                $mpdf->WriteHTML($this->buildHtml($report, false));
                $mpdf->Output($filename, \Mpdf\Output\Destination::INLINE);
                exit;
            } catch (Exception $e) {
                // Se der erro no mPDF, cai no fallback seguro de impressão
            }
        }

        // Fallback de alta fidelidade: relatorio HTML limpo pronto para "Salvar como PDF" / Imprimir no navegador
        header('Content-Type: text/html; charset=UTF-8');
        echo $this->buildHtml($report, true);
        exit;
    }

    public function toXlsx(ReportResult $report, string $filename = null): void {
        $typeStr = $report->meta['type'] ?? 'relatorio';
        $filename = $filename ?? "relatorio_{$typeStr}_" . date('Y-m-d_H-i-s') . ".xlsx";

        if (class_exists('\\PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Dados');

            // Cabeçalhos
            $colIndex = 1;
            foreach ($report->table['columns'] as $col) {
                $sheet->setCellValueByColumnAndRow($colIndex, 1, ucwords(str_replace('_', ' ', $col)));
                $colIndex++;
            }

            // Linhas
            $rowIndex = 2;
            foreach ($report->table['rows'] as $row) {
                $colIndex = 1;
                foreach ($report->table['columns'] as $col) {
                    $val = $row[$col] ?? '';
                    if (is_numeric($val) && (strpos($col, 'valor') !== false || strpos($col, 'mrr') !== false)) {
                        $sheet->setCellValueByColumnAndRow($colIndex, $rowIndex, (float)$val);
                    } else {
                        $sheet->setCellValueByColumnAndRow($colIndex, $rowIndex, $val);
                    }
                    $colIndex++;
                }
                $rowIndex++;
            }

            // Aba de KPIs
            $summary = $spreadsheet->createSheet();
            $summary->setTitle('KPIs');
            $summary->setCellValue('A1', 'Indicador');
            $summary->setCellValue('B1', 'Valor');
            $r = 2;
            foreach ($report->kpis as $kpi) {
                $summary->setCellValue("A{$r}", $kpi['label']);
                $summary->setCellValue("B{$r}", $kpi['value']);
                $r++;
            }

            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            $writer->save('php://output');
        } else {
            // Fallback CSV com BOM UTF-8 (abre perfeitamente no Excel)
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="' . str_replace('.xlsx', '.csv', $filename) . '"');
            $out = fopen('php://output', 'w');
            fprintf($out, chr(0xEF) . chr(0xBB) . chr(0xBF));
            
            $headers = array_map(function($c) { return ucwords(str_replace('_', ' ', $c)); }, $report->table['columns']);
            fputcsv($out, $headers);
            
            foreach ($report->table['rows'] as $row) {
                $line = [];
                foreach ($report->table['columns'] as $col) {
                    $line[] = $row[$col] ?? '';
                }
                fputcsv($out, $line);
            }
            fclose($out);
        }
        exit;
    }

    private function buildHtml(ReportResult $report, bool $autoPrint = false): string {
        $type = strtoupper($report->meta['type'] ?? 'RELATÓRIO');
        $title = "Relatório de " . ucfirst(strtolower($type));
        $periodoStart = !empty($report->meta['period']['start']) ? date('d/m/Y', strtotime($report->meta['period']['start'])) : '-';
        $periodoEnd = !empty($report->meta['period']['end']) ? date('d/m/Y', strtotime($report->meta['period']['end'])) : '-';
        $periodo = "{$periodoStart} até {$periodoEnd}";
        $dataGeracao = date('d/m/Y H:i:s');

        ob_start();
        ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $title; ?> - 3 Pixel Designer</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif; color: #1e293b; background: #f8fafc; margin: 0; padding: 20px; font-size: 13px; }
        .container { max-width: 1000px; margin: 0 auto; background: #ffffff; border-radius: 12px; padding: 30px; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); }
        .header { display: flex; justify-content: space-between; items-center; border-bottom: 2px solid #e2e8f0; padding-bottom: 20px; margin-bottom: 24px; }
        .brand { font-size: 22px; font-weight: 800; color: #0f172a; letter-spacing: -0.5px; }
        .brand span { color: #2563eb; }
        .report-info { text-align: right; }
        .report-title { font-size: 18px; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
        .meta-tag { font-size: 11px; color: #64748b; font-weight: 500; }
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 28px; }
        .kpi-card { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 14px 16px; }
        .kpi-label { font-size: 10px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 6px; }
        .kpi-value { font-size: 20px; font-weight: 800; color: #0f172a; }
        .table-wrapper { overflow-x: auto; margin-top: 10px; border-radius: 8px; border: 1px solid #e2e8f0; }
        table { width: 100%; border-collapse: collapse; text-align: left; font-size: 12px; }
        th { background: #0f172a; color: #ffffff; font-weight: 700; text-transform: uppercase; font-size: 10px; letter-spacing: 0.5px; padding: 12px 14px; }
        td { padding: 10px 14px; border-bottom: 1px solid #f1f5f9; color: #334155; }
        tr:nth-child(even) { background: #f8fafc; }
        tr:last-child td { border-bottom: none; }
        .badge { display: inline-block; padding: 3px 8px; border-radius: 6px; font-size: 10px; font-weight: 700; text-transform: uppercase; }
        .badge-success { background: #dcfce7; color: #166534; }
        .badge-warning { background: #fef3c7; color: #92400e; }
        .badge-danger { background: #fee2e2; color: #991b1b; }
        .badge-info { background: #e0f2fe; color: #075985; }
        .no-print { display: flex; gap: 12px; justify-content: flex-end; margin-bottom: 20px; }
        .btn { background: #2563eb; color: #fff; border: none; padding: 8px 16px; border-radius: 8px; font-weight: 600; cursor: pointer; font-size: 12px; text-decoration: none; display: inline-flex; items-center; gap: 6px; }
        .btn:hover { background: #1d4ed8; }
        .btn-secondary { background: #64748b; }
        .btn-secondary:hover { background: #475569; }
        @media print {
            body { background: #fff; padding: 0; }
            .container { box-shadow: none; padding: 0; max-width: 100%; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
    <div class="no-print container" style="box-shadow:none; padding: 10px 0; margin-bottom: 0;">
        <button onclick="window.print()" class="btn">🖨️ Imprimir / Salvar como PDF</button>
        <button onclick="window.close()" class="btn btn-secondary">✖ Fechar</button>
    </div>

    <div class="container">
        <div class="header">
            <div>
                <div class="brand">3 PIXEL <span>DESIGNER</span></div>
                <div class="meta-tag" style="margin-top: 4px;">Painel CRM • Relatório Oficial</div>
            </div>
            <div class="report-info">
                <div class="report-title"><?= htmlspecialchars($title); ?></div>
                <div class="meta-tag">Período: <strong><?= htmlspecialchars($periodo); ?></strong></div>
                <div class="meta-tag">Gerado em: <?= htmlspecialchars($dataGeracao); ?></div>
            </div>
        </div>

        <?php if (!empty($report->kpis)): ?>
        <div class="kpi-grid">
            <?php foreach ($report->kpis as $kpi): 
                $valStr = is_numeric($kpi['value']) ? number_format((float)$kpi['value'], 2, ',', '.') : $kpi['value'];
                if (($kpi['format'] ?? '') === 'currency' || ($kpi['unit'] ?? '') === 'BRL') {
                    $valStr = 'R$ ' . $valStr;
                } elseif (($kpi['format'] ?? '') === 'percent' || ($kpi['unit'] ?? '') === '%') {
                    $valStr .= '%';
                }
            ?>
                <div class="kpi-card">
                    <div class="kpi-label"><?= htmlspecialchars($kpi['label']); ?></div>
                    <div class="kpi-value"><?= htmlspecialchars($valStr); ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="table-wrapper">
            <table>
                <thead>
                    <tr>
                        <?php foreach ($report->table['columns'] as $col): ?>
                            <th><?= htmlspecialchars(ucwords(str_replace('_', ' ', $col))); ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($report->table['rows'])): ?>
                    <tr>
                        <td colspan="<?= count($report->table['columns']); ?>" style="text-align:center; color:#94a3b8; padding:24px;">
                            Nenhum registro encontrado para o período selecionado.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($report->table['rows'] as $row): ?>
                        <tr>
                            <?php foreach ($report->table['columns'] as $col): 
                                $val = $row[$col] ?? '-';
                                $displayVal = htmlspecialchars((string)$val);
                                
                                // Formatar campos conhecidos
                                if (in_array($col, ['valor', 'total_amount', 'amount', 'net_value', 'paid_value', 'mrr', 'arpu']) && is_numeric($val)) {
                                    $displayVal = 'R$ ' . number_format((float)$val, 2, ',', '.');
                                } elseif (in_array($col, ['status', 'prioridade', 'tipo'])) {
                                    $s = strtolower((string)$val);
                                    $badgeClass = 'badge-info';
                                    if (in_array($s, ['pago', 'paid', 'received', 'concluido', 'concluida', 'ativo', 'ativa', 'resolvido', 'no_prazo'])) {
                                        $badgeClass = 'badge-success';
                                    } elseif (in_array($s, ['pendente', 'pending', 'em_andamento', 'aberto', 'em_atendimento'])) {
                                        $badgeClass = 'badge-warning';
                                    } elseif (in_array($s, ['atrasado', 'overdue', 'cancelado', 'cancelada', 'estourado', 'inativo'])) {
                                        $badgeClass = 'badge-danger';
                                    }
                                    $displayVal = "<span class=\"badge {$badgeClass}\">" . htmlspecialchars(ucfirst($s)) . "</span>";
                                }
                            ?>
                                <td><?= $displayVal; ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if ($autoPrint): ?>
    <script>
        window.onload = function() {
            setTimeout(function() {
                window.print();
            }, 600);
        };
    </script>
    <?php endif; ?>
</body>
</html>
        <?php
        return ob_get_clean();
    }
}
