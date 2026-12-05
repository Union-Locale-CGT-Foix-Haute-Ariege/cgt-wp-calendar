# AGENTS.md — RÉFÉRENTIEL TECHNIQUE : EXTENSION `cgt-wp-calendar`

**Projet :** Agenda militant de l'Union Locale CGT Foix Haute-Ariège (`https://cgt-fha.fr/`)
**Dépôt GitHub officiel :** `https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar.git`
**Thème compagnon :** `cgt-wp-theme` (`https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-theme.git`)
**Documentation technique standardisée (`docs/`) :**
- [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) — Carte fichiers/classes, schéma SQL 3 tables, schémas JSON & diagrammes
- [docs/HOOKS_AND_FILTERS.md](docs/HOOKS_AND_FILTERS.md) — Hooks, filtres, endpoints `admin-post`, WP-Cron & API PHP publique
- [docs/API_REST_CONTRACT.md](docs/API_REST_CONTRACT.md) — Contrat REST complet `/wp-json/cgt-calendar/v1/*` & DTOs Kotlin
- [docs/INTEGRATIONS_GUIDE.md](docs/INTEGRATIONS_GUIDE.md) — Interconnexion `cgt-wp-theme`, `cgt-wp-sondages`, `cgt-wp-mailer`, `cgt-mobile-app`, Nextcloud Talk
- [docs/EVOLUTION_GUIDE.md](docs/EVOLUTION_GUIDE.md) — Ajout de champs/exports/connecteurs, migrations SQL & checklist release
- [docs/MOBILE_API_AND_PUSH.md](docs/MOBILE_API_AND_PUSH.md) — Synthèse Mobile & Push (complétée par `API_REST_CONTRACT.md`)

---

## 1. PHILOSOPHIE TECHNIQUE & INTERDICTIONS STRICTES

1. **Zéro étape de compilation (No-Build) :**
   - L'archive `cgt-wp-calendar.zip` attachée aux **GitHub Releases** doit être **100 % prête à l'emploi** sans exécuter `npm`, `webpack` ou `composer install`.
   - Ne jamais introduire de pipeline React/JSX compilé ni de dépendances externes `vendor/` obligatoires.
2. **Souveraineté & Performance (RGPD) :**
   - **Zéro jQuery**, **zéro CDN externe**, **zéro Google Fonts**. Uniquement PHP 8.0+ typé, CSS moderne natif (héritant les variables de `cgt-wp-theme` avec valeurs de repli) et JS Vanilla ES6 (`defer`).
   - Les assets CSS/JS front (`assets/css/frontend.css`, `assets/js/frontend.js`) et admin (`assets/css/admin.css`, `assets/js/admin.js`) ne doivent être chargés **que** sur les pages où le calendrier ou un évènement est présent.
3. **Préservation stricte des données :**
   - Lire les réglages via `CGT_Cal_Settings::get_all()` (`wp_parse_args`).
   - Ne jamais écraser les évènements, inscriptions, terminaux Push ou réglages lors des mises à jour ou désactivations.
   - `uninstall.php` conserve les données par défaut sauf si `delete_data_on_uninstall === 1`.
4. **Périmètre fonctionnel :**
   - Moteur de récurrence léger intégré (`CGT_Cal_Recurrence` : `none`, `weekly`, `monthly`, `yearly`, intervalle, fin optionnelle par date `until` ou nombre `count`, dates exclues `EXDATE`) + balises d'anniversaire dynamiques (`{anniv}`, `{anniv_f}`, `{ans}`, `{origine}`, `{annee}`) avec champ `_cgt_cal_origin_year`.
   - Aucun module d'inscription interne : les inscriptions avancées sont déléguées nativement à `cgt-wp-sondages` (lecture seule / filtre `cgt_calendar_event_registration`, sans dépendance bloquante) ou à un lien externe libre.
   - Le champ `_cgt_cal_audience` (`public` | `syndique`) est **purement informatif** : tous les évènements publiés restent visibles publiquement sur le site et dans l'API REST.

---

## 2. ARCHITECTURE & CONTRAT DE DONNÉES

### Couche Service partagée (Anti-dérive)
Toute logique métier est centralisée dans `includes/` et partagée à l'identique par les gabarits front, l'admin et les contrôleurs REST (sans jamais appeler `rest_do_request()` en interne) :
- `CGT_Cal_Recurrence` : récurrence légère (`weekly`/`monthly`/`yearly`, fin par date ou nombre, `EXDATE`), expansion d'occurrences à la volée dans une fenêtre, génération `RRULE`/`EXDATE`, et résolution des balises dynamiques (`{anniv}`, `{anniv_f}`, `{ans}`, `{origine}`, `{annee}`) avec protection `delta <= 0`.
- `CGT_Cal_Event_Service` : conversion timezone site <-> UTC, requêtes rapides sur `cgt_cal_index`, expansion d'occurrences, pont natif `cgt-wp-sondages` en cascade (`cgt_calendar_event_registration` → `cgt_sondages_get_open_campaigns()` → lien externe), cache Transient versionné par `cgt_cal_last_changed`, DTO normalisé unique.
- `CGT_Cal_ICS_Service` : génération RFC 5545 (`?cgt_ics=event&id=X[&occurrence=YYYY-MM-DD]` et `?cgt_ics=feed`) avec `RRULE`/`EXDATE` ou `VEVENT` individuels si balises dynamiques.
- `CGT_Cal_Push_Service` : file asynchrone `WP-Cron` (`cgt_cal_dispatch_push_job`) avec verrou d'idempotence Transient, routage vers `CGT_Cal_Push_FCM` (JWT RS256 natif OpenSSL) et/ou `CGT_Cal_Push_Webhook` (signature `X-CGT-Signature: sha256=...`).

### Tables SQL personnalisées (`CGT_Cal_Activator`)
1. `{$wpdb->prefix}cgt_cal_index` : index temporel des évènements (`post_id`, `start_utc`, `end_utc`, `is_all_day`, `is_recurring`, `recurrence_end_utc`, `audience`, `event_status`, `post_status`, `registration_enabled`, `updated_utc`).
2. `{$wpdb->prefix}cgt_cal_push_devices` : terminaux mobiles (`id`, `token_hash` UNIQUE SHA-256, `push_token`, `provider`, `platform`, `topics`, `app_version`, `active`, `created_utc`, `last_seen_utc`).
3. `{$wpdb->prefix}cgt_cal_push_logs` : journaux d'envoi Push (`id`, `event_id`, `notification_type`, `title`, `body`, `provider_summary`, `recipients_count`, `status`, `created_utc`, `sent_utc`).

### Clés post-meta sur `cgt_event` (taxonomie `cgt_event_type`)
- Dates & statut : `_cgt_cal_start`, `_cgt_cal_end`, `_cgt_cal_is_all_day`, `_cgt_cal_audience`, `_cgt_cal_status`
- Récurrence & anniversaire : `_cgt_cal_recurrence_freq`, `_cgt_cal_recurrence_interval`, `_cgt_cal_recurrence_until`, `_cgt_cal_recurrence_count`, `_cgt_cal_recurrence_exdates`, `_cgt_cal_origin_year`
- Lieu : `_cgt_cal_location_name`, `_cgt_cal_location_address`, `_cgt_cal_location_map_url`
- Document/lien : `_cgt_cal_attachment_enabled`, `_cgt_cal_attachment_type`, `_cgt_cal_attachment_file_id`, `_cgt_cal_attachment_url`, `_cgt_cal_attachment_label`
- Inscription (pont `cgt-wp-sondages` / externe) : `_cgt_cal_reg_mode` (`auto`|`external`|`none`), `_cgt_cal_reg_campaign_id`, `_cgt_cal_reg_external_url`, `_cgt_cal_reg_label`
- Push : `_cgt_cal_push_on_publish`, `_cgt_cal_push_last_sent`

---

## 3. INTÉGRATION AVEC `cgt-wp-theme`

- Hook d'accueil : `cgt_fha_after_local_news` -> `CGT_Cal_Frontend::render_home_agenda_section()` (aligné sur `1040px` comme `.cgt-news-grid`).
- Hook de page : `cgt_fha_after_page_content` et filtre `template_include` (remplace `.cgt-container--narrow` `860px` par `.cgt-container` `1160px` sur la page `/calendrier/` et fournit `templates/single-event.php` pour `/evenement/<slug>/`).
- Menu actif : `nav_menu_css_class` ajoute `current-menu-ancestor` sur l'entrée Calendrier lors de la consultation d'un évènement.
- Vignette partagée : `templates/partials/event-vignette.php` est pré-rendue dans des balises `<template id="cgt-cal-vignette-{id}">` pour ouverture instantanée en `<dialog>` modale et rendue directement sur `single-event.php`.

---

## 4. RÈGLES DE SÉCURITÉ & QUALITÉ WORDPRESS

- Chaque fichier PHP commence par `if ( ! defined( 'ABSPATH' ) ) { exit; }` (`WP_UNINSTALL_PLUGIN` dans `uninstall.php`).
- Toutes les requêtes SQL dynamiques passent par `$wpdb->prepare()`.
- Toutes les routes REST déclarent explicitement `permission_callback`, `sanitize_callback` et `validate_callback`.
- Toutes les mutations admin vérifient à la fois `current_user_can(...)` ET `check_admin_referer(...)` / `wp_verify_nonce(...)`.
- Toutes les sorties HTML sont échappées selon leur contexte (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`).
- Options sensibles (`cgt_cal_push_secrets`, `cgt_cal_deleted_events`) stockées avec `autoload = false`.

---

## 5. PROCÉDURE DE MISE À JOUR GITHUB RELEASES

1. Ne jamais mettre de chemins serveur en dur (VPS cible : `/var/www/fastuser/data/www/cgt-fha.fr/wp-content/plugins/cgt-wp-calendar/`).
2. À chaque publication : mettre à jour `Version:` + `CGT_CAL_VERSION` dans `cgt-wp-calendar.php` (`Update URI: https://github.com/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar`) et `Stable tag:` + `== Changelog ==` dans `readme.txt`, pousser sur `github main`, générer l'archive `dist/cgt-wp-calendar.zip` avec chemins POSIX `/` (dossier parent `cgt-wp-calendar/`, sans `.git/`, `docs/`, `AGENTS.md`, `dist/`), puis publier la GitHub Release `vX.Y.Z` avec l'asset `cgt-wp-calendar.zip`.
3. `CGT_Cal_GitHub_Updater` (`includes/class-cgt-cal-github-updater.php`) interroge `releases/latest` (cache transient 6 h, gestion rate-limit), branche `update_plugins_github.com` (filtré strictement sur `CGT_CAL_BASENAME`), `pre_set_site_transient_update_plugins`, `site_transient_update_plugins` (lecture cache seule), `plugins_api` (notes de version GitHub), `load-update-core.php` (contournement du verrou 60 s sur `force-check`), `upgrader_source_selection` et la vérification manuelle sécurisée via `admin-post.php`.
