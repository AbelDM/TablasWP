<?php
/**
 * Addon 3: Report Builder.
 *
 * Genera reportes dinámicos en Word (.docx) y Excel (.xlsx) a partir de tablas
 * y plantillas con marcadores ${columna} alojadas de forma segura en wp-content/uploads.
 *
 * @package TablasWP\Addons\ReportBuilder
 */

declare(strict_types=1);

namespace TablasWP\Addons\ReportBuilder;

use RuntimeException;
use TablasWP\Addons\AddonInterface;
use TablasWP\Api\TablesController;
use TablasWP\Tables\RowRepository;
use TablasWP\Tables\ServerSideProcessor;
use TablasWP\Tables\TableRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if (!defined('ABSPATH')) {
    exit;
}

final class ReportBuilderAddon implements AddonInterface
{
    private TableRepository $tables;
    private RowRepository $rows;
    private ServerSideProcessor $processor;

    public function __construct(
        TableRepository $tables,
        RowRepository $rows,
        ServerSideProcessor $processor
    ) {
        $this->tables    = $tables;
        $this->rows      = $rows;
        $this->processor = $processor;
    }

    public function getSlug(): string
    {
        return 'report_builder';
    }

    public function getName(): string
    {
        return __('Report Builder', 'tablaswp');
    }

    public function getDescription(): string
    {
        return __('Exportación dinámica a Word (.docx) y Excel (.xlsx) usando plantillas con variables.', 'tablaswp');
    }

    public function getFeatureFlag(): string
    {
        return 'addon_report_builder';
    }

    public function boot(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(TablesController::NAMESPACE, '/addons/report-builder/(?P<table_id>\d+)/generate', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'generateReport'],
            'permission_callback' => [$this, 'canGenerateReport'],
        ]);
    }

    public function canGenerateReport(): bool
    {
        return is_user_logged_in();
    }

    public function generateReport(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $table_id = (int) $request->get_param('table_id');
        $table    = $this->tables->find($table_id);

        if ($table === null) {
            return new WP_Error('tablaswp_not_found', __('Tabla no encontrada.', 'tablaswp'), ['status' => 404]);
        }

        if (!$this->rows->canUserAccessTable($table)) {
            return new WP_Error('tablaswp_forbidden', __('No tienes permisos para exportar reportes de esta tabla.', 'tablaswp'), ['status' => 403]);
        }

        $params        = $request->get_json_params();
        $format        = sanitize_key((string) ($params['format'] ?? 'xlsx'));
        $template_path = isset($params['template_path']) ? (string) $params['template_path'] : '';
        $filters       = is_array($params['filters'] ?? null) ? $params['filters'] : [];

        $processed = $this->processor->process($table, [
            'page'     => 1,
            'per_page' => 500,
            'filters'  => $filters,
        ]);

        try {
            $file_info = $format === 'docx'
                ? $this->buildDocxReport($table, $processed['data'], $template_path)
                : $this->buildXlsxReport($table, $processed['columns'], $processed['data']);

            return new WP_REST_Response([
                'generated'    => true,
                'format'       => $format,
                'filename'     => $file_info['filename'],
                'download_url' => $file_info['url'],
            ], 200);
        } catch (\Throwable $e) {
            return new WP_Error('tablaswp_report_error', $e->getMessage(), ['status' => 400]);
        }
    }

    /**
     * Genera un archivo Word (.docx) reemplazando marcadores ${columna} en una plantilla
     * mediante PhpWord o ZipArchive nativo sobre word/document.xml.
     *
     * @param array<string, mixed>             $table
     * @param array<int, array<string, mixed>> $rows
     * @return array{filename: string, url: string}
     */
    private function buildDocxReport(array $table, array $rows, string $template_path): array
    {
        $uploads  = wp_upload_dir();
        $out_dir  = trailingslashit((string) $uploads['basedir']) . 'tablaswp-reports/';
        $out_url  = trailingslashit((string) $uploads['baseurl']) . 'tablaswp-reports/';
        wp_mkdir_p($out_dir);

        $filename = sanitize_file_name($table['slug'] . '-report-' . gmdate('Ymd-His') . '.docx');
        $out_file = $out_dir . $filename;
        $first    = $rows[0] ?? [];

        if ($template_path !== '') {
            $safe_tpl = $this->resolveSafeTemplatePath($template_path);

            if (class_exists(\PhpOffice\PhpWord\TemplateProcessor::class)) {
                $processor = new \PhpOffice\PhpWord\TemplateProcessor($safe_tpl);
                foreach ($first as $k => $v) {
                    if (!str_starts_with((string) $k, '_')) {
                        $processor->setValue((string) $k, wp_strip_all_tags((string) $v));
                    }
                }
                $processor->saveAs($out_file);
                return ['filename' => $filename, 'url' => $out_url . $filename];
            }

            if (class_exists(\ZipArchive::class)) {
                copy($safe_tpl, $out_file);
                $zip = new \ZipArchive();
                if ($zip->open($out_file) === true) {
                    $xml = $zip->getFromName('word/document.xml');
                    if (is_string($xml)) {
                        foreach ($first as $k => $v) {
                            if (!str_starts_with((string) $k, '_')) {
                                $xml = str_replace(
                                    '${' . $k . '}',
                                    htmlspecialchars(wp_strip_all_tags((string) $v), ENT_XML1 | ENT_QUOTES, 'UTF-8'),
                                    $xml
                                );
                            }
                        }
                        $zip->addFromString('word/document.xml', $xml);
                    }
                    $zip->close();
                }
                return ['filename' => $filename, 'url' => $out_url . $filename];
            }
        }

        throw new RuntimeException(__('Proporciona una plantilla .docx dentro de wp-content/uploads (o instala phpoffice/phpword).', 'tablaswp'));
    }

    /**
     * Genera un archivo Excel (.xlsx) mediante PhpSpreadsheet o SpreadsheetML compatible.
     *
     * @param array<string, mixed>             $table
     * @param array<int, array<string, mixed>> $columns
     * @param array<int, array<string, mixed>> $rows
     * @return array{filename: string, url: string}
     */
    private function buildXlsxReport(array $table, array $columns, array $rows): array
    {
        $uploads = wp_upload_dir();
        $out_dir = trailingslashit((string) $uploads['basedir']) . 'tablaswp-reports/';
        $out_url = trailingslashit((string) $uploads['baseurl']) . 'tablaswp-reports/';
        wp_mkdir_p($out_dir);

        if (class_exists(\PhpOffice\PhpSpreadsheet\Spreadsheet::class)) {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet       = $spreadsheet->getActiveSheet();

            $col_idx = 1;
            foreach ($columns as $col) {
                $sheet->setCellValue([$col_idx++, 1], (string) ($col['display_header'] ?? $col['orig_header']));
            }

            $row_idx = 2;
            foreach ($rows as $row) {
                $col_idx = 1;
                foreach ($columns as $col) {
                    $key = (string) $col['orig_header'];
                    $sheet->setCellValue([$col_idx++, $row_idx], wp_strip_all_tags((string) ($row[$key] ?? '')));
                }
                $row_idx++;
            }

            $filename = sanitize_file_name($table['slug'] . '-report-' . gmdate('Ymd-His') . '.xlsx');
            $writer   = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save($out_dir . $filename);

            return ['filename' => $filename, 'url' => $out_url . $filename];
        }

        // Fallback ligero SpreadsheetML compatible con Microsoft Excel.
        $filename = sanitize_file_name($table['slug'] . '-report-' . gmdate('Ymd-His') . '.xls');
        $xml      = '<?xml version="1.0" encoding="UTF-8"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Reporte" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Table>';
        $xml     .= '<Row>';
        foreach ($columns as $col) {
            $label = htmlspecialchars((string) ($col['display_header'] ?? $col['orig_header']), ENT_XML1, 'UTF-8');
            $xml  .= "<Cell><Data ss:Type=\"String\">{$label}</Data></Cell>";
        }
        $xml .= '</Row>';

        foreach ($rows as $row) {
            $xml .= '<Row>';
            foreach ($columns as $col) {
                $val  = htmlspecialchars(wp_strip_all_tags((string) ($row[$col['orig_header']] ?? '')), ENT_XML1, 'UTF-8');
                $xml .= "<Cell><Data ss:Type=\"String\">{$val}</Data></Cell>";
            }
            $xml .= '</Row>';
        }
        $xml .= '</Table></Worksheet></Workbook>';

        file_put_contents($out_dir . $filename, $xml);
        return ['filename' => $filename, 'url' => $out_url . $filename];
    }

    private function resolveSafeTemplatePath(string $path): string
    {
        $uploads  = wp_upload_dir();
        $base_dir = realpath((string) ($uploads['basedir'] ?? ''));
        $resolved = realpath($path);

        if ($base_dir === false || $resolved === false || !str_starts_with($resolved, $base_dir)) {
            throw new RuntimeException(__('Acceso denegado: la plantilla debe estar dentro de wp-content/uploads.', 'tablaswp'));
        }

        return $resolved;
    }
}
