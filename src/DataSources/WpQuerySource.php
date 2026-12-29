<?php
/**
 * Conector WordPress Query / Custom Post Types y Catálogo de WooCommerce.
 *
 * Soporta cualquier CPT, campos personalizados (post_meta) y productos de WooCommerce
 * con precio, SKU, stock, miniatura y botón "Añadir al carrito".
 *
 * @package TablasWP\DataSources
 */

declare(strict_types=1);

namespace TablasWP\DataSources;

use RuntimeException;

if (!defined('ABSPATH')) {
    exit;
}

final class WpQuerySource extends AbstractDataSource
{
    public function getType(): string
    {
        return 'wp_query';
    }

    public function testConnection(array $config): array
    {
        try {
            $result = $this->fetch($config, ['limit' => 5]);
            return [
                'ok'      => true,
                'message' => sprintf(
                    __('Consulta WP/WooCommerce válida (%d registros encontrados).', 'tablaswp'),
                    $result['total']
                ),
            ];
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'message' => $e->getMessage(),
            ];
        }
    }

    public function fetch(array $config, array $context = []): array
    {
        $is_woo    = !empty($config['woocommerce']) || (($context['table']['table_type'] ?? '') === 'woocommerce');
        $post_type = $is_woo ? 'product' : sanitize_key((string) ($config['post_type'] ?? 'post'));

        if ($is_woo && !function_exists('wc_get_product')) {
            throw new RuntimeException(__('WooCommerce no está activo en este sitio WordPress.', 'tablaswp'));
        }

        $per_page = isset($context['limit']) && (int) $context['limit'] > 0
            ? min(500, (int) $context['limit'])
            : min(500, max(1, (int) ($config['posts_per_page'] ?? 100)));

        $query_args = [
            'post_type'      => $post_type,
            'post_status'    => sanitize_key((string) ($config['post_status'] ?? 'publish')),
            'posts_per_page' => $per_page,
            'paged'          => max(1, (int) ($context['page'] ?? 1)),
            'orderby'        => sanitize_key((string) ($config['orderby'] ?? 'date')),
            'order'          => strtoupper((string) ($config['order'] ?? 'DESC')) === 'ASC' ? 'ASC' : 'DESC',
            'no_found_rows'  => false,
        ];

        if (!empty($context['search'])) {
            $query_args['s'] = sanitize_text_field((string) $context['search']);
        }

        if (!empty($config['taxonomy']) && !empty($config['terms']) && is_array($config['terms'])) {
            $query_args['tax_query'] = [
                [
                    'taxonomy' => sanitize_key((string) $config['taxonomy']),
                    'field'    => 'slug',
                    'terms'    => array_map('sanitize_title', $config['terms']),
                ],
            ];
        }

        $wp_query  = new \WP_Query($query_args);
        $meta_keys = is_array($config['meta_keys'] ?? null)
            ? array_map('sanitize_key', $config['meta_keys'])
            : [];

        $rows = [];
        foreach ($wp_query->posts as $post) {
            if (!$post instanceof \WP_Post) {
                continue;
            }

            if ($is_woo) {
                $rows[] = $this->mapWooProductRow($post, $meta_keys);
            } else {
                $rows[] = $this->mapPostRow($post, $meta_keys);
            }
        }

        return [
            'columns' => $this->inferColumns($rows),
            'rows'    => $rows,
            'total'   => (int) $wp_query->found_posts,
        ];
    }

    /**
     * @param string[] $meta_keys
     * @return array<string, mixed>
     */
    private function mapPostRow(\WP_Post $post, array $meta_keys): array
    {
        $row = [
            'id'         => $post->ID,
            'titulo'     => get_the_title($post),
            'enlace'     => get_permalink($post) ?: '',
            'fecha'      => get_the_date('Y-m-d', $post),
            'autor'      => get_the_author_meta('display_name', (int) $post->post_author),
            'estado'     => $post->post_status,
            'imagen'     => get_the_post_thumbnail_url($post, 'thumbnail') ?: '',
            'extracto'   => wp_strip_all_tags(get_the_excerpt($post)),
        ];

        foreach ($meta_keys as $key) {
            $val               = get_post_meta($post->ID, $key, true);
            $row['meta_' . $key] = is_scalar($val) ? (string) $val : (string) wp_json_encode($val);
        }

        return $row;
    }

    /**
     * Mapea un producto de WooCommerce incluyendo botón seguro "Añadir al carrito".
     *
     * @param string[] $meta_keys
     * @return array<string, mixed>
     */
    private function mapWooProductRow(\WP_Post $post, array $meta_keys): array
    {
        $product = wc_get_product($post->ID);
        if (!$product) {
            return $this->mapPostRow($post, $meta_keys);
        }

        $add_to_cart_url = $product->add_to_cart_url();
        $btn_label       = __('Añadir al carrito', 'tablaswp');
        $add_to_cart_btn = sprintf(
            '<a href="%s" data-product_id="%d" data-quantity="1" class="button add_to_cart_button ajax_add_to_cart twp-woo-atc">%s</a>',
            esc_url($add_to_cart_url),
            $product->get_id(),
            esc_html($btn_label)
        );

        $row = [
            'id'               => $product->get_id(),
            'imagen'           => get_the_post_thumbnail_url($post, 'woocommerce_thumbnail') ?: '',
            'producto'         => $product->get_name(),
            'sku'              => $product->get_sku(),
            'precio'           => (float) $product->get_price(),
            'stock'            => $product->is_in_stock() ? __('En stock', 'tablaswp') : __('Agotado', 'tablaswp'),
            'enlace'           => get_permalink($post) ?: '',
            'anadir_al_carrito' => $add_to_cart_btn,
        ];

        foreach ($meta_keys as $key) {
            $val                 = get_post_meta($post->ID, $key, true);
            $row['meta_' . $key] = is_scalar($val) ? (string) $val : (string) wp_json_encode($val);
        }

        return $row;
    }
}
