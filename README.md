# TablasWP

**TablasWP** (`tablaswp`) es un plugin empresarial de WordPress para tablas dinámicas de gran escala, procesamiento Server-Side, gráficos interactivos multi-motor, asistente de inteligencia artificial (**TablasWP AI**), endpoint **MCP (Model Context Protocol)** y un ecosistema modular de Addons activables/desactivables.

- **Autor:** Abel Daza
- **Soporte Técnico / WhatsApp:** [+51 994447715](https://wa.me/51994447715)
- **Requisitos:** PHP 8.2+ · WordPress 6.4+ · MySQL 5.7+ / MariaDB 10.3+
- **Actualizaciones Automáticas:** [`AbelDM/wp-plugins-updates/tablaswp/info.json`](https://raw.githubusercontent.com/AbelDM/wp-plugins-updates/main/tablaswp/info.json)

---

## Características Principales

### 1. Seguridad Empresarial y Protección Anti-Copia / Anti-Nulled
- **Bóveda de Credenciales Cifradas (`AES-256-CBC + HMAC-SHA256`):** Toda credencial externa (Google Sheets Service Account, Airtable API, Gemini/OpenAI API, Supabase License Key, perfiles de bases de datos externas y token MCP) se cifra en `wp_options` usando derivación HKDF-SHA256 sobre `AUTH_KEY` y `SECURE_AUTH_KEY` de WordPress. Cero credenciales ni datos semilla hardcodeados.
- **Licencias Vinculadas por Dominio (`LicenseManager`):** Vinculación estricta con `home_url()` mediante `HMAC-SHA256`, detección de clonación (`domain_mismatch`), sesión local firmada con periodo de gracia de 48h y revalidación silenciosa periódica vía WP-Cron.
- **Feature Flags y Proxy Remoto Firmado:** Control granular de módulos Premium y Addons + cabeceras autenticadas (`X-TWP-License`, `X-TWP-Domain`, `X-TWP-Signature`) para endpoints remotos de IA/plantillas.
- **Blindaje WordPress:** `ABSPATH` guard en todos los archivos PHP, Nonces, capacidades RBAC granulares (`tablaswp_create_tables`, `tablaswp_edit_tables`, `tablaswp_edit_rows`, `tablaswp_manage_charts`, `tablaswp_use_ai`, `tablaswp_manage_addons`), sanitización/escape estricto y `$wpdb->prepare()`.

### 2. Motor de Fuentes de Datos
- **Tablas Simples:** Editor visual tipo hoja de cálculo respaldado por `wp_tablaswp_rows`.
- **Archivos y Feeds:** CSV (delimitador configurable), Excel (`.xlsx` / `.xls`), JSON (`root_path`), XML (anti-XXE `LIBXML_NONET`) y Serialized PHP Arrays (`allowed_classes => false`).
- **Google Sheets API:** Hojas públicas (CSV) y privadas (Google Sheets API v4 con firma JWT RS256 nativa).
- **SQL / MySQL y Bases de Datos Externas:** Consultas `SELECT` de solo lectura con constructor visual parametrizado y conector PDO para MySQL, PostgreSQL y MS SQL Server.
- **WordPress Query / CPTs y WooCommerce:** Consultas dinámicas de posts/CPTs, metadatos y catálogo de WooCommerce con botón **«Añadir al carrito»** (`ajax_add_to_cart`).

### 3. Rendimiento, UI React, 7 Skins y Fórmulas
- **Server-Side Processing (`POST /tablaswp/v1/tables/{id}/query`):** Paginación, ordenamiento, búsqueda global y filtros por columna para grandes volúmenes de datos, más caché inteligente (Object Cache + Transients + WP-Cron + Webhooks firmados).
- **Edición Inline y Modal + RBAC por Usuario:** Control por roles permitidos (`allowed_roles`) y modo "ver/editar solo filas propias" (`user_only_rows` / `owner_user_id`).
- **Fórmulas y Formato Condicional:** Evaluador aritmético Shunting-Yard/RPN seguro (sin `eval()`), totales agregados (`SUM`, `AVG`, `MIN`, `MAX`) y reglas condicionales por celda/fila.
- **7 Skins Predefinidos:** `material`, `light`, `dark`, `minimal`, `prism`, `aurora` y `editorial`, diseño responsivo con filas expandibles y **TableTools** (Copiar, CSV, Excel, Imprimir / PDF).

### 4. Motor Modular de Gráficos (`[tablaswp_chart]`)
- Adaptadores desacoplados para **Chart.js**, **Google Charts**, **Highcharts** y **ApexCharts**.
- Agrupación de datos (`SUM`, `AVG`, `COUNT`, `MIN`, `MAX`) y actualización en vivo al filtrar la tabla padre (`tablaswp:filtered`).

### 5. TablasWP AI y Endpoint MCP
- **TablasWP AI:** Panel lateral React para generar borradores de tablas, consultas SQL `SELECT` y sugerencias de gráficos con **vista previa de borrador antes de guardar** (compatible con Google Gemini y OpenAI).
- **Endpoint MCP (`POST /tablaswp/v1/mcp`):** Servidor JSON-RPC 2.0 activable/desactivable desde ajustes y autenticado mediante Bearer Token cifrado para asistentes de IA externos.

### 6. Ecosistema Modular de Addons (`src/Addons/`)
- **Master-Detail Tables:** Vistas de detalle en popup modal, página o CPT (`[tablaswp_detail]`).
- **Powerful Filters:** Filtros en cascada, rangos dinámicos y ocultamiento previo de la tabla.
- **Report Builder:** Exportación a Word (`.docx`) y Excel (`.xlsx`) con plantillas `${columna}`.
- **Form Bridges:** Integración con Gravity Forms, Formidable Forms y Forminator Forms.
- **Airtable Connector:** Sincronización en vivo vía Airtable REST API v0.

---

## Arquitectura de Directorios (PSR-4)

```text
tablaswp/
├── tablaswp.php                 # Bootstrap, metadatos y hooks de ciclo de vida
├── composer.json                # PSR-4 (TablasWP\ -> src/) y scripts QA/build
├── package.json / vite.config.js# Build React/ES6+ con Terser y ofuscación JS opcional
├── src/
│   ├── Core/                    # Activator (dbDelta), Deactivator, Plugin, Updater
│   ├── Security/                # Encryption (AES-256-CBC) y LicenseManager (HMAC-SHA256)
│   ├── Tables/                  # TableRepository, RowRepository, CacheManager, FormulaEngine, ServerSideProcessor, ShortcodeRenderer
│   ├── DataSources/             # Simple, File (CSV/Excel/JSON/XML/Serialized), GoogleSheets, Sql, ExternalDb, WpQuery/Woo
│   ├── Charts/                  # ChartRepository, ChartDataTransformer, ChartRenderer
│   ├── AI/                      # AiAssistantService y McpEndpoint (JSON-RPC 2.0)
│   ├── Api/                     # TablesController, ChartsController, AiController
│   └── Addons/                  # AddonManager + MasterDetail, PowerfulFilters, ReportBuilder, FormBridges, Airtable
├── assets/src/                  # React components (Grid, Chart, AI Sidebar), ChartAdapters y 7 Skins CSS
└── templates/                   # Plantillas sobrescribibles desde el tema
```

---

## Instalación y Compilación para Producción

1. Copia la carpeta `tablaswp` dentro de `wp-content/plugins/` y actívala desde WordPress.
2. (Opcional para empaquetado comercial optimizado y ofuscado):
   ```bash
   composer dump-autoload --no-dev --classmap-authoritative --optimize
   npm install
   npm run build:prod
   ```
3. Configura tu licencia y credenciales cifradas en **TablasWP → Configuración y Licencia**.

## Uso de Shortcodes

```text
[tablaswp id="1" skin="aurora"]
[tablaswp slug="mi-tabla" skin="dark"]
[tablaswp_chart id="1"]
[tablaswp_detail]
```

---

## Soporte y Contacto

Desarrollado por **Abel Daza**.  
Soporte técnico directo por WhatsApp: **+51 994447715** ([https://wa.me/51994447715](https://wa.me/51994447715)).
