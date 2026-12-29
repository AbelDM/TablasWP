<?php
/**
 * Plantilla frontend sobrescribible de TablasWP.
 *
 * Los temas pueden sobrescribirla copiándola a: wp-content/themes/<tema>/tablaswp/table-frontend.php
 *
 * @var array<string, mixed> $table
 * @var array<string, mixed> $client_config
 * @var string               $skin
 * @var string               $custom_css
 *
 * @package TablasWP
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

$wrapper_id  = 'tablaswp-wrapper-' . (int) $table['id'];
$config_json = wp_json_encode($client_config);
?>
<div
    id="<?php echo esc_attr($wrapper_id); ?>"
    class="tablaswp-mount twp-container twp-skin-<?php echo esc_attr($skin); ?>"
    data-table-id="<?php echo esc_attr((string) (int) $table['id']); ?>"
    data-config="<?php echo esc_attr($config_json !== false ? $config_json : '{}'); ?>"
>
    <?php if ($custom_css !== '') : ?>
        <style id="<?php echo esc_attr($wrapper_id . '-custom-css'); ?>">
            <?php echo $custom_css; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Stripped with wp_strip_all_tags() in ShortcodeRenderer. ?>
        </style>
    <?php endif; ?>

    <noscript>
        <div class="twp-alert twp-alert-warning">
            <?php esc_html_e('Activa JavaScript en tu navegador para interactuar con esta tabla de TablasWP.', 'tablaswp'); ?>
        </div>
    </noscript>
</div>
