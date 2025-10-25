<?php
require_once '../vendor/autoload.php';

class PDFExporter {
    /**
     * Export data to PDF with customizable options
     * 
     * @param array $data The data to export (array of associative arrays)
     * @param array $columns Column configuration [ 'field_name' => 'Column Title' ]
     * @param string $title Report title
     * @param string $filename Output filename
     * @param string $orientation Page orientation (portrait or landscape)
     * @param string $paperSize Paper size (A4, Letter, etc.)
     */
    public static function exportToPDF(
        array $data,
        array $columns,
        string $title = 'Report',
        string $filename = 'export.pdf',
        string $orientation = 'portrait',
        string $paperSize = 'A4'
    ) {
        $dompdf = new Dompdf\Dompdf();
        
        // Generate HTML
        $html = self::generateHtml($data, $columns, $title);
        
        $dompdf->loadHtml($html);
        $dompdf->setPaper($paperSize, $orientation);
        $dompdf->render();

        // Clear any existing output buffers
        while (ob_get_level()) {
            ob_end_clean();
        }

        // Output the PDF
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . $filename . '"');
        echo $dompdf->output();
        exit;
    }
    
    /**
     * Generate HTML table from data
     */
    protected static function generateHtml(array $data, array $columns, string $title): string {
        ob_start();
        ?>
        <style>
            .report-title {
                text-align: center;
                margin-bottom: 20px;
            }
            .report-table {
                width: 100%;
                border-collapse: collapse;
                font-size: 12px;
            }
            .report-table th {
                background-color: #f2f2f2;
                text-align: left;
                padding: 8px;
                border: 1px solid #ddd;
            }
            .report-table td {
                padding: 8px;
                border: 1px solid #ddd;
            }
            .report-footer {
                margin-top: 20px;
                text-align: right;
                font-size: 10px;
            }
        </style>
        
        <h1 class="report-title"><?= htmlspecialchars($title) ?></h1>
        <table class="report-table">
            <thead>
                <tr>
                    <?php foreach ($columns as $columnTitle): ?>
                        <th><?= htmlspecialchars($columnTitle) ?></th>
                    <?php endforeach; ?>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($data as $row): ?>
                    <tr>
                        <?php foreach (array_keys($columns) as $field): ?>
                            <td><?= isset($row[$field]) ? htmlspecialchars($row[$field]) : '' ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <div class="report-footer">
            Generated on <?= date('Y-m-d H:i:s') ?>
        </div>
        <?php
        return ob_get_clean();
    }
}