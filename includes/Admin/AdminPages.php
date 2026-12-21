<?php
/**
 * Einstellungsseite und Verwaltungsseiten.
 *
 * @package HelloCashWooSync
 */

declare(strict_types=1);

namespace HelloCashWooSync\Admin;

use HelloCashWooSync\Api\ApiException;
use HelloCashWooSync\Cron\Cron;
use HelloCashWooSync\Domain\PaymentMethods;
use HelloCashWooSync\Logging\Logger;
use HelloCashWooSync\Support\ApiFactory;
use HelloCashWooSync\Sync\ProductExporter;
use HelloCashWooSync\Sync\ProductImporter;
use HelloCashWooSync\Sync\ProductLinker;
use HelloCashWooSync\Sync\StockPriceSync;

if (! defined('ABSPATH')) {
	exit;
}

final class AdminPages {

	private Settings $settings;
	private Logger $logger;

	public function __construct(?Settings $settings = null, ?Logger $logger = null) {
		$this->settings = $settings ?? new Settings();
		$this->logger   = $logger ?? new Logger();
	}

	public function register(): void {
		add_filter('woocommerce_settings_tabs_array', array($this, 'add_tab'), 60);
		add_action('woocommerce_settings_tabs_hellocash', array($this, 'render_settings'));
		add_action('woocommerce_update_options_hellocash', array($this, 'save_settings'));
		add_action('admin_menu', array($this, 'menu'));
		add_action('admin_enqueue_scripts', array($this, 'assets'));

		add_action('wp_ajax_hellocash_woo_sync_test_connection', array($this, 'ajax_test_connection'));
		add_action('wp_ajax_hellocash_woo_sync_refresh_lists', array($this, 'ajax_refresh_lists'));
		add_action('wp_ajax_hellocash_woo_sync_stock_now', array($this, 'ajax_sync_stock'));
		add_action('wp_ajax_hellocash_woo_sync_price_now', array($this, 'ajax_sync_price'));
		add_action('wp_ajax_hellocash_woo_sync_search_articles', array($this, 'ajax_search_articles'));
		add_action('wp_ajax_hellocash_woo_sync_save_link', array($this, 'ajax_save_link'));
		add_action('wp_ajax_hellocash_woo_sync_export_preview', array($this, 'ajax_export_preview'));
		add_action('wp_ajax_hellocash_woo_sync_export_start', array($this, 'ajax_export_start'));
		add_action('wp_ajax_hellocash_woo_sync_export_batch', array($this, 'ajax_export_batch'));
		add_action('wp_ajax_hellocash_woo_sync_export_control', array($this, 'ajax_export_control'));
		add_action('wp_ajax_hellocash_woo_sync_import_preview', array($this, 'ajax_import_preview'));
		add_action('wp_ajax_hellocash_woo_sync_import_start', array($this, 'ajax_import_start'));
		add_action('wp_ajax_hellocash_woo_sync_import_batch', array($this, 'ajax_import_batch'));
		add_action('wp_ajax_hellocash_woo_sync_import_control', array($this, 'ajax_import_control'));
		add_action('admin_post_hellocash_woo_sync_download_log', array($this, 'download_log'));
	}

	/**
	 * @param array<string, string> $tabs
	 * @return array<string, string>
	 */
	public function add_tab(array $tabs): array {
		$tabs['hellocash'] = __('helloCash', 'hellocash-woocommerce-sync');
		return $tabs;
	}

	public function menu(): void {
		add_submenu_page(
			'woocommerce',
			__('helloCash Produkte', 'hellocash-woocommerce-sync'),
			__('helloCash', 'hellocash-woocommerce-sync'),
			'manage_woocommerce',
			'hellocash-woo-sync',
			array($this, 'render_products_page')
		);
	}

	public function assets(string $hook): void {
		$screen = function_exists('get_current_screen') ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		$load   = false !== strpos($hook, 'wc-settings')
			|| false !== strpos($hook, 'hellocash-woo-sync')
			|| in_array($id, array('product', 'shop_order', 'woocommerce_page_wc-orders'), true);

		if (! $load) {
			return;
		}

		wp_enqueue_style('hellocash-woo-sync-admin', HELLOCASH_WOO_SYNC_URL . 'assets/css/admin.css', array(), HELLOCASH_WOO_SYNC_VERSION);
		wp_enqueue_script('hellocash-woo-sync-admin', HELLOCASH_WOO_SYNC_URL . 'assets/js/admin.js', array('jquery'), HELLOCASH_WOO_SYNC_VERSION, true);
		wp_localize_script(
			'hellocash-woo-sync-admin',
			'helloCashWooSync',
			array(
				'ajaxUrl' => admin_url('admin-ajax.php'),
				'nonce'   => wp_create_nonce('hellocash_woo_sync_admin'),
				'i18n'    => array(
					'testing'   => __('Verbindung wird geprüft…', 'hellocash-woocommerce-sync'),
					'saving'    => __('Speichern…', 'hellocash-woocommerce-sync'),
					'error'     => __('Es ist ein Fehler aufgetreten.', 'hellocash-woocommerce-sync'),
					'searching' => __('Suche…', 'hellocash-woocommerce-sync'),
					'checking'  => __('Suche nach Updates…', 'hellocash-woocommerce-sync'),
				),
			)
		);
	}

	public function render_settings(): void {
		if (! current_user_can('manage_woocommerce')) {
			return;
		}

		$s         = $this->settings->all();
		$employees = $this->cached_list('employees');
		$methods   = $this->cached_list('payment_methods');
		$gateways  = $this->detected_payment_methods();
		$token     = (string) $s['api_token'];

		echo '<h2>' . esc_html__('helloCash', 'hellocash-woocommerce-sync') . '</h2>';
		echo '<p>' . esc_html__('Verbinden Sie WooCommerce mit der helloCash Registrierkasse. Der API-Token wird unter Registrierkasse → Einstellungen → Allgemein → helloCash API erzeugt. Für diese Version ist ein API-v2-Token mit den benötigten Scopes erforderlich.', 'hellocash-woocommerce-sync') . '</p>';

		echo '<table class="form-table hellocash-settings">';

		$this->row_text('api_token', __('helloCash API Token', 'hellocash-woocommerce-sync'), $token ? Settings::mask_token($token) : '', 'password', __('Leer lassen, um den gespeicherten Token zu behalten.', 'hellocash-woocommerce-sync'));
		echo '<tr><th></th><td><button type="button" class="button" id="hellocash-test-connection">' . esc_html__('Verbindung testen', 'hellocash-woocommerce-sync') . '</button> <span id="hellocash-connection-status"></span></td></tr>';

		$github_token = (string) $s['github_token'];
		$this->row_text(
			'github_token',
			__('GitHub-Token (nur für privates Repository)', 'hellocash-woocommerce-sync'),
			$github_token ? Settings::mask_token($github_token) : '',
			'password',
			__('Optional. Leer lassen, wenn das Repository öffentlich ist. Ein leeres Feld beim Speichern behält den bisherigen Token.', 'hellocash-woocommerce-sync')
		);
		echo '<tr><th></th><td><button type="button" class="button" id="hellocash-check-updates">' . esc_html__('Nach Updates suchen', 'hellocash-woocommerce-sync') . '</button> <span id="hellocash-update-status"></span></td></tr>';

		echo '<tr><th><label for="employee_id">' . esc_html__('helloCash Mitarbeiter', 'hellocash-woocommerce-sync') . '</label></th><td><select name="hellocash[employee_id]" id="employee_id">';
		echo '<option value="0">' . esc_html__('— bitte wählen —', 'hellocash-woocommerce-sync') . '</option>';
		foreach ($employees as $employee) {
			printf(
				'<option value="%1$d" %2$s>%3$s</option>',
				(int) $employee['id'],
				selected((int) $s['employee_id'], (int) $employee['id'], false),
				esc_html((string) $employee['name'])
			);
		}
		echo '</select> <button type="button" class="button hellocash-refresh-lists">' . esc_html__('helloCash-Listen neu laden', 'hellocash-woocommerce-sync') . '</button></td></tr>';

		$this->row_checkbox('test_mode', __('helloCash Testmodus', 'hellocash-woocommerce-sync'), $s['test_mode'], __('Erstellt Testrechnungen. Der Lagerstand wird dabei nicht verändert.', 'hellocash-woocommerce-sync'));

		echo '<tr><th>' . esc_html__('Automatisches Erstellen bei Bestellstatus', 'hellocash-woocommerce-sync') . '</th><td>';
		$this->select('invoice_trigger', (string) $s['invoice_trigger'], array(
			'processing' => __('Rechnung: In Bearbeitung', 'hellocash-woocommerce-sync'),
			'completed'  => __('Rechnung: Abgeschlossen', 'hellocash-woocommerce-sync'),
			'manual'     => __('Rechnung: nur manuell', 'hellocash-woocommerce-sync'),
		));
		echo '<br />';
		$this->select('delivery_note_trigger', (string) $s['delivery_note_trigger'], array(
			'manual'     => __('Lieferschein: nur manuell', 'hellocash-woocommerce-sync'),
			'processing' => __('Lieferschein: In Bearbeitung', 'hellocash-woocommerce-sync'),
			'completed'  => __('Lieferschein: Abgeschlossen', 'hellocash-woocommerce-sync'),
		));
		echo '</td></tr>';

		echo '<tr><th><label for="locale">' . esc_html__('Region / Sprache', 'hellocash-woocommerce-sync') . '</label></th><td>';
		$this->select('locale', (string) $s['locale'], array(
			'de_AT' => 'Deutsch (Österreich)',
			'de_DE' => 'Deutsch (Deutschland)',
			'en_GB' => 'English',
			'cs_CZ' => 'Čeština',
			'fr_FR' => 'Français',
			'es_ES' => 'Español',
			'pl_PL' => 'Polski',
		));
		echo '</td></tr>';

		$this->row_checkbox('hide_order_number', __('Bestellnummer auf Rechnung verstecken', 'hellocash-woocommerce-sync'), $s['hide_order_number']);
		$this->row_text('order_number_text', __('Text für Bestellnummer', 'hellocash-woocommerce-sync'), (string) $s['order_number_text']);
		echo '<tr><th><label for="eu_delivery_text">' . esc_html__('Text für innergemeinschaftliche Lieferung', 'hellocash-woocommerce-sync') . '</label></th><td>';
		echo '<textarea class="large-text" rows="3" name="hellocash[eu_delivery_text]" id="eu_delivery_text">' . esc_textarea((string) $s['eu_delivery_text']) . '</textarea>';
		echo '<p class="description">' . esc_html__('Wird angehängt, wenn der Kunde in einem anderen EU-Land sitzt und eine UID hinterlegt ist. Platzhalter: [vat_id].', 'hellocash-woocommerce-sync') . '</p></td></tr>';

		$this->row_checkbox('disable_auto_cancel', __('Storno-Erstellung deaktivieren', 'hellocash-woocommerce-sync'), $s['disable_auto_cancel'], __('Wenn aktiv, wird die helloCash-Rechnung bei Status „Rückerstattet“ nicht automatisch storniert.', 'hellocash-woocommerce-sync'));

		echo '<tr><th>' . esc_html__('Zahlungsmethoden-Mapping', 'hellocash-woocommerce-sync') . '</th><td>';
		echo '<p><button type="button" class="button hellocash-refresh-lists">' . esc_html__('helloCash-Listen neu laden', 'hellocash-woocommerce-sync') . '</button></p>';
		echo '<p class="description">' . esc_html__('Es werden aktivierte Zahlungsarten, Unterarten von Stripe/WooPayments sowie tatsächlich verwendete Bestell-Zahlungsarten angezeigt. Zusätzlich kann eine eigene Zuordnung über ID oder angezeigten Titel ergänzt werden.', 'hellocash-woocommerce-sync') . '</p>';
		if (! $gateways) {
			echo '<p>' . esc_html__('Keine aktivierten WooCommerce-Zahlungsarten gefunden.', 'hellocash-woocommerce-sync') . '</p>';
		}
		foreach ($gateways as $gateway_id => $title) {
			$current = isset($s['payment_map'][ $gateway_id ]) ? (string) $s['payment_map'][ $gateway_id ] : '';
			echo '<p class="hellocash-payment-map-row"><label>' . esc_html($title) . ' <code>' . esc_html((string) $gateway_id) . '</code> ';
			echo '<input type="hidden" name="hellocash[payment_map_key][]" value="' . esc_attr((string) $gateway_id) . '" />';
			echo '<select name="hellocash[payment_map_value][]">';
			echo '<option value="">' . esc_html__('Bar (Standard)', 'hellocash-woocommerce-sync') . '</option>';
			foreach ($methods as $method) {
				$name = (string) ($method['name'] ?? '');
				printf('<option value="%1$s" %2$s>%1$s</option>', esc_attr($name), selected($current, $name, false));
			}
			echo '</select></label></p>';
		}
		echo '<div id="hellocash-custom-payment-maps"></div>';
		echo '<p><button type="button" class="button" id="hellocash-add-payment-map">' . esc_html__('+ Eigene Zuordnung hinzufügen', 'hellocash-woocommerce-sync') . '</button></p>';
		echo '<template id="hellocash-payment-map-template"><p class="hellocash-payment-map-row"><input type="text" class="regular-text" name="hellocash[payment_map_key][]" placeholder="' . esc_attr__('z. B. Apple Pay oder stripe:klarna', 'hellocash-woocommerce-sync') . '" /> ';
		echo '<select name="hellocash[payment_map_value][]"><option value="">' . esc_html__('Bar (Standard)', 'hellocash-woocommerce-sync') . '</option>';
		foreach ($methods as $method) {
			$name = (string) ($method['name'] ?? '');
			printf('<option value="%1$s">%1$s</option>', esc_attr($name));
		}
		echo '</select></p></template>';
		echo '</td></tr>';

		$this->row_checkbox('sync_stock', __('Lagerstand synchronisieren (helloCash = Master)', 'hellocash-woocommerce-sync'), $s['sync_stock'], __('Alle 15 Minuten wird der WooCommerce-Lagerstand verknüpfter Artikel an helloCash angeglichen. „Lager verwalten“ muss aktiv sein.', 'hellocash-woocommerce-sync'));
		echo '<tr><th></th><td><button type="button" class="button hellocash-sync-now" data-mode="stock">' . esc_html__('Jetzt synchronisieren', 'hellocash-woocommerce-sync') . '</button> <span class="hellocash-sync-status-stock"></span></td></tr>';

		$this->row_checkbox('sync_price', __('Preis synchronisieren (helloCash → WooCommerce)', 'hellocash-woocommerce-sync'), $s['sync_price'], __('Alle 15 Minuten wird der reguläre WooCommerce-Preis aus helloCash übernommen.', 'hellocash-woocommerce-sync'));
		echo '<tr><th></th><td><button type="button" class="button hellocash-sync-now" data-mode="price">' . esc_html__('Jetzt synchronisieren', 'hellocash-woocommerce-sync') . '</button> <span class="hellocash-sync-status-price"></span></td></tr>';

		$this->row_checkbox(
			'import_articles',
			__('Automatischer Artikel-Import (helloCash → WooCommerce)', 'hellocash-woocommerce-sync'),
			$s['import_articles'],
			__('Standardmäßig aus. Erst aktivieren, wenn der einmalige Export von WooCommerce nach helloCash abgeschlossen ist. Neue helloCash-Artikel werden dann als WooCommerce-Entwürfe angelegt. Bestehende Shop-Texte, Bilder, Versanddaten, Tags, Aktionspreise, SEO- und Germanized-Felder bleiben unverändert.', 'hellocash-woocommerce-sync')
		);
		echo '<tr><th><label for="import_status">' . esc_html__('Status für neu importierte Produkte', 'hellocash-woocommerce-sync') . '</label></th><td>';
		$this->select(
			'import_status',
			(string) $s['import_status'],
			array(
				'draft'   => __('Entwurf (empfohlen)', 'hellocash-woocommerce-sync'),
				'pending' => __('Ausstehend', 'hellocash-woocommerce-sync'),
			)
		);
		echo '</td></tr>';
		$this->row_checkbox(
			'import_image',
			__('Artikelbild (image_url) beim erstmaligen Import übernehmen', 'hellocash-woocommerce-sync'),
			$s['import_image'],
			__('Das Bild wird nur beim ersten Anlegen gesetzt. Spätere helloCash-Bilder überschreiben kein WooCommerce-Beitragsbild und keine Galerie.', 'hellocash-woocommerce-sync')
		);

		$this->row_checkbox('email_attach_invoice', __('Rechnungs-PDF an Kunden-E-Mails anhängen', 'hellocash-woocommerce-sync'), $s['email_attach_invoice']);
		$this->row_checkbox('email_attach_delivery_note', __('Lieferschein-PDF an Kunden-E-Mails anhängen', 'hellocash-woocommerce-sync'), $s['email_attach_delivery_note']);
		$this->row_checkbox('debug', __('Debug-Log', 'hellocash-woocommerce-sync'), $s['debug']);

		echo '</table>';

		echo '<h3>' . esc_html__('Debug-Log', 'hellocash-woocommerce-sync') . '</h3>';
		echo '<p><a class="button" href="' . esc_url(wp_nonce_url(admin_url('admin-post.php?action=hellocash_woo_sync_download_log'), 'hellocash_download_log')) . '">' . esc_html__('Debug-Log herunterladen', 'hellocash-woocommerce-sync') . '</a></p>';
		echo '<pre class="hellocash-log">' . esc_html($this->logger->read_tail(80)) . '</pre>';
	}

	public function save_settings(): void {
		if (! current_user_can('manage_woocommerce')) {
			return;
		}
		$input = isset($_POST['hellocash']) && is_array($_POST['hellocash']) ? wp_unslash($_POST['hellocash']) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$this->settings->update($input);
		Settings::clear_list_caches();
		( new Cron() )->reschedule();
	}

	public function render_products_page(): void {
		if (! current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Keine Berechtigung.', 'hellocash-woocommerce-sync'));
		}

		$tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'link'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		echo '<div class="wrap hellocash-admin">';
		echo '<h1>' . esc_html__('helloCash', 'hellocash-woocommerce-sync') . '</h1>';
		echo '<nav class="nav-tab-wrapper">';
		echo '<a class="nav-tab ' . ( in_array($tab, array('export', 'import'), true) ? '' : 'nav-tab-active' ) . '" href="' . esc_url(admin_url('admin.php?page=hellocash-woo-sync&tab=link')) . '">' . esc_html__('Produkte verknüpfen', 'hellocash-woocommerce-sync') . '</a>';
		echo '<a class="nav-tab ' . ( 'export' === $tab ? 'nav-tab-active' : '' ) . '" href="' . esc_url(admin_url('admin.php?page=hellocash-woo-sync&tab=export')) . '">' . esc_html__('Artikel-Export', 'hellocash-woocommerce-sync') . '</a>';
		echo '<a class="nav-tab ' . ( 'import' === $tab ? 'nav-tab-active' : '' ) . '" href="' . esc_url(admin_url('admin.php?page=hellocash-woo-sync&tab=import')) . '">' . esc_html__('Artikel-Import (helloCash → Woo)', 'hellocash-woocommerce-sync') . '</a>';
		echo '</nav>';

		if ('export' === $tab) {
			$this->render_export();
		} elseif ('import' === $tab) {
			$this->render_import();
		} else {
			$this->render_link_table();
		}
		echo '</div>';
	}

	private function render_link_table(): void {
		$page   = isset($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$data   = ( new ProductLinker($this->settings, $this->logger) )->table_page($page, 20, $search);

		echo '<form method="get"><input type="hidden" name="page" value="hellocash-woo-sync" />';
		echo '<p><input type="search" name="s" value="' . esc_attr($search) . '" /> <button class="button">' . esc_html__('Suchen', 'hellocash-woocommerce-sync') . '</button></p></form>';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html__('Produkt', 'hellocash-woocommerce-sync') . '</th>';
		echo '<th>' . esc_html__('SKU', 'hellocash-woocommerce-sync') . '</th>';
		echo '<th>' . esc_html__('WC Lager', 'hellocash-woocommerce-sync') . '</th>';
		echo '<th>' . esc_html__('helloCash Lager', 'hellocash-woocommerce-sync') . '</th>';
		echo '<th>' . esc_html__('helloCash Artikel', 'hellocash-woocommerce-sync') . '</th>';
		echo '<th></th></tr></thead><tbody>';

		foreach ($data['items'] as $item) {
			echo '<tr data-product-id="' . esc_attr((string) $item['id']) . '">';
			echo '<td>' . esc_html((string) $item['name']) . '</td>';
			echo '<td>' . esc_html((string) $item['sku']) . '</td>';
			echo '<td>' . esc_html(null === $item['wc_stock'] ? '—' : (string) $item['wc_stock']) . '</td>';
			echo '<td>' . esc_html(null === $item['hc_stock'] ? '—' : (string) $item['hc_stock']) . '</td>';
			echo '<td><input type="hidden" class="hellocash-link-id" value="' . esc_attr((string) $item['article_id']) . '" />';
			echo '<input type="search" class="hellocash-article-search" data-target="tr" placeholder="' . esc_attr($item['article_name'] ? (string) $item['article_name'] : __('Artikel suchen…', 'hellocash-woocommerce-sync')) . '" />';
			echo '<span class="hellocash-article-results"></span></td>';
			echo '<td><button type="button" class="button hellocash-save-link">' . esc_html__('Zuweisung speichern', 'hellocash-woocommerce-sync') . '</button></td>';
			echo '</tr>';
		}
		echo '</tbody></table>';

		$total_pages = (int) ceil($data['total'] / 20);
		if ($total_pages > 1) {
			echo '<p>';
			for ($i = 1; $i <= $total_pages; $i++) {
				$url = admin_url('admin.php?page=hellocash-woo-sync&tab=link&paged=' . $i . '&s=' . rawurlencode($search));
				echo '<a class="button' . ( $i === $page ? ' button-primary' : '' ) . '" href="' . esc_url($url) . '">' . esc_html((string) $i) . '</a> ';
			}
			echo '</p>';
		}
	}

	private function render_export(): void {
		echo '<p>' . esc_html__('Exportiert einfache Produkte und Variationen nach helloCash. Vorhandene Artikel werden anhand von SKU oder Name erkannt und nur verknüpft.', 'hellocash-woocommerce-sync') . '</p>';
		echo '<p><label><input type="checkbox" id="hellocash-export-categories" checked /> ' . esc_html__('Kategorien zuerst exportieren bzw. anhand des Namens zuordnen', 'hellocash-woocommerce-sync') . '</label></p>';
		echo '<p><label><input type="checkbox" id="hellocash-export-link-only" /> ' . esc_html__('Nur verknüpfen wenn schon vorhanden', 'hellocash-woocommerce-sync') . '</label></p>';
		echo '<p><label><input type="checkbox" id="hellocash-export-stock" checked /> ' . esc_html__('Anfangsbestand aus WooCommerce übernehmen', 'hellocash-woocommerce-sync') . '</label></p>';
		echo '<p><button type="button" class="button" id="hellocash-export-preview">' . esc_html__('Vorschau', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button button-primary" id="hellocash-export-start">' . esc_html__('Export starten', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button" id="hellocash-export-pause">' . esc_html__('Pause', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button" id="hellocash-export-resume">' . esc_html__('Fortsetzen', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button" id="hellocash-export-stop">' . esc_html__('Stopp', 'hellocash-woocommerce-sync') . '</button></p>';
		echo '<div class="hellocash-progress"><div class="hellocash-progress-bar" style="width:0%"></div></div>';
		echo '<p id="hellocash-export-status"></p>';
		echo '<pre id="hellocash-export-log" class="hellocash-log"></pre>';
	}

	private function render_import(): void {
		echo '<p>' . esc_html__('Liest aktive helloCash-Artikel und legt fehlende WooCommerce-Produkte als Entwurf an. Bereits verknüpfte Artikel werden übersprungen. Gleiche SKU wird nur verknüpft, ohne Beschreibung, Bilder oder andere Shop-Felder zu ändern.', 'hellocash-woocommerce-sync') . '</p>';
		echo '<p><button type="button" class="button" id="hellocash-import-preview">' . esc_html__('Vorschau (Dry-Run)', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button button-primary" id="hellocash-import-start">' . esc_html__('Jetzt importieren', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button" id="hellocash-import-pause">' . esc_html__('Pause', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button" id="hellocash-import-resume">' . esc_html__('Fortsetzen', 'hellocash-woocommerce-sync') . '</button> ';
		echo '<button type="button" class="button" id="hellocash-import-stop">' . esc_html__('Stopp', 'hellocash-woocommerce-sync') . '</button></p>';
		echo '<div class="hellocash-progress"><div id="hellocash-import-progress-bar" class="hellocash-progress-bar" style="width:0%"></div></div>';
		echo '<p id="hellocash-import-status"></p>';
		echo '<ul id="hellocash-import-created"></ul>';
		echo '<pre id="hellocash-import-log" class="hellocash-log"></pre>';
	}

	public function ajax_test_connection(): void {
		$this->guard_ajax();
		try {
			$company = ApiFactory::make($this->settings, $this->logger)->get_company();
			Settings::clear_list_caches();
			wp_send_json_success(
				array(
					'name'   => (string) ($company['name'] ?? ''),
					'status' => __('verbunden', 'hellocash-woocommerce-sync'),
				)
			);
		} catch (ApiException $e) {
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}
	}

	public function ajax_refresh_lists(): void {
		$this->guard_ajax();
		Settings::clear_list_caches();
		wp_send_json_success(
			array(
				'employees'       => $this->cached_list('employees'),
				'payment_methods' => $this->cached_list('payment_methods'),
			)
		);
	}

	/**
	 * @return array<string, string>
	 */
	public function detected_payment_methods(): array {
		$saved = $this->settings->get('payment_map', array());
		return PaymentMethods::detect_live(is_array($saved) ? $saved : array());
	}

	public function ajax_sync_stock(): void {
		$this->guard_ajax();
		$result = ( new StockPriceSync($this->settings, $this->logger) )->sync_stock();
		wp_send_json_success($result);
	}

	public function ajax_sync_price(): void {
		$this->guard_ajax();
		$result = ( new StockPriceSync($this->settings, $this->logger) )->sync_price();
		wp_send_json_success($result);
	}

	public function ajax_search_articles(): void {
		$this->guard_ajax();
		$term = isset($_GET['term']) ? sanitize_text_field(wp_unslash($_GET['term'])) : '';
		$rows = ( new ProductLinker($this->settings, $this->logger) )->search_articles($term);
		$out  = array();
		foreach ($rows as $row) {
			$out[] = array(
				'id'   => (int) ($row['id'] ?? 0),
				'name' => (string) ($row['name'] ?? ''),
				'code' => (string) ($row['code'] ?? ''),
			);
		}
		wp_send_json_success($out);
	}

	public function ajax_save_link(): void {
		$this->guard_ajax();
		$product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
		$article_id = isset($_POST['article_id']) ? absint($_POST['article_id']) : 0;
		if ($product_id <= 0) {
			wp_send_json_error(array('message' => __('Ungültiges Produkt.', 'hellocash-woocommerce-sync')), 400);
		}
		( new ProductLinker($this->settings, $this->logger) )->set_article_id($product_id, $article_id);
		wp_send_json_success(array('message' => __('Zuweisung gespeichert.', 'hellocash-woocommerce-sync')));
	}

	public function ajax_export_preview(): void {
		$this->guard_ajax();
		try {
			wp_send_json_success(( new ProductExporter($this->settings, $this->logger) )->preview($this->export_options_from_request()));
		} catch (ApiException $e) {
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}
	}

	public function ajax_export_start(): void {
		$this->guard_ajax();
		try {
			wp_send_json_success(( new ProductExporter($this->settings, $this->logger) )->start($this->export_options_from_request()));
		} catch (ApiException $e) {
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}
	}

	public function ajax_export_batch(): void {
		$this->guard_ajax();
		try {
			wp_send_json_success(( new ProductExporter($this->settings, $this->logger) )->process_batch());
		} catch (ApiException $e) {
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}
	}

	public function ajax_export_control(): void {
		$this->guard_ajax();
		$status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';
		wp_send_json_success(( new ProductExporter($this->settings, $this->logger) )->set_status($status));
	}

	public function ajax_import_preview(): void {
		$this->guard_ajax();
		try {
			wp_send_json_success(( new ProductImporter($this->settings, $this->logger) )->preview());
		} catch (ApiException $e) {
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}
	}

	public function ajax_import_start(): void {
		$this->guard_ajax();
		try {
			wp_send_json_success(( new ProductImporter($this->settings, $this->logger) )->start());
		} catch (ApiException $e) {
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}
	}

	public function ajax_import_batch(): void {
		$this->guard_ajax();
		try {
			wp_send_json_success(( new ProductImporter($this->settings, $this->logger) )->process_batch());
		} catch (ApiException $e) {
			wp_send_json_error(array('message' => $e->getMessage()), 400);
		}
	}

	public function ajax_import_control(): void {
		$this->guard_ajax();
		$status = isset($_POST['status']) ? sanitize_key(wp_unslash($_POST['status'])) : '';
		wp_send_json_success(( new ProductImporter($this->settings, $this->logger) )->set_status($status));
	}

	public function download_log(): void {
		if (! current_user_can('manage_woocommerce')) {
			wp_die(esc_html__('Keine Berechtigung.', 'hellocash-woocommerce-sync'));
		}
		check_admin_referer('hellocash_download_log');
		$path = $this->logger->log_path();
		$body = file_exists($path) ? (string) file_get_contents($path) : '';
		$body = Logger::redact($body);
		nocache_headers();
		header('Content-Type: text/plain; charset=utf-8');
		header('Content-Disposition: attachment; filename="hellocash-woocommerce-sync-debug.log"');
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private function guard_ajax(): void {
		check_ajax_referer('hellocash_woo_sync_admin', 'nonce');
		if (! current_user_can('manage_woocommerce')) {
			wp_send_json_error(array('message' => __('Keine Berechtigung.', 'hellocash-woocommerce-sync')), 403);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function export_options_from_request(): array {
		return array(
			'export_categories' => ! empty($_POST['export_categories']),
			'link_only'         => ! empty($_POST['link_only']),
			'include_stock'     => ! empty($_POST['include_stock']),
		);
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private function cached_list(string $type): array {
		if (! $this->settings->has_token()) {
			return array();
		}
		$key    = 'employees' === $type ? 'hellocash_woo_sync_cache_employees' : 'hellocash_woo_sync_cache_payment_methods';
		$cached = get_transient($key);
		if (is_array($cached)) {
			return $cached;
		}
		try {
			$client = ApiFactory::make($this->settings, $this->logger);
			$list   = 'employees' === $type ? $client->list_employees() : $client->list_payment_methods();
			set_transient($key, $list, 10 * MINUTE_IN_SECONDS);
			return $list;
		} catch (ApiException $e) {
			$this->logger->warning('Liste konnte nicht geladen werden', array('type' => $type, 'error' => $e->getMessage()));
			return array();
		}
	}

	private function row_checkbox(string $key, string $label, $value, string $desc = ''): void {
		echo '<tr><th>' . esc_html($label) . '</th><td><label><input type="checkbox" name="hellocash[' . esc_attr($key) . ']" value="yes" ' . checked($value, 'yes', false) . ' /> ' . esc_html($label) . '</label>';
		if ($desc) {
			echo '<p class="description">' . esc_html($desc) . '</p>';
		}
		echo '</td></tr>';
	}

	private function row_text(string $key, string $label, string $value, string $type = 'text', string $desc = ''): void {
		echo '<tr><th><label for="' . esc_attr($key) . '">' . esc_html($label) . '</label></th><td>';
		echo '<input class="regular-text" type="' . esc_attr($type) . '" name="hellocash[' . esc_attr($key) . ']" id="' . esc_attr($key) . '" value="' . esc_attr($value) . '" autocomplete="off" />';
		if ($desc) {
			echo '<p class="description">' . esc_html($desc) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * @param array<string, string> $options
	 */
	private function select(string $key, string $current, array $options): void {
		echo '<select name="hellocash[' . esc_attr($key) . ']" id="' . esc_attr($key) . '">';
		foreach ($options as $value => $label) {
			printf('<option value="%1$s" %2$s>%3$s</option>', esc_attr($value), selected($current, $value, false), esc_html($label));
		}
		echo '</select>';
	}
}
