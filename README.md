# helloCash WooCommerce Sync

WordPress-/WooCommerce-Plugin für **Laminat & Co / MFA Böden & Co GmbH** (Österreich). Es verbindet den WooCommerce-Shop inklusive Germanized mit der helloCash Registrierkasse.

Das Plugin bildet die Funktionen der Elephants5-Schnittstelle „helloCash | WooCommerce“ nach und ergänzt:

- Lieferscheine aus WooCommerce-Bestellungen
- Massenexport von rund 500 Artikeln inklusive Variationen und Kategorien
- Split-Master-Import: neue helloCash-Artikel werden als WooCommerce-Entwürfe angelegt, ohne Shop-Texte, Bilder oder SEO-Felder zu überschreiben

## Voraussetzungen

- WordPress 6.4 oder neuer
- WooCommerce 8.4 oder neuer, HPOS-kompatibel
- PHP 8.0 oder neuer
- helloCash-Paket mit API-Zugang (Premium, Demo oder Gastro)
- Ein **API-v2-Token** mit den benötigten Scopes

Optional: Germanized oder German Market für die UID im Checkout.

## Installation

1. Die Datei `hellocash-woocommerce-sync.zip` unter **Plugins → Installieren → Plugin hochladen** einspielen.
2. Plugin aktivieren.
3. Unter **WooCommerce → Einstellungen → helloCash** den API-Token eintragen und speichern.
4. **Verbindung testen**. Bei Erfolg erscheinen Firmenname und Status.
5. Mitarbeiter, Zahlungsarten und die gewünschten Automatiken setzen.

Der Token wird in helloCash unter **Registrierkasse → Einstellungen → Allgemein → helloCash API** erzeugt. Es muss ein v2-Token sein. Ein reiner v1-Token wird von der aktuellen API abgelehnt.

Empfohlene Scopes:

- `company:read`
- `employees:read`
- `payment_methods:read`
- `tax_rates:read`
- `articles:read`, `articles:write`
- `article_categories:read`, `article_categories:write`
- `customers:read`, `customers:write`
- `invoices:read`, `invoices:write`
- `delivery_notes:read`, `delivery_notes:write`

Ein Token mit allen Scopes funktioniert ebenfalls. Der Token wird im Plugin maskiert gespeichert. Ein leeres Token-Feld beim Speichern behält den bisherigen Wert.

## 1-Klick-Updates über GitHub Releases

Ab Version 1.2.0 prüft das Plugin GitHub Releases von `ersin371/hellocash-woocommerce-sync`. Liegt eine neuere Version vor, erscheint unter **Plugins** der Hinweis **Jetzt aktualisieren**. **Details anzeigen** öffnet Changelog und Download aus dem Release.

- **Öffentliches Repository:** Es ist kein Token nötig. WordPress lädt `hellocash-woocommerce-sync.zip` aus dem neuesten Release, ersatzweise das Zipball.
- **Privates Repository:** Unter **WooCommerce → Einstellungen → helloCash** einen GitHub-Token mit Leserecht auf das Repository eintragen. Das Feld ist maskiert; leer speichern behält den bisherigen Token.
- **Nach Updates suchen** steht auf der Einstellungsseite und in der Plugin-Zeile. Der Release-Cache gilt 6 Stunden und wird dabei geleert.
- Ein Release entsteht, sobald ein Tag `v*` (z. B. `v1.2.0`) gepusht wird. Die GitHub Action baut `hellocash-woocommerce-sync.zip` mit dem Ordner `hellocash-woocommerce-sync/` und hängt die Datei an das Release.

## Einstellungen

| Einstellung | Bedeutung |
| --- | --- |
| API Token | Bearer-Token für `https://myhellocash.com/api/v2` |
| GitHub-Token | Optional, nur für Updates aus einem privaten Repository |
| Mitarbeiter | Kassierer bzw. Ansprechpartner auf Rechnung und Lieferschein |
| Testmodus | Erstellt Testrechnungen (`test_mode`). Der Lagerstand wird nicht verändert. |
| Rechnung bei Status | `processing` (Standard), `completed` oder nur manuell |
| Lieferschein bei Status | Standard: nur manuell |
| Region / Sprache | z. B. `de_AT` oder `de_DE` |
| Bestellnummer | Text mit Platzhalter `[order_number]`, optional ausblendbar |
| Innergemeinschaftliche Lieferung | Wird angehängt, wenn das Lieferland ein anderes EU-Land ist und eine UID vorliegt |
| Storno | Bei WooCommerce-Status „Rückerstattet“ wird die verknüpfte Rechnung storniert, sofern nicht deaktiviert |
| Zahlungsarten | Aktive Gateways, Stripe-/WooPayments-Unterarten, Bestellhistorie und eigene Schlüssel werden einer helloCash-Zahlungsart zugeordnet. Die Zuordnung prüft zuerst `gateway:unterart`, dann die Gateway-ID, dann den angezeigten Titel. Ohne Treffer gilt Bar. **helloCash-Listen neu laden** aktualisiert die Dropdowns sofort. |
| Lager / Preis | helloCash ist Master. Abgleich alle 15 Minuten oder sofort per Button |
| Automatischer Artikel-Import | Standard aus. Erst nach dem einmaligen WooCommerce → helloCash-Export aktivieren. Neue helloCash-Artikel werden per WP-Cron als Entwurf oder ausstehend angelegt |
| Status für neu importierte Produkte | `draft` (Entwurf, empfohlen) oder `pending` (Ausstehend) |
| Artikelbild beim Import | Übernimmt `image_url` nur beim erstmaligen Anlegen. Standard an |
| E-Mail-Anhänge | Rechnungs- und optional Lieferschein-PDF an „Bestellung in Bearbeitung“ und „Bestellung abgeschlossen“ |

Die UID wird aus den üblichen Germanized-/German-Market-Feldern gelesen, unter anderem `_billing_vat_id`, `_vat_id`, `_billing_eu_vat_id` und `vat_number`.

## Bestellungen

Sobald der konfigurierte Status erreicht ist, oder manuell in der Bestell-Metabox **helloCash**:

1. Kunde wird anhand der gespeicherten ID oder der E-Mail gefunden, sonst angelegt.
2. Optional wird ein Lieferschein erzeugt.
3. Die Rechnung wird erzeugt. Verknüpfte Artikel werden mit `article_id` übergeben, damit helloCash den Lagerstand selbst abbucht.
4. IDs und Nummern liegen HPOS-sicher an der Bestellung:
   - `_hellocash_customer_id`
   - `_hellocash_invoice_id`, `_hellocash_invoice_number`
   - `_hellocash_delivery_note_id`, `_hellocash_delivery_note_number`

Eine zweite Rechnung oder ein zweiter Lieferschein wird nicht erzeugt, solange die jeweilige ID bereits gespeichert ist.

Die Metabox bietet:

- Rechnung erstellen / PDF herunterladen / Stornieren
- Lieferschein erstellen / PDF herunterladen

## Produkte verknüpfen

- Einfache Produkte: Feld **helloCash Artikel** im Tab **Allgemein**
- Variable Produkte: gleiches Feld je Variation
- Übersicht: **WooCommerce → helloCash → Produkte verknüpfen**

Die Verknüpfung speichert `_hellocash_article_id` und zusätzlich `_hcwc_article_id`. Ohne Verknüpfung können Rechnungen trotzdem erstellt werden, der Lagerabgleich greift dann aber nicht.

## Zwei-Phasen-Workflow

### Phase 1: WooCommerce → helloCash

Zuerst den bestehenden Shop-Katalog einmalig nach helloCash exportieren. WooCommerce bleibt in dieser Phase die Quelle für Name, SKU, Preis, Steuer, Bestand und Kategorie.

**WooCommerce → helloCash → Artikel-Export**

- Kategorien zuerst anlegen oder anhand des Namens zuordnen
- Vorhandene helloCash-Artikel anhand SKU/Code, sonst anhand des Namens erkennen
- Optional nur verknüpfen, wenn der Artikel schon existiert
- Übernahme von Bestand, Brutto-/Nettopreis, Steuersatz, SKU, EAN und Kurzbeschreibung
- **Vorschau** zeigt, wie viele Artikel angelegt, verknüpft oder übersprungen würden
- Der Export läuft in AJAX-Batches zu 12 Artikeln mit Fortschritt, Pause, Fortsetzen und Stopp
- Nach Export oder Treffer wird die Artikel-ID gesetzt, damit der 15-Minuten-Lagersync sofort greift

Den automatischen Artikel-Import erst einschalten, wenn dieser Export abgeschlossen ist.

### Phase 2: helloCash → WooCommerce

Danach ist helloCash Master für kaufmännische Daten und Lager. Neue Artikel entstehen in der Kasse und werden im Shop als Entwurf angelegt. WooCommerce bleibt Master für Merchandising: Galerie, Beschreibungen, Versandmaße und -klassen, Tags, Aktionspreise, SEO und Germanized-Felder.

**WooCommerce → helloCash → Artikel-Import (helloCash → Woo)**

- **Vorschau (Dry-Run)** zählt bereits verknüpfte Artikel, per SKU verknüpfbare Produkte und neu anzulegende Entwürfe
- **Jetzt importieren** arbeitet in AJAX-Batches mit Fortschritt, Zusammenfassung und Links zu den neuen Entwürfen
- Bereits über die Artikel-ID verknüpfte Produkte werden übersprungen
- Existiert ein WooCommerce-Produkt mit derselben SKU, wird es nur verknüpft. Es entsteht kein Duplikat, und Beschreibung, Bilder, Aktionspreis sowie übrige Shop-Felder bleiben unverändert
- Neue einfache Produkte erhalten Name, SKU, EAN, regulären Preis, Steuerklasse, Lager und Kategorie aus helloCash
- Der Preis ist der Bruttopreis, wenn WooCommerce Preise inklusive Steuer führt, sonst der Nettopreis
- 20 % wird der Standardsteuerklasse zugeordnet, 10 % der ermäßigten, 0 % dem Nullsatz
- `stock_status = 2` schaltet die Lagerverwaltung aus. Sonst wird der Bestand übernommen und `negative_stock` auf Vorbestellungen (`yes`/`no`) abgebildet
- Das Artikelbild wird nur beim ersten Anlegen übernommen, wenn die Option aktiv ist. Fehler beim Sideload verhindern das Anlegen nicht
- Bereits verknüpfte Produkte aktualisiert später nur der Lager- und Preissync

Unter **WooCommerce → Einstellungen → helloCash** lässt sich der automatische Import per WP-Cron einschalten. Standard ist aus.

## Cron und Synchronisierung

WordPress-Cron prüft etwa alle 15 Minuten:

- `hellocash_woo_sync_stock` – Lagerstand verknüpfter Produkte und Variationen
- `hellocash_woo_sync_price` – regulärer Verkaufspreis
- `hellocash_woo_sync_import` – neue helloCash-Artikel als WooCommerce-Entwürfe, nur wenn der Import aktiviert ist

helloCash ist das führende System für Lager und regulären Preis. Aktionspreise bleiben unverändert. In WooCommerce muss **Lager verwalten** aktiv sein. WP-Cron läuft nur, wenn der Shop aufgerufen wird. Für einen verlässlichen Takt sollte ein echter Server-Cron `wp-cron.php` anstoßen.

## API

Das Plugin verwendet die aktuelle helloCash REST API v2:

- Basis: `https://myhellocash.com/api/v2`
- Auth: `Authorization: Bearer <token>`
- Dokumentation: https://myhellocash.com/docs/api

Verwendete Endpunkte:

- `GET /company`
- `GET /employees`
- `GET /payment-methods`
- `GET /tax-rates`
- `GET|POST /articles`, `GET|PUT /articles/{id}`, `POST /articles/{id}/change-stock`
- `GET|POST /article-categories`
- `GET|POST /customers`, `GET|PUT /customers/{id}`
- `POST /invoices`, `GET /invoices/{id}`, `GET /invoices/{id}/pdf`, `POST /invoices/{id}/cancellation`
- `POST /delivery-notes`, `GET /delivery-notes/{id}`, `GET /delivery-notes/{id}/pdf`

### Hinweise zur API

- API v1 (`https://api.hellocash.business/api/v1`) ist eingefroren und enthält **keine Lieferscheine**. Deshalb nutzt das Plugin v2.
- v2-Token und v1-Token sind nicht austauschbar.
- Die Artikelliste liefert keinen Lagerstand. Der Sync lädt deshalb `GET /articles/{id}` und liest `stocks`.
- `POST /articles` setzt keinen Anfangsbestand. Der Export bucht ihn danach über `change-stock`.
- Artikelcodes sind auf 20 Zeichen begrenzt. Längere SKUs werden stabil gekürzt.
- Lieferscheine buchen keinen Lagerstand. Der Abgang erfolgt mit der Rechnung.
- Die API bietet kein Storno für Lieferscheine, nur Archivieren. Beim Rückerstatten wird die Rechnung storniert.
- Beim Anlegen von Kunden akzeptiert v2 nur die Ländercodes `at`, `de`, `cz`, `ch`, `sk`, `hu`, `bg`, `pl`, `ro`, `fr`, `es`. Andere Länder werden auf den Shop-Fallback gesetzt, das Original steht im Kommentar. Die UID bleibt auf der Rechnung erhalten.
- Positionsnamen sind auf 100 Zeichen begrenzt.
- `offset` muss bei Kundenlisten ein Vielfaches von `limit` sein.

## Entwickler-Hooks

Actions:

- `hellocash_woo_sync_before_order_sync`
- `hellocash_woo_sync_after_order_sync`
- `hellocash_woo_sync_before_customer_sync`
- `hellocash_woo_sync_after_customer_sync`
- `hellocash_woo_sync_before_invoice_create`
- `hellocash_woo_sync_after_invoice_create`
- `hellocash_woo_sync_before_invoice_cancel`
- `hellocash_woo_sync_after_invoice_cancel`
- `hellocash_woo_sync_before_delivery_note_create`
- `hellocash_woo_sync_after_delivery_note_create`
- `hellocash_woo_sync_before_stock_sync` / `hellocash_woo_sync_after_stock_sync`
- `hellocash_woo_sync_before_price_sync` / `hellocash_woo_sync_after_price_sync`
- `hellocash_woo_sync_product_linked`
- `hellocash_woo_sync_export_started`
- `hellocash_woo_sync_export_batch`
- `hcwc_before_import_article_to_woo`
- `hcwc_after_import_article_to_woo`

Filter:

- `hellocash_woo_sync_api_base_url`
- `hellocash_woo_sync_vat_meta_keys`
- `hellocash_woo_sync_vat_id`
- `hellocash_woo_sync_customer_country_code`
- `hellocash_woo_sync_order_snapshot`
- `hellocash_woo_sync_document_items`
- `hellocash_woo_sync_document_text`
- `hellocash_woo_sync_payment_method`
- `hellocash_woo_sync_invoice_payload`
- `hellocash_woo_sync_delivery_note_payload`
- `hellocash_woo_sync_ean_meta_keys`
- `hellocash_woo_sync_export_article_payload`
- `hcwc_should_import_article`

## Debug

Fehler landen im WooCommerce-Log mit Quelle `hellocash-woocommerce-sync` und zusätzlich in einem eigenen Log. Download und Kurzansicht stehen unten auf der Einstellungsseite. Bearer-Token und JWTs werden geschwärzt.

## Tests

```bash
php phpunit.phar -c phpunit.xml
find . -name '*.php' -not -path './vendor/*' -exec php -l {} \;
```

Die Tests mocken die HTTP-Antworten und brauchen keine echte helloCash-Verbindung.
