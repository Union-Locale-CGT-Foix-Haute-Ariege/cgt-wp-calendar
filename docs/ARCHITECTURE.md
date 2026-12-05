# ARCHITECTURE TECHNIQUE — `cgt-wp-calendar`

> **Version documentée :** `1.1.0` (`CGT_CAL_VERSION`) • **Schéma SQL :** `1.1.0` (`CGT_CAL_DB_VERSION`)  
> **Dépôt officiel :** `https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar`  
> **Prérequis :** WordPress ≥ `6.4` (testé jusqu'à `6.9`) • PHP ≥ `8.0` (`declare(strict_types=1)`) • Licence `GPL-2.0-or-later`

---

## 1. PHILOSOPHIE ARCHITECTURALE & DÉPENDANCES

### 1.1 Principes directeurs

- **Couche Service partagée (Anti-dérive) :** toute logique métier (requêtes SQL, construction du DTO évènement, validation d'inscription, export `.ics`, file Push) est centralisée dans `includes/` et consommée à l'identique par le front-office (`CGT_Cal_Frontend`), l'administration (`includes/admin/`) et l'API REST (`includes/rest/`), sans jamais invoquer `rest_do_request()` en interne.
- **Zéro étape de compilation (No-Build) :** aucune étape `npm`, `webpack`, `vite` ou `composer install`. L'archive déployable contient directement les fichiers PHP, CSS et JS exécutables.
- **Souveraineté & RGPD :**
  - **Zéro dépendance `assets/vendor/` :** aucun framework CSS/JS tiers, aucun jQuery, aucun Google Fonts, aucun CDN externe.
  - **Zéro dépendance Composer :** la signature JWT RS256 pour Firebase Cloud Messaging (FCM HTTP v1) utilise exclusivement l'extension native PHP `openssl` (`openssl_sign(..., OPENSSL_ALGO_SHA256)`).
  - **Protection des données personnelles :** aucune adresse IP en clair n'est stockée en base (`ip_hash` calculé par `hash_hmac('sha256', $ip, wp_salt('auth'))`) ; les jetons Push des terminaux mobiles sont indexés par leur empreinte `SHA-256` (`token_hash`).
- **Performance SQL :** une table d'index temporelle plate (`{$wpdb->prefix}cgt_cal_index`, incluant `is_recurring` et `recurrence_end_utc`) remplace les jointures lentes sur `wp_postmeta`, complétée par un amorçage groupé (`_prime_post_caches`, `update_meta_cache`, `update_object_term_cache` — zéro N+1) et un cache Transient versionné par `cgt_cal_last_changed`.

### 1.2 Dépendances embarquées (`assets/vendor/`)

| Dossier / Bibliothèque | État en v1.1.0 | Licence | Rôle |
| :--- | :--- | :--- | :--- |
| `assets/vendor/` | **Absent (non utilisé)** | — | Aucune bibliothèque tierce embarquée. CSS natif + JS Vanilla ES6 + icônes SVG inline dans `CGT_Cal_Frontend::svg_icon()`. |
| PHP `openssl` *(extension serveur)* | Requis uniquement si FCM HTTP v1 activé | PHP License | Signature RS256 du JWT d'authentification Google OAuth2 dans `CGT_Cal_Push_FCM`. |
| PHP `mbstring` / `json` *(extensions standard)* | Standard WordPress | PHP License | Normalisation UTF-8 des libellés et sérialisation JSON. |

---

## 2. CARTE COMPLÈTE DES FICHIERS & CLASSES PHP

### 2.1 Arborescence du dépôt

```text
cgt-wp-calendar/
├── cgt-wp-calendar.php                               # Bootstrap, constantes, chargement modules & hooks racine
├── uninstall.php                                     # Purge conditionnelle (si delete_data_on_uninstall === 1)
├── README.md                                         # Présentation, installation, shortcodes, GitHub Releases
├── readme.txt                                        # En-tête répertoire WordPress & changelog
├── AGENTS.md                                         # Référentiel & règles strictes pour agents IA
├── blueprint.json                                    # Blueprint WordPress Playground (PHP 8.3 + données démo)
├── .gitignore                                        # Exclusions Git (dist/, *.zip, IDE, vendor/, node_modules/)
├── assets/
│   ├── css/
│   │   ├── frontend.css                              # Design system front (hérite les CSS vars de cgt-wp-theme)
│   │   └── admin.css                                 # Styles wp-admin (liste, métabox, onglets réglages, KPI Push)
│   └── js/
│       ├── frontend.js                               # Filtres instantanés, bascule vue, <dialog> modale, AJAX
│       └── admin.js                                  # Lieux 1-clic, wp.media, onglets, aperçu Push temps réel
├── includes/
│   ├── class-cgt-cal-activator.php                   # Activation, dbDelta() 3 tables, migration v1.1.0, seed taxonomie & /calendrier/
│   ├── class-cgt-cal-settings.php                    # Réglages publics (autoload) & secrets Push (no-autoload)
│   ├── class-cgt-cal-github-updater.php              # Mise à jour 1-clic via GitHub Releases (Update URI + transients)
│   ├── class-cgt-cal-post-type.php                   # CPT cgt_event, taxonomie cgt_event_type, sync cgt_cal_index
│   ├── class-cgt-cal-recurrence.php                  # Récurrence légère (weekly/monthly/yearly) & balises d'anniversaire dynamiques
│   ├── class-cgt-cal-event-service.php               # Requêtes indexées, expansion récurrences, pont cgt-wp-sondages, DTO unifié
│   ├── class-cgt-cal-ics-service.php                 # Export iCalendar RFC 5545 (RRULE ou VEVENT individuels si balises dynamiques)
│   ├── class-cgt-cal-frontend.php                    # Shortcodes, hooks thème, templates, chargement conditionnel CSS/JS, modale
│   ├── class-cgt-cal-seo.php                         # Balisage JSON-LD Schema.org @type: Event & titres SEO résolus
│   ├── admin/
│   │   ├── class-cgt-cal-admin-list.php              # Vues rapides, colonnes triables, badges Sondages/Récurrence, duplication 1-clic
│   │   ├── class-cgt-cal-admin-metabox.php           # Métabox unifiée en 6 blocs (récurrence + balises, pont Sondages 3 modes, Push)
│   │   └── class-cgt-cal-admin-pages.php             # Sous-menus Appli Mobile & Push, Réglages (5 onglets)
│   ├── push/
│   │   ├── class-cgt-cal-push-service.php            # Gestion terminaux, file WP-Cron, verrou d'idempotence
│   │   ├── class-cgt-cal-push-fcm.php                # Connecteur FCM HTTP v1 (JWT RS256 OpenSSL + OAuth2 55 min)
│   │   └── class-cgt-cal-push-webhook.php            # Connecteur Webhook JSON signé X-CGT-Signature (HMAC-SHA256)
│   └── rest/
│       ├── class-cgt-cal-rest-events-controller.php  # Routes /cgt-calendar/v1/manifest, /events*, /types
│       └── class-cgt-cal-rest-push-controller.php    # Routes /cgt-calendar/v1/push/register|unregister|send
├── templates/
│   ├── page-calendar.php                             # Gabarit pleine largeur 1160px de la page /calendrier/
│   ├── single-event.php                              # Gabarit fiche évènement (/evenement/<slug>/) + partage
│   └── partials/
│       └── event-vignette.php                        # Composant vignette partagé (modale <dialog> & page dédiée)
└── docs/                                             # Documentation technique standardisée (exclue du ZIP release)
    ├── ARCHITECTURE.md
    ├── HOOKS_AND_FILTERS.md
    ├── API_REST_CONTRACT.md
    ├── INTEGRATIONS_GUIDE.md
    ├── EVOLUTION_GUIDE.md
    └── MOBILE_API_AND_PUSH.md
```

### 2.2 Constantes globales (`cgt-wp-calendar.php`)

| Constante | Valeur en v1.1.0 | Rôle |
| :--- | :--- | :--- |
| `CGT_CAL_VERSION` | `'1.1.0'` | Version applicative du plugin (cache-busting fallback, manifeste REST, User-Agent GitHub). |
| `CGT_CAL_DB_VERSION` | `'1.1.0'` | Version du schéma SQL comparée à l'option `cgt_cal_db_version` dans `maybe_upgrade()`. |
| `CGT_CAL_FILE` | `__FILE__` | Chemin absolu vers `cgt-wp-calendar.php`. |
| `CGT_CAL_PATH` | `plugin_dir_path( __FILE__ )` | Chemin absolu du répertoire plugin (avec slash final). |
| `CGT_CAL_URL` | `plugin_dir_url( __FILE__ )` | URL publique du répertoire plugin (avec slash final). |
| `CGT_CAL_BASENAME` | `plugin_basename( __FILE__ )` | Basename WordPress (`cgt-wp-calendar/cgt-wp-calendar.php`). |

### 2.3 Responsabilités des 17 classes PHP

| Classe | Fichier | Chargement | Responsabilité principale |
| :--- | :--- | :--- | :--- |
| `CGT_Cal_Activator` | `includes/class-cgt-cal-activator.php` | Global | Création/mise à jour des 3 tables SQL (`dbDelta`), migration idempotente v1.1.0 (`DROP TABLE IF EXISTS cgt_cal_registrations`, purge métas/transients internes), seed taxonomie & `/calendrier/`. |
| `CGT_Cal_Settings` | `includes/class-cgt-cal-settings.php` | Global | Lecture fusionnée (`wp_parse_args`) et écriture assainie de `cgt_cal_settings` (autoload) et `cgt_cal_push_secrets` (no-autoload). |
| `CGT_Cal_GitHub_Updater` | `includes/class-cgt-cal-github-updater.php` | Global | Détection et mise à jour 1-clic depuis GitHub Releases (`releases/latest`), priorité asset `cgt-wp-calendar.zip`, modale notes de version, gestion rate-limit API. |
| `CGT_Cal_Post_Type` | `includes/class-cgt-cal-post-type.php` | Global | Enregistrement CPT `cgt_event` (`rest_base: cgt-events`) & taxonomie `cgt_event_type`, déclaration des 25 post-meta REST, synchronisation `cgt_cal_index`, invalidation cache `cgt-wp-sondages`. |
| `CGT_Cal_Recurrence` | `includes/class-cgt-cal-recurrence.php` | Global | Récurrence légère (`weekly`, `monthly`, `yearly`, fin par date `until` ou nombre `count`, dates exclues `EXDATE`), expansion d'occurrences, `RRULE`, résolution des balises dynamiques (`{anniv}`, `{anniv_f}`, `{ans}`, `{origine}`, `{annee}`) avec protection `delta <= 0`. |
| `CGT_Cal_Event_Service` | `includes/class-cgt-cal-event-service.php` | Global | Conversions UTC/locale, requêtes paginées indexées + expansion d'occurrences, pont natif `cgt-wp-sondages` en cascade (`resolve_registration_dto`), plateau par mois, DTO unifié `get_event_dto()`. |
| `CGT_Cal_ICS_Service` | `includes/class-cgt-cal-ics-service.php` | Global | Interception `template_redirect` pour `?cgt_ics=event&id=X[&occurrence=YYYY-MM-DD]` et `?cgt_ics=feed[&type=slug]` au format RFC 5545 (`RRULE` + `EXDATE` ou `VEVENT` individuels si balises dynamiques). |
| `CGT_Cal_Frontend` | `includes/class-cgt-cal-frontend.php` | Global | Shortcodes `[cgt_calendar]` et `[cgt_upcoming_events]`, hooks `cgt-wp-theme`, surcharge `template_include`, chargement conditionnel CSS/JS (`defer`), `<dialog>` modale par `occurrence_id`. |
| `CGT_Cal_SEO` | `includes/class-cgt-cal-seo.php` | Global | Injection JSON-LD `https://schema.org` `@type: Event` dans `wp_head` et résolution des balises dynamiques dans `<title>` / `single_post_title`. |
| `CGT_Cal_Push_Service` | `includes/push/class-cgt-cal-push-service.php` | Global | Enregistrement/désactivation terminaux (`token_hash` SHA-256), planification `WP-Cron` (`cgt_cal_dispatch_push_job`), verrou transient 2 min, routage topics (`all` + slugs). |
| `CGT_Cal_Push_FCM` | `includes/push/class-cgt-cal-push-fcm.php` | Global | Authentification OAuth2 Google par JWT RS256 signé OpenSSL, cache transient 55 min, envoi HTTP v1 (`android.notification.channel_id = 'cgt_events'`), remontée `invalid_hashes`. |
| `CGT_Cal_Push_Webhook` | `includes/push/class-cgt-cal-push-webhook.php` | Global | Envoi JSON groupé vers relais souverain avec en-têtes `X-CGT-Event: push_dispatch` et `X-CGT-Signature: sha256=...`. |
| `CGT_Cal_REST_Events_Controller` | `includes/rest/class-cgt-cal-rest-events-controller.php` | Global | Contrôleur `WP_REST_Controller` pour `/manifest`, `/events`, `/events/sync`, `/events/{id}` (avec `?occurrence=` / `?occ=`), `/types`. |
| `CGT_Cal_REST_Push_Controller` | `includes/rest/class-cgt-cal-rest-push-controller.php` | Global | Contrôleur `WP_REST_Controller` pour `/push/register`, `/push/unregister`, `/push/send` + contrôle `X-CGT-App-Key` & rate-limit 30/10 min. |
| `CGT_Cal_Admin_List` | `includes/admin/class-cgt-cal-admin-list.php` | `is_admin()` | Vues rapides (*À venir*, *Passés*, *Avec inscriptions*), filtres type/public, colonnes triables via jointure `cgt_cal_index`, badges Sondages & Récurrence, action *Dupliquer* 1-clic. |
| `CGT_Cal_Admin_Metabox` | `includes/admin/class-cgt-cal-admin-metabox.php` | `is_admin()` | Métabox unifiée 6 sections : dates, récurrence + année d'origine + pilules + aperçu JS, lieux 1-clic, tract `wp.media`, pont Sondages 3 modes, Push mobile. |
| `CGT_Cal_Admin_Pages` | `includes/admin/class-cgt-cal-admin-pages.php` | `is_admin()` | Sous-menus `cgt-cal-push` (KPI + test Push + logs) et `cgt-cal-settings` (5 onglets + reconstruction index SQL). |

---

## 3. MODÈLE DE DONNÉES SQL & WORDPRESS

### 3.1 Schéma SQL complet des 3 tables personnalisées

Toutes les tables utilisent le jeu de caractères et l'interclassement WordPress (`$wpdb->get_charset_collate()`) et sont créées de façon idempotente par `dbDelta()` dans [`CGT_Cal_Activator::create_tables()`](../includes/class-cgt-cal-activator.php). L'ancienne table `cgt_cal_registrations` a été supprimée par migration SQL versionnée (`1.1.0`).

```mermaid
erDiagram
    wp_posts ||--o| cgt_cal_index : "post_id = ID (1:1 sur cgt_event)"
    wp_posts ||--o{ cgt_cal_push_logs : "event_id = ID (0 = annonce générale)"
    cgt_cal_push_devices {
        bigint id PK
        char64 token_hash UK
        varchar512 push_token
        varchar20 provider
        varchar20 platform
        varchar500 topics
        tinyint active
    }
```

#### Table 1 : `{$wpdb->prefix}cgt_cal_index` — Index temporel des évènements

Maintenue en temps réel par `CGT_Cal_Post_Type::sync_event_index()` sur `save_post_cgt_event`, `transition_post_status`, `trashed_post`, `before_delete_post`, `untrashed_post` et `cgt_sondages_campaign_saved`. Les évènements en statut `trash` ou `auto-draft` en sont supprimés.

| Colonne | Type SQL | Null | Défaut | Description |
| :--- | :--- | :--- | :--- | :--- |
| `post_id` | `bigint(20) unsigned` | `NOT NULL` | — | **PK.** ID du post WordPress (`post_type = 'cgt_event'`). |
| `start_utc` | `datetime` | `NOT NULL` | — | Date/heure de début convertie en UTC (`Y-m-d H:i:s`). |
| `end_utc` | `datetime` | `NOT NULL` | — | Date/heure de fin convertie en UTC (`>= start_utc`). |
| `is_all_day` | `tinyint(1) unsigned` | `NOT NULL` | `0` | `1` si évènement sur la journée entière, `0` sinon. |
| `is_recurring` | `tinyint(1) unsigned` | `NOT NULL` | `0` | `1` si l'évènement possède une règle de récurrence active, `0` sinon. |
| `recurrence_end_utc` | `datetime` | `NULL` | `NULL` | Date/heure limite UTC de la récurrence (`NULL` = récurrence sans fin). |
| `audience` | `varchar(20)` | `NOT NULL` | `'public'` | Public ciblé (`'public'` ou `'syndique'`). |
| `event_status` | `varchar(20)` | `NOT NULL` | `'scheduled'` | Statut (`'scheduled'`, `'postponed'`, `'cancelled'`). |
| `post_status` | `varchar(20)` | `NOT NULL` | `'publish'` | Statut WP du post (`'publish'`, `'future'`, `'draft'`, `'pending'`, `'private'`). |
| `registration_enabled` | `tinyint(1) unsigned` | `NOT NULL` | `0` | `1` si une inscription est résolue (campagne `cgt-wp-sondages` ou lien externe), `0` sinon. |
| `updated_utc` | `datetime` | `NOT NULL` | — | Horodatage UTC de dernière synchronisation de l'index (sert au delta sync). |

**Index :**
- `PRIMARY KEY (post_id)`
- `KEY idx_status_dates (post_status, start_utc, end_utc)`
- `KEY idx_recurring (post_status, is_recurring, recurrence_end_utc)`
- `KEY idx_updated (updated_utc)`

#### Table 2 : `{$wpdb->prefix}cgt_cal_push_devices` — Terminaux mobiles abonnés

| Colonne | Type SQL | Null | Défaut | Description |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `bigint(20) unsigned` | `NOT NULL` | `AUTO_INCREMENT` | **PK.** Identifiant interne du terminal. |
| `token_hash` | `char(64)` | `NOT NULL` | — | **UK.** Empreinte `hash('sha256', push_token)` (64 caractères hex). |
| `push_token` | `varchar(512)` | `NOT NULL` | — | Jeton brut FCM ou UnifiedPush/Webhook (16 à 512 caractères). |
| `provider` | `varchar(20)` | `NOT NULL` | `'fcm'` | Transport Push : `'fcm'` ou `'webhook'`. |
| `platform` | `varchar(20)` | `NOT NULL` | `'android'` | Plateforme cliente : `'android'`, `'kmp'` ou `'ios'`. |
| `topics` | `varchar(500)` | `NOT NULL` | `'all'` | Liste CSV des topics abonnés (`all` ou slugs `cgt_event_type`). |
| `app_version` | `varchar(40)` | `NOT NULL` | `''` | Version applicative déclarée (ex. `'1.0.0'`). |
| `active` | `tinyint(1) unsigned` | `NOT NULL` | `1` | `1` actif, `0` désabonné ou désactivé suite à `UNREGISTERED` FCM. |
| `created_utc` | `datetime` | `NOT NULL` | — | Horodatage UTC de première inscription. |
| `last_seen_utc` | `datetime` | `NOT NULL` | — | Horodatage UTC de dernière mise à jour ou désinscription. |

**Index :**
- `PRIMARY KEY (id)`
- `UNIQUE KEY uniq_token_hash (token_hash)`
- `KEY idx_active_provider (active, provider)`

#### Table 3 : `{$wpdb->prefix}cgt_cal_push_logs` — Journaux d'envoi Push

| Colonne | Type SQL | Null | Défaut | Description |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `bigint(20) unsigned` | `NOT NULL` | `AUTO_INCREMENT` | **PK.** Identifiant du lot d'envoi (`log_id`). |
| `event_id` | `bigint(20) unsigned` | `NOT NULL` | `0` | ID de l'évènement lié (`0` pour une annonce générale). |
| `notification_type` | `varchar(30)` | `NOT NULL` | `'new_event'` | Type : `'new_event'`, `'reminder'`, `'cancelled'`, `'announcement'`. |
| `title` | `varchar(255)` | `NOT NULL` | — | Titre final résolu envoyé aux terminaux. |
| `body` | `text` | `NOT NULL` | — | Corps du message envoyé aux terminaux. |
| `provider_summary` | `varchar(255)` | `NOT NULL` | `''` | Résumé exécution (ex. `'FCM:14/14 \| Webhook:OK(2)'`). |
| `recipients_count` | `int(10) unsigned` | `NOT NULL` | `0` | Nombre total d'envois réussis comptabilisés. |
| `status` | `varchar(20)` | `NOT NULL` | `'queued'` | État : `'queued'`, `'sent'`, `'partial'`, `'failed'`, `'skipped'`. |
| `created_utc` | `datetime` | `NOT NULL` | — | Horodatage UTC de mise en file. |
| `sent_utc` | `datetime` | `NULL` | `NULL` | Horodatage UTC de fin de traitement (`dispatch_log`). |

**Index :**
- `PRIMARY KEY (id)`
- `KEY idx_event_created (event_id, created_utc)`

---

### 3.2 Custom Post Type, Taxonomie & Métadonnées (`wp_posts` / `wp_postmeta` / `wp_termmeta`)

- **CPT :** `cgt_event` (slug réécriture : `/evenement/<slug>/`, `has_archive => false`, `show_in_rest => true`, `rest_base => 'cgt-events'`, `menu_position => 6`).
- **Taxonomie :** `cgt_event_type` (hiérarchique, slug réécriture : `/type-evenement/<slug>/`, `show_in_rest => true`).
  - **Term meta :** `_cgt_cal_type_color` (couleur hexadécimale, défaut `'#d20012'`).
  - **7 termes seedés à l'activation** *(uniquement si la taxonomie est vide)* : `greve-manifestation` (`#d20012`), `assemblee-generale` (`#a8000e`), `reunion-syndicale` (`#1e3a8a`), `formation-syndicale` (`#0f766e`), `action-rassemblement` (`#b91c1c`), `convivialite-repas` (`#b45309`), `congres-instance` (`#334155`).

#### Les 25 clés `post_meta` déclarées sur `cgt_event` (`register_post_meta` REST)

Toutes les métadonnées ci-dessous ont `single => true`, `show_in_rest => true`, et `auth_callback` restreint à `current_user_can('edit_posts')` ([`CGT_Cal_Post_Type::register_meta_fields()`](../includes/class-cgt-cal-post-type.php#L126-L186)) :

| Clé `post_meta` | Type REST | Assainissement | Format / Valeurs |
| :--- | :--- | :--- | :--- |
| `_cgt_cal_start` | `string` | `sanitize_text_field` | Date/heure locale `Y-m-d H:i:s` (ex. `'2026-11-26 10:30:00'`). |
| `_cgt_cal_end` | `string` | `sanitize_text_field` | Date/heure locale `Y-m-d H:i:s` (`23:59:59` si journée entière). |
| `_cgt_cal_is_all_day` | `integer` | `absint` | `0` ou `1`. |
| `_cgt_cal_audience` | `string` | `sanitize_text_field` | `'public'` (défaut) ou `'syndique'` (badge purement informatif). |
| `_cgt_cal_status` | `string` | `sanitize_text_field` | `'scheduled'` (défaut), `'postponed'`, `'cancelled'`. |
| `_cgt_cal_recurrence_freq` | `string` | `sanitize_text_field` | `'none'` (défaut), `'weekly'`, `'monthly'`, `'yearly'`. |
| `_cgt_cal_recurrence_interval` | `integer` | `absint` | Intervalle de répétition (`1..99`, défaut `1`). |
| `_cgt_cal_recurrence_until` | `string` | `sanitize_text_field` | Date de fin de récurrence optionnelle `YYYY-MM-DD` (ou `''`). |
| `_cgt_cal_recurrence_count` | `integer` | `absint` | Nombre maximal d'occurrences (`0..500`, `0` = illimité ; ignoré si `_cgt_cal_recurrence_until` est renseigné). |
| `_cgt_cal_recurrence_exdates` | `string` | `sanitize_text_field` | Dates exclues (`EXDATE`) au format `YYYY-MM-DD` séparées par virgules (ex. `'2026-07-14, 2026-08-15'`). |
| `_cgt_cal_origin_year` | `integer` | `absint` | Année d'origine sur 4 chiffres (`1000..2999`, optionnel ; fallback sur l'année de début). |
| `_cgt_cal_location_name` | `string` | `sanitize_text_field` | Nom court du lieu (ex. `'Allées de Villote'`). |
| `_cgt_cal_location_address` | `string` | `sanitize_text_field` | Adresse postale complète. |
| `_cgt_cal_location_map_url` | `string` | `sanitize_text_field` *(métabox : `esc_url_raw`)* | URL OpenStreetMap / carte. |
| `_cgt_cal_attachment_enabled` | `integer` | `absint` | `0` ou `1`. |
| `_cgt_cal_attachment_type` | `string` | `sanitize_text_field` | `'file'` ou `'url'`. |
| `_cgt_cal_attachment_file_id` | `integer` | `absint` | ID pièce jointe Médiathèque WordPress (`0` si aucun). |
| `_cgt_cal_attachment_url` | `string` | `sanitize_text_field` *(métabox : `esc_url_raw`)* | URL externe si `_cgt_cal_attachment_type === 'url'`. |
| `_cgt_cal_attachment_label` | `string` | `sanitize_text_field` | Libellé du bouton/encart document joint. |
| `_cgt_cal_reg_mode` | `string` | `sanitize_text_field` | `'auto'` (défaut, pont `cgt-wp-sondages`), `'external'` ou `'none'`. |
| `_cgt_cal_reg_campaign_id` | `integer` | `absint` | ID de campagne ouverte `cgt-wp-sondages` sélectionnée en lecture seule (`0` = détection auto uniquement). |
| `_cgt_cal_reg_external_url` | `string` | `sanitize_text_field` *(métabox : `esc_url_raw`)* | URL externe ou `mailto:`/`tel:` si mode `'external'`. |
| `_cgt_cal_reg_label` | `string` | `sanitize_text_field` | Texte du bouton d'inscription externe. |
| `_cgt_cal_push_on_publish` | `integer` | `absint` | `0` ou `1` (remis à `0` après déclenchement à la publication). |
| `_cgt_cal_push_last_sent` | `string` | `sanitize_text_field` | Horodatage UTC `Y-m-d H:i:s` du dernier envoi Push pour cet évènement. |

---

### 3.3 Options `wp_options` et Transients

#### Options `wp_options`

| Option | `autoload` | Contenu / Rôle |
| :--- | :--- | :--- |
| `cgt_cal_settings` | `true` | Réglages généraux du calendrier (affichage, accueil, lieux favoris, réglages Push non secrets). |
| `cgt_cal_db_version` | `true` | Chaîne de version du schéma SQL (`'1.1.0'`). |
| `cgt_cal_last_changed` | `true` | Horodatage `(string) microtime(true)` incrémenté à chaque mutation ; sert de sel d'invalidation de cache et de champ `events_generation` REST. |
| `cgt_cal_push_secrets` | `false` | Secrets sensibles : `fcm_service_account_json`, `webhook_secret`, `mobile_app_key`. |
| `cgt_cal_deleted_events` | `false` | Dictionnaire `[post_id => utc_datetime]` des évènements mis à la corbeille, supprimés ou dépubliés (rétention glissante de **90 jours**). |
| `cgt_cal_github_last_check` | `false` | État du dernier contrôle GitHub Releases (`checked_at`, `remote_version`, `tag_name`, `package_url`, `release_url`, `asset_used`, `error`). |

#### Transients

| Clé Transient | TTL | Emplacement | Rôle |
| :--- | :--- | :--- | :--- |
| `cgt_cal_q_<md5>` | 10 min | `CGT_Cal_Event_Service::query_events()` | Cache de requête paginée (clé incluant `args`, `cgt_cal_last_changed` et `gmdate('Y-m-d H:i')`). Désactivé si `search` ou `updated_since` est non vide. |
| `cgt_cal_rl_push_<24 hex>` | 10 min | `CGT_Cal_REST_Push_Controller` | Compteur anti-spam par `ip_hash` pour `/push/register` et `/push/unregister` (seuil : `30`). |
| `cgt_cal_push_lock_<log_id>` | 2 min | `CGT_Cal_Push_Service::dispatch_log()` | Verrou d'idempotence empêchant le double envoi d'un même `log_id`. |
| `cgt_cal_push_topics_<log_id>` | 1 h | `CGT_Cal_Push_Service::queue_custom_notification()` | Topics cibles pour les notifications sans `event_id` (`event_id = 0`). |
| `cgt_cal_fcm_oauth_token` | 55 min | `CGT_Cal_Push_FCM::get_access_token()` | Jeton Bearer OAuth2 Google obtenu via assertion JWT RS256. |
| `cgt_cal_github_release` | 6 h | `CGT_Cal_GitHub_Updater` | Métadonnées JSON normalisées de la dernière Release GitHub. |
| `cgt_cal_github_release_error` | 15–120 min | `CGT_Cal_GitHub_Updater` | Cache négatif en cas d'erreur réseau, 404 ou rate-limit GitHub (`x-ratelimit-reset`). |

---

## 4. SCHÉMAS JSON EXACTS & EXEMPLES RÉELS

### 4.1 `EventDto` complet (`CGT_Cal_Event_Service::get_event_dto()`)

Ce schéma est l'unique contrat de sortie utilisé par les gabarits front (`render_compact_card()`, `event-vignette.php`), le JSON-LD SEO, l'export `.ics` et les routes REST `/events`, `/events/{id}` et `/events/sync`.

```json
{
  "id": 145,
  "slug": "greve-interprofessionnelle-foix",
  "url": "https://cgt-fha.fr/evenement/greve-interprofessionnelle-foix/",
  "ics_url": "https://cgt-fha.fr/?cgt_ics=event&id=145",
  "title": "Grève et manifestation interprofessionnelle",
  "excerpt": "Rassemblement unitaire dès 10h30 aux Allées de Villote à Foix…",
  "description_html": "<p>Rassemblement unitaire pour nos salaires et services publics.</p>\n",
  "description_plain": "Rassemblement unitaire pour nos salaires et services publics.",
  "start_local": "2026-11-26 10:30:00",
  "end_local": "2026-11-26 13:00:00",
  "start_iso": "2026-11-26T10:30:00+01:00",
  "end_iso": "2026-11-26T13:00:00+01:00",
  "start_utc": "2026-11-26T09:30:00Z",
  "end_utc": "2026-11-26T12:00:00Z",
  "timezone": "Europe/Paris",
  "is_all_day": false,
  "formatted_date_box": {
    "day_number": "26",
    "month_short": "NOV.",
    "weekday": "Jeudi",
    "date_label": "Jeudi 26 novembre 2026",
    "card_date": "26 novembre",
    "time_label": "10h30 – 13h00",
    "compact_label": "26 novembre • 10h30 – 13h00"
  },
  "status": {
    "code": "scheduled",
    "label": "Maintenu"
  },
  "audience": {
    "code": "public",
    "label": "Public"
  },
  "types": [
    {
      "id": 12,
      "slug": "greve-manifestation",
      "name": "Grève / Manifestation",
      "color": "#d20012"
    }
  ],
  "cover_image": {
    "url": "https://cgt-fha.fr/wp-content/uploads/2026/11/manif-foix.jpg",
    "has_image": true,
    "fallback_color": "#d20012"
  },
  "location": {
    "name": "Allées de Villote",
    "address": "Allées de Villote, 09000 Foix",
    "map_url": "https://www.openstreetmap.org/search?query=Allees+de+Villote+Foix"
  },
  "attachment": {
    "type": "file",
    "url": "https://cgt-fha.fr/wp-content/uploads/2026/11/tract-26-nov.pdf",
    "label": "Télécharger le tract d'appel (PDF)",
    "filename": "tract-26-nov.pdf",
    "mime_type": "application/pdf",
    "size_bytes": 245120,
    "size_human": "239 Ko"
  },
  "registration": {
    "enabled": true,
    "source": "cgt-wp-sondages",
    "mode": "external",
    "external_url": "https://cgt-fha.fr/repondre/bus-manif-foix/",
    "registration_url": "https://cgt-fha.fr/repondre/bus-manif-foix/",
    "label": "S'inscrire",
    "max_seats": 55,
    "registered_count": 41,
    "remaining_seats": 14,
    "allow_waitlist": true,
    "is_open": true,
    "deadline_local": "2026-11-25 18:00:00",
    "deadline_utc": "2026-11-25T17:00:00Z",
    "campaign_id": 7,
    "campaign_slug": "bus-manif-foix",
    "campaign_title": "Réservation bus — Mobilisation unitaire",
    "campaign_mode": "inscription"
  },
  "recurrence": {
    "is_recurring": false,
    "freq": "none",
    "interval": 1,
    "until": "",
    "count": 0,
    "exdates": [],
    "origin_year": 2026,
    "occurrence_date": "2026-11-26",
    "occurrence_id": "145-20261126",
    "has_dynamic_tags": false
  },
  "updated_utc": "2026-11-19T21:40:00Z"
}
```

#### Variantes exactes de `attachment` et `registration`

- **`attachment === null`** si `_cgt_cal_attachment_enabled` est vide, si le fichier médiathèque n'existe plus ou si l'URL externe est vide.
- **`attachment` en mode `url` :**
  ```json
  {
    "type": "url",
    "url": "https://cgt-fha.fr/tract-26-novembre/",
    "label": "Lire l'appel complet",
    "filename": "",
    "mime_type": "text/html",
    "size_bytes": 0,
    "size_human": ""
  }
  ```
- **`registration === null`** si `_cgt_cal_reg_mode === 'none'`, ou si aucune campagne `cgt-wp-sondages` ni URL externe n'est configurée.
- **`registration` en mode lien externe libre (`source === "external"`) :**
  ```json
  {
    "enabled": true,
    "source": "external",
    "mode": "external",
    "external_url": "https://cgt-fha.fr/inscription/",
    "registration_url": "https://cgt-fha.fr/inscription/",
    "label": "S'inscrire à l'évènement",
    "max_seats": 0,
    "registered_count": 0,
    "remaining_seats": null,
    "allow_waitlist": false,
    "is_open": true,
    "deadline_local": "",
    "deadline_utc": ""
  }
  ```

### 4.2 Options sérialisées (`cgt_cal_settings`, `cgt_cal_push_secrets`, `cgt_cal_deleted_events`)

#### `cgt_cal_settings` (exemple complet des valeurs par défaut)

```json
{
  "calendar_page_id": 42,
  "calendar_page_slug": "calendrier",
  "months_to_display": 3,
  "home_inject_enabled": 1,
  "home_section_title": "PROCHAINS RENDEZ-VOUS & MOBILISATIONS",
  "home_events_count": 3,
  "default_view": "columns",
  "show_past_toggle": 1,
  "enable_ics_feed": 1,
  "preset_locations": [
    {
      "name": "Espace Sabart — UL CGT",
      "address": "10 Avenue de l'Ayroule, 09400 Tarascon-sur-Ariège",
      "map_url": "https://www.openstreetmap.org/search?query=10+Avenue+de+l%27Ayroule+09400+Tarascon-sur-Ariege"
    },
    {
      "name": "Bourse du Travail / UL CGT Foix",
      "address": "09000 Foix",
      "map_url": "https://www.openstreetmap.org/search?query=Foix+09000"
    },
    {
      "name": "Allées de Villote",
      "address": "Allées de Villote, 09000 Foix",
      "map_url": "https://www.openstreetmap.org/search?query=Allees+de+Villote+Foix"
    },
    {
      "name": "Préfecture de l'Ariège",
      "address": "2 Rue de la Préfecture, 09000 Foix",
      "map_url": "https://www.openstreetmap.org/search?query=Prefecture+de+l%27Ariege+Foix"
    }
  ],
  "push_enabled": 0,
  "push_fcm_enabled": 0,
  "push_webhook_enabled": 0,
  "push_webhook_url": "",
  "push_default_title_tpl": "CGT FHA : {title}",
  "push_default_body_tpl": "{date} — {location}",
  "mobile_api_require_key": 0,
  "delete_data_on_uninstall": 0
}
```

#### `cgt_cal_push_secrets` *(autoload = false)*

```json
{
  "fcm_service_account_json": "{\"type\":\"service_account\",\"project_id\":\"cgt-fha-mobile\",\"client_email\":\"firebase-adminsdk@cgt-fha-mobile.iam.gserviceaccount.com\",\"private_key\":\"-----BEGIN PRIVATE KEY-----\\n...\\n-----END PRIVATE KEY-----\\n\"}",
  "webhook_secret": "secret-hmac-sha256-hex-ou-chaine-aleatoire",
  "mobile_app_key": "cle-applicative-partagee-avec-app-mobile"
}
```
> **Validation FCM à l'enregistrement (`CGT_Cal_Settings::save_secrets()`) :** le JSON collé n'est enregistré que s'il contient simultanément les clés non vides `client_email`, `private_key` et `project_id`.

#### `cgt_cal_deleted_events` *(autoload = false)*

```json
{
  "98": "2026-11-18 16:12:04",
  "102": "2026-11-19 08:45:30"
}
```

### 4.3 Payloads Push sortants (FCM HTTP v1 & Webhook HMAC)

#### Enveloppe FCM HTTP v1 (`POST https://fcm.googleapis.com/v1/projects/{project_id}/messages:send`)

```json
{
  "message": {
    "token": "fcm_token_du_terminal_mobile...",
    "notification": {
      "title": "CGT FHA : Grève et manifestation interprofessionnelle",
      "body": "26 novembre • 10h30 – 13h00 — Allées de Villote"
    },
    "data": {
      "event_id": "145",
      "notification_type": "new_event",
      "slug": "greve-interprofessionnelle-foix",
      "url": "https://cgt-fha.fr/evenement/greve-interprofessionnelle-foix/",
      "start_utc": "2026-11-26T09:30:00Z",
      "audience": "public"
    },
    "android": {
      "priority": "high",
      "notification": {
        "channel_id": "cgt_events",
        "color": "#d20012"
      }
    }
  }
}
```

#### Enveloppe Webhook JSON signé (`CGT_Cal_Push_Webhook::send_batch()`)

En-têtes HTTP : `Content-Type: application/json; charset=utf-8`, `X-CGT-Event: push_dispatch`, et `X-CGT-Signature: sha256=<hash_hmac('sha256', $body_json, $webhook_secret)>` (si `webhook_secret` est non vide).

```json
{
  "log_id": 12,
  "type": "new_event",
  "timestamp_utc": "2026-11-19T22:15:05Z",
  "site_url": "https://cgt-fha.fr/",
  "notification": {
    "title": "CGT FHA : Grève et manifestation interprofessionnelle",
    "body": "26 novembre • 10h30 – 13h00 — Allées de Villote"
  },
  "event": {
    "event_id": "145",
    "notification_type": "new_event",
    "slug": "greve-interprofessionnelle-foix",
    "url": "https://cgt-fha.fr/evenement/greve-interprofessionnelle-foix/",
    "start_utc": "2026-11-26T09:30:00Z",
    "audience": "public"
  },
  "recipients": [
    {
      "push_token": "https://ntfy.cgt-fha.fr/up-abc123...",
      "platform": "kmp",
      "topics": ["all", "greve-manifestation"],
      "app_version": "1.0.0"
    }
  ]
}
```

---

## 5. DIAGRAMMES DE SÉQUENCE & CYCLES DE VIE TECHNIQUES

### 5.1 Indexation SQL, Cache versionné & Delta Sync

```mermaid
sequenceDiagram
    participant Admin as Éditeur WordPress
    participant Metabox as CGT_Cal_Admin_Metabox
    participant CPT as CGT_Cal_Post_Type
    participant DB as SQL (wp_posts + cgt_cal_index)
    participant Opts as wp_options (last_changed / deleted_events)

    Admin->>Metabox: Enregistre un cgt_event
    Metabox->>DB: save_post_cgt_event (prio 10) -> update_post_meta()
    Metabox-->>CPT: (si publish & push demandé) -> queue_event_notification()
    CPT->>CPT: on_save_event() (prio 20)
    CPT->>CPT: sync_event_index($post_id)
    CPT->>DB: REPLACE INTO cgt_cal_index (start_utc, end_utc, updated_utc...)
    alt post_status === 'publish'
        CPT->>Opts: unmark_deleted_event($post_id)
    else trash ou dépublication depuis publish
        CPT->>Opts: mark_deleted_event($post_id) (purge > 90 jours)
    end
    CPT->>Opts: bump_cache_generation() -> microtime(true)
    Note over Opts: Tous les transients cgt_cal_q_* deviennent obsolètes instantanément
```

### 5.2 Résolution en cascade du pont d'inscription (`cgt-wp-sondages` / externe)

```mermaid
sequenceDiagram
    participant Caller as Vignette / Single / REST / Admin
    participant Service as CGT_Cal_Event_Service::resolve_registration_dto()
    participant Filter as Filtre cgt_calendar_event_registration
    participant Sondages as cgt_sondages_get_open_campaigns()
    participant Meta as wp_postmeta (_cgt_cal_reg_*)

    Caller->>Service: resolve_registration_dto($post_id)
    Service->>Meta: Lit _cgt_cal_reg_mode
    alt mode === 'none'
        Service-->>Caller: null
    else mode === 'auto'
        Service->>Filter: apply_filters('cgt_calendar_event_registration', null, $post_id)
        alt Campagne liée détectée (Priorité 1)
            Filter-->>Service: DTO cgt-wp-sondages
            Service-->>Caller: DTO normalisé (source='cgt-wp-sondages')
        else Priorité 2 : _cgt_cal_reg_campaign_id > 0
            Service->>Sondages: Lecture seule (cache par requête)
            alt Campagne ouverte trouvée
                Sondages-->>Service: Campagne ouverte
                Service-->>Caller: DTO normalisé (source='cgt-wp-sondages')
            else Priorité 3 : fallback _cgt_cal_reg_external_url
                Service-->>Caller: DTO externe ou null
            end
        end
    else mode === 'external'
        Service->>Meta: Lit _cgt_cal_reg_external_url & _cgt_cal_reg_label
        Service-->>Caller: DTO externe (source='external') ou null
    end
```

### 5.3 Cycle de vie des jetons Push SHA-256 & Pipeline asynchrone WP-Cron

```mermaid
sequenceDiagram
    participant App as App Mobile (Android / KMP)
    participant Rest as CGT_Cal_REST_Push_Controller
    participant Push as CGT_Cal_Push_Service
    participant DB as SQL push_devices & push_logs
    participant Cron as WP-Cron (cgt_cal_dispatch_push_job)
    participant FCM as CGT_Cal_Push_FCM (OpenSSL)
    participant WH as CGT_Cal_Push_Webhook

    App->>Rest: POST /push/register (+ X-CGT-App-Key si requise)
    Rest->>Rest: check_mobile_client_permission() (403 clé / 429 >= 30 req/10 min)
    Rest->>Push: register_device($params)
    Push->>Push: token_hash = hash('sha256', push_token)
    Push->>DB: SELECT id FROM cgt_cal_push_devices WHERE token_hash = %s
    alt Terminal existant
        Push->>DB: UPDATE push_devices SET active=1, topics=..., last_seen_utc=NOW
    else Nouveau terminal
        Push->>DB: INSERT INTO push_devices (token_hash UNIQUE, push_token, active=1...)
    end
    Rest-->>App: 200 OK { registered: true, device_id, topics }

    Note over Push,Cron: Publication évènement ou POST /push/send
    Push->>DB: INSERT INTO push_logs (status='queued')
    Push->>Cron: wp_schedule_single_event(time()+2, 'cgt_cal_dispatch_push_job', [$log_id])
    Cron->>Push: dispatch_log($log_id)
    Push->>Push: Verrou transient cgt_cal_push_lock_{$log_id} (TTL 120s)
    Push->>DB: SELECT active=1 FROM cgt_cal_push_devices + filtre topics ('all' ou slug)
    opt FCM configuré
        Push->>FCM: send_to_tokens() (OAuth2 JWT RS256 en cache 55 min)
        FCM-->>Push: sent, failed, invalid_hashes (UNREGISTERED)
        opt invalid_hashes non vide
            Push->>DB: UPDATE push_devices SET active=0 WHERE token_hash IN (...)
        end
    end
    opt Webhook configuré
        Push->>WH: send_batch() + X-CGT-Signature: sha256=HMAC
    end
    Push->>DB: UPDATE push_logs SET status='sent'|'partial'|'failed', sent_utc=NOW
    Push->>Push: Libère transient cgt_cal_push_lock_{$log_id}
```
