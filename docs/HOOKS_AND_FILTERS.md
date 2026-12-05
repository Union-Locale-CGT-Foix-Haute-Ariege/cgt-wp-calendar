# HOOKS, FILTRES & API PHP INTERNE — `cgt-wp-calendar`

> **Version documentée :** `1.1.0` • **Préfixe interne :** `cgt_cal_` / `CGT_Cal_`  
> Ce document recense l'intégralité des hooks consommés ou utilisables, des actions AJAX/`admin-post`, des tâches `WP-Cron`, et des fonctions/méthodes PHP publiques disponibles pour l'écosystème UL CGT (`cgt-wp-theme`, `cgt-wp-sondages`, `cgt-wp-mailer`, passerelles d'alertes).

---

## 1. ACTIONS (`do_action`) & FILTRES (`apply_filters`) EN v1.1.0

### 1.1 Filtres propres émis par `cgt-wp-calendar`

| Hook appelé | Fichier | Signature / Payload |
| :--- | :--- | :--- |
| `apply_filters( 'cgt_calendar_event_registration', null, $post_id )` | `includes/class-cgt-cal-event-service.php` & `includes/admin/class-cgt-cal-admin-metabox.php` | Pont natif consommé par `cgt-wp-sondages` (`CGT_Sondages_Calendar_Bridge`) pour injecter en priorité 1 le DTO d'inscription d'une campagne liée à `$post_id`. |
| `apply_filters( 'cgt_cal_ics_expansion_window', $window, $freq, $anchor )` | `includes/class-cgt-cal-recurrence.php` | Permet d'ajuster la fenêtre d'expansion (`start`, `end`, `max`) des `VEVENT` individuels `.ics` pour les évènements récurrents utilisant des balises d'anniversaire dynamiques. |
| `apply_filters( 'the_content', $resolved_raw_content )` | `includes/class-cgt-cal-event-service.php` | Formate le contenu éditorial (après résolution des balises dynamiques) pour `EventDto['description_html']`. |
| `apply_filters( 'the_content', $raw_content )` | `templates/page-calendar.php` | Formate le texte introductif éventuel de la page `/calendrier/` (après `strip_shortcodes()`). |

### 1.2 Hooks WordPress natifs exploitables par les autres extensions

En attendant d'éventuels hooks dédiés `cgt_cal_*`, toute extension sœur (`cgt-wp-sondages`, `cgt-wp-mailer`, mu-plugin UL) peut s'interconnecter proprement via les hooks natifs WordPress suivants :

| Hook natif WordPress | Priorité recommandée | Usage principal |
| :--- | :--- | :--- |
| `save_post_cgt_event` | `25` *(après `save_meta` à 10 et `on_save_event` à 20)* | Réagir après enregistrement complet des métas et de `cgt_cal_index`. |
| `transition_post_status` | `25` *(après `on_transition_status` à 20)* | Déclencher une alerte (Nextcloud Talk, newsletter) lors de la 1re publication d'un `cgt_event`. |
| `trashed_post` / `before_delete_post` / `untrashed_post` | `25` | Synchroniser une table liée (ex. campagne `cgt-wp-sondages`) lors de la suppression/restauration. |
| `rest_post_dispatch` | `10` | Enrichir la réponse JSON de `/wp-json/cgt-calendar/v1/events*` (ex. ajouter `registration_url`). |
| `shortcode_atts_cgt_calendar` | `10` | Filtrer les attributs normalisés du shortcode `[cgt_calendar]`. |
| `shortcode_atts_cgt_upcoming_events` | `10` | Filtrer les attributs normalisés du shortcode `[cgt_upcoming_events]`. |
| `template_include` | `30` *(après `filter_template_include` à 20)* | Surcharger les gabarits `page-calendar.php` ou `single-event.php`. |
| `cgt_cal_dispatch_push_job` | `20` *(après `handle_cron_dispatch` à 10)* | Exécuter un traitement post-envoi Push sur `$log_id`. |

**Exemple concret — Écouter la première publication d'un évènement (`transition_post_status`) :**

```php
add_action( 'transition_post_status', function ( string $new_status, string $old_status, WP_Post $post ): void {
    if ( 'cgt_event' !== $post->post_type || 'publish' !== $new_status || 'publish' === $old_status ) {
        return;
    }
    if ( ! class_exists( 'CGT_Cal_Event_Service' ) ) {
        return;
    }

    $event_dto = CGT_Cal_Event_Service::get_event_dto( (int) $post->ID );
    if ( is_array( $event_dto ) ) {
        // $event_dto['title'], $event_dto['url'], $event_dto['formatted_date_box']['compact_label'], etc.
    }
}, 25, 3 );
```

---

## 2. HOOKS & SHORTCODES CONSOMMÉS PAR `cgt-wp-calendar`

### 2.1 Hooks du thème `cgt-wp-theme` & de `cgt-wp-sondages`

| Hook consommé | Source | Callback `cgt-wp-calendar` | Rôle |
| :--- | :--- | :--- | :--- |
| `cgt_fha_after_local_news` | `cgt-wp-theme/front-page.php` | `CGT_Cal_Frontend::render_home_agenda_section` | Injecte les prochains rendez-vous sur l'accueil si `home_inject_enabled === 1`. |
| `cgt_fha_after_page_content` | `cgt-wp-theme/page.php` | `CGT_Cal_Frontend::maybe_render_after_page_content` | Repli si une page a le slug `calendar_page_slug` sans `[cgt_calendar]` ni surcharge `template_include`. |
| `cgt_sondages_campaign_saved` | `cgt-wp-sondages` *(optionnel)* | `CGT_Cal_Post_Type::on_sondages_campaign_saved` | Met à jour `cgt_cal_index.registration_enabled` et invalide le cache calendrier. |
| `cgt_sondages_after_submission*` | `cgt-wp-sondages` *(optionnel)* | `CGT_Cal_Post_Type::bump_cache_generation` | Invalide instantanément le cache lors d'une inscription, modification ou annulation. |

### 2.2 Shortcodes déclarés

| Shortcode | Attributs & défauts | Callback | Source |
| :--- | :--- | :--- | :--- |
| `[cgt_calendar]` | `months` (`CGT_Cal_Settings::get('months_to_display', 3)`, borné `1..12`), `view` (`'columns'` \| `'list'`), `type` (slug `cgt_event_type`, défaut `''`) | `CGT_Cal_Frontend::shortcode_calendar` | `includes/class-cgt-cal-frontend.php:22, 181` |
| `[cgt_upcoming_events]` | `count` (`CGT_Cal_Settings::get('home_events_count', 3)`, borné `1..6`), `title` (`''`) | `CGT_Cal_Frontend::shortcode_upcoming_events` | `includes/class-cgt-cal-frontend.php:23, 208` |

### 2.3 Cycle de vie, Bootstrap & Routage WordPress

| Hook WordPress | Priorité | Callback | Source |
| :--- | :--- | :--- | :--- |
| `register_activation_hook` | — | `CGT_Cal_Activator::activate` | `cgt-wp-calendar.php:55` |
| `register_deactivation_hook` | — | `CGT_Cal_Activator::deactivate` | `cgt-wp-calendar.php:56` |
| `plugins_loaded` | `10` | `cgt_cal_boot_plugin` | `cgt-wp-calendar.php:79` |
| `init` | `1` | `cgt_cal_load_textdomain` | `cgt-wp-calendar.php:98` |
| `init` | `5` | `CGT_Cal_Post_Type::register_types` | `includes/class-cgt-cal-post-type.php:22` |
| `init` | `6` | `CGT_Cal_Post_Type::register_meta_fields` | `includes/class-cgt-cal-post-type.php:23` |
| `rest_api_init` | `10` | `cgt_cal_register_rest_routes` | `cgt-wp-calendar.php:71` |
| `template_redirect` | `5` | `CGT_Cal_ICS_Service::maybe_serve_ics` | `includes/class-cgt-cal-ics-service.php:18` |
| `template_include` | `20` | `CGT_Cal_Frontend::filter_template_include` | `includes/class-cgt-cal-frontend.php:30` |
| `nav_menu_css_class` | `10` (2 args) | `CGT_Cal_Frontend::highlight_calendar_menu_item` | `includes/class-cgt-cal-frontend.php:31` |
| `wp_enqueue_scripts` | `10` | `CGT_Cal_Frontend::maybe_enqueue_assets_early` | `includes/class-cgt-cal-frontend.php:34` |
| `wp_head` | `20` | `CGT_Cal_SEO::render_event_json_ld` | `includes/class-cgt-cal-seo.php:18` |

### 2.4 Indexation CPT, Taxonomie & Administration

| Hook WordPress | Priorité | Callback | Source |
| :--- | :--- | :--- | :--- |
| `save_post_cgt_event` | `10` (2 args) | `CGT_Cal_Admin_Metabox::save_meta` | `includes/admin/class-cgt-cal-admin-metabox.php:20` |
| `save_post_cgt_event` | `20` (2 args) | `CGT_Cal_Post_Type::on_save_event` | `includes/class-cgt-cal-post-type.php:26` |
| `transition_post_status` | `20` (3 args) | `CGT_Cal_Post_Type::on_transition_status` | `includes/class-cgt-cal-post-type.php:27` |
| `trashed_post` | `10` | `CGT_Cal_Post_Type::on_trash_or_delete` | `includes/class-cgt-cal-post-type.php:28` |
| `before_delete_post` | `10` | `CGT_Cal_Post_Type::on_trash_or_delete` | `includes/class-cgt-cal-post-type.php:29` |
| `untrashed_post` | `10` | `CGT_Cal_Post_Type::on_untrash_event` | `includes/class-cgt-cal-post-type.php:30` |
| `created_cgt_event_type` / `edited_cgt_event_type` / `delete_cgt_event_type` | `10` | `CGT_Cal_Post_Type::bump_cache_generation` | `includes/class-cgt-cal-post-type.php:33-35` |
| `cgt_event_type_add_form_fields` / `edit_form_fields` | `10` | `render_add_type_color_field` / `render_edit_type_color_field` | `includes/class-cgt-cal-post-type.php:39-40` |
| `created_cgt_event_type` / `edited_cgt_event_type` | `10` | `CGT_Cal_Post_Type::save_type_color_field` | `includes/class-cgt-cal-post-type.php:41-42` |
| `views_edit-cgt_event` | `10` | `CGT_Cal_Admin_List::filter_views` | `includes/admin/class-cgt-cal-admin-list.php:22` |
| `restrict_manage_posts` | `10` | `CGT_Cal_Admin_List::render_filters` | `includes/admin/class-cgt-cal-admin-list.php:23` |
| `posts_clauses` | `10` (2 args) | `CGT_Cal_Admin_List::modify_admin_query_clauses` | `includes/admin/class-cgt-cal-admin-list.php:24` |
| `manage_cgt_event_posts_columns` | `20` | `CGT_Cal_Admin_List::define_columns` | `includes/admin/class-cgt-cal-admin-list.php:26` |
| `manage_edit-cgt_event_sortable_columns` | `10` | `CGT_Cal_Admin_List::sortable_columns` | `includes/admin/class-cgt-cal-admin-list.php:27` |
| `manage_cgt_event_posts_custom_column` | `10` (2 args) | `CGT_Cal_Admin_List::render_column` | `includes/admin/class-cgt-cal-admin-list.php:28` |
| `post_row_actions` | `10` (2 args) | `CGT_Cal_Admin_List::add_row_actions` | `includes/admin/class-cgt-cal-admin-list.php:30` |
| `add_meta_boxes` | `10` | `CGT_Cal_Admin_Metabox::register_meta_boxes` | `includes/admin/class-cgt-cal-admin-metabox.php:19` |
| `admin_enqueue_scripts` | `10` | `CGT_Cal_Admin_Metabox::enqueue_admin_assets` | `includes/admin/class-cgt-cal-admin-metabox.php:21` |
| `admin_menu` | `10` | `CGT_Cal_Admin_Pages::register_menus` | `includes/admin/class-cgt-cal-admin-pages.php:23` |

### 2.5 Auto-Updater GitHub Releases (`CGT_Cal_GitHub_Updater`)

| Hook WordPress | Priorité | Callback | Source |
| :--- | :--- | :--- | :--- |
| `update_plugins_github.com` | `10` (4 args) | `CGT_Cal_GitHub_Updater::filter_update_uri` | `includes/class-cgt-cal-github-updater.php:45` |
| `pre_set_site_transient_update_plugins` | `10` | `CGT_Cal_GitHub_Updater::check_for_update` | `includes/class-cgt-cal-github-updater.php:46` |
| `site_transient_update_plugins` | `10` | `CGT_Cal_GitHub_Updater::inject_cached_update` | `includes/class-cgt-cal-github-updater.php:47` |
| `plugins_api` | `20` (3 args) | `CGT_Cal_GitHub_Updater::plugin_info` | `includes/class-cgt-cal-github-updater.php:48` |
| `load-update-core.php` | `1` | `CGT_Cal_GitHub_Updater::maybe_bypass_core_throttle` | `includes/class-cgt-cal-github-updater.php:49` |
| `upgrader_source_selection` | `10` (4 args) | `CGT_Cal_GitHub_Updater::fix_extracted_folder_name` | `includes/class-cgt-cal-github-updater.php:50` |
| `upgrader_process_complete` | `10` (2 args) | `CGT_Cal_GitHub_Updater::purge_version_cache` | `includes/class-cgt-cal-github-updater.php:51` |
| `plugin_action_links_<basename>` | `10` | `CGT_Cal_GitHub_Updater::add_plugin_action_links` | `includes/class-cgt-cal-github-updater.php:53` |
| `admin_notices` | `10` | `CGT_Cal_GitHub_Updater::render_manual_check_notice` | `includes/class-cgt-cal-github-updater.php:54` |

---

## 3. ENDPOINTS `admin_post_*` & TÂCHES `WP-Cron`

*(Les anciens endpoints AJAX `cgt_cal_register`, `admin_post_cgt_cal_export_csv` et `admin_post_cgt_cal_delete_registration` ont été supprimés en v1.1.0 au profit de `cgt-wp-sondages`.)*

### 3.1 Actions `admin-post.php`

| Action (`action=...`) | Capacité requise | Nonce (`check_admin_referer`) | Callback & Source |
| :--- | :--- | :--- | :--- |
| `cgt_cal_duplicate_event` | `edit_posts` | `cgt_cal_duplicate_{$post_id}` | `CGT_Cal_Admin_List::handle_duplicate_event` (`class-cgt-cal-admin-list.php`) |
| `cgt_cal_save_settings` | `manage_options` | `cgt_cal_save_settings` (`cgt_cal_settings_nonce`) | `CGT_Cal_Admin_Pages::handle_save_settings` (`class-cgt-cal-admin-pages.php`) |
| `cgt_cal_send_test_push` | `manage_options` | `cgt_cal_send_test_push` (`cgt_cal_test_push_nonce`) | `CGT_Cal_Admin_Pages::handle_send_test_push` (`class-cgt-cal-admin-pages.php`) |
| `cgt_cal_rebuild_index` | `manage_options` | `cgt_cal_rebuild_index` (`cgt_cal_rebuild_nonce`) | `CGT_Cal_Admin_Pages::handle_rebuild_index` (`class-cgt-cal-admin-pages.php`) |
| `cgt_cal_check_update` | `update_plugins` | `cgt_cal_check_update` | `CGT_Cal_GitHub_Updater::handle_manual_check` (`class-cgt-cal-github-updater.php`) |

### 3.2 Tâche `WP-Cron`

| Hook Cron | Constante | Arguments | Planification | Callback & Source |
| :--- | :--- | :--- | :--- | :--- |
| `cgt_cal_dispatch_push_job` | `CGT_Cal_Push_Service::CRON_HOOK` | `( int $log_id )` | `wp_schedule_single_event( time() + 2, self::CRON_HOOK, array( $log_id ) )` | `CGT_Cal_Push_Service::handle_cron_dispatch` (`includes/push/class-cgt-cal-push-service.php:20, 253`) |

---

## 4. CATALOGUE COMPLET DES FONCTIONS & MÉTHODES PUBLIQUES PHP

> **Convention d'appel inter-extensions :** avant d'appeler une classe de `cgt-wp-calendar`, toujours vérifier `if ( class_exists( 'CGT_Cal_Event_Service' ) )` afin d'éviter toute erreur fatale si le plugin est désactivé.

### 4.1 Fonctions globales (`cgt-wp-calendar.php`)

| Fonction | Ligne | Signature | Description |
| :--- | :--- | :--- | :--- |
| `cgt_cal_boot_plugin` | `61` | `function cgt_cal_boot_plugin(): void` | Vérifie la migration SQL (`maybe_upgrade()`), initialise les modules, enregistre `rest_api_init` et charge les classes admin si `is_admin()`. |
| `cgt_cal_register_rest_routes` | `84` | `function cgt_cal_register_rest_routes(): void` | Instancie `CGT_Cal_REST_Events_Controller` et `CGT_Cal_REST_Push_Controller` et appelle `register_routes()`. |
| `cgt_cal_load_textdomain` | `95` | `function cgt_cal_load_textdomain(): void` | Charge le domaine de traduction `'cgt-wp-calendar'`. |

### 4.2 `CGT_Cal_Event_Service` (`includes/class-cgt-cal-event-service.php`)

| Méthode | Ligne | Signature exacte | Retour |
| :--- | :--- | :--- | :--- |
| `local_to_utc` | `58` | `public static function local_to_utc( string $local_datetime ): string` | `'Y-m-d H:i:s'` en UTC depuis le fuseau WordPress. |
| `utc_to_local` | `84` | `public static function utc_to_local( string $utc_datetime ): string` | `'Y-m-d H:i:s'` dans le fuseau WordPress. |
| `parse_input_to_utc` | `99` | `public static function parse_input_to_utc( string $value, bool $end_of_day_if_date_only = false ): ?string` | UTC `'Y-m-d H:i:s'` ou `null` si invalide/vide. |
| `query_events` | `128` | `public static function query_events( array $args = array() ): array` | `array{items: array<int, array<string, mixed>>, total: int, total_pages: int}`. |
| `get_upcoming_events` | `274` | `public static function get_upcoming_events( int $limit = 3 ): array` | Liste de DTOs `EventDto` à venir (`1..20`). |
| `query_months_board` | `293` | `public static function query_months_board( array $args = array() ): array` | `array{months: array<int, array>, events: array<int, array>, period: array}`. |
| `get_event_dto` | `384` | `public static function get_event_dto( int $post_id, ?array $seat_counts = null ): ?array` | `EventDto` complet ou `null` si non `cgt_event`. |
| `get_event_types_with_counts` | `514` | `public static function get_event_types_with_counts(): array` | `array<int, array{id: int, slug: string, name: string, color: string, upcoming_count: int}>`. |
| `get_deleted_ids_since` | `575` | `public static function get_deleted_ids_since( string $since_utc ): array` | `array<int, int>` des IDs supprimés/dépubliés depuis `$since_utc`. |

**Arguments acceptés par `CGT_Cal_Event_Service::query_events( array $args )` :**
```php
$defaults = array(
    'from'          => '',     // ISO-8601 ou YYYY-MM-DD (compare i.end_utc >= from)
    'to'            => '',     // ISO-8601 ou YYYY-MM-DD (compare i.start_utc <= to)
    'include_past'  => false,  // true pour inclure les évènements terminés
    'type'          => '',     // slug de taxonomie cgt_event_type
    'audience'      => '',     // 'public' | 'syndique'
    'status'        => '',     // 'scheduled' | 'postponed' | 'cancelled'
    'search'        => '',     // LIKE sur post_title, post_content, post_excerpt (désactive le transient)
    'updated_since' => '',     // ISO-8601 UTC pour delta sync (désactive le transient)
    'page'          => 1,      // >= 1
    'per_page'      => 20,     // <= 0 => 200 ; sinon min(100, per_page)
    'order'         => 'ASC',  // 'ASC' | 'DESC' sur start_utc
);
```

**Exemple concret — Lire les 5 prochains évènements pour une newsletter ou un sélecteur :**
```php
if ( class_exists( 'CGT_Cal_Event_Service' ) ) {
    $res = CGT_Cal_Event_Service::query_events(
        array(
            'include_past' => false,
            'status'       => 'scheduled',
            'per_page'     => 5,
            'order'        => 'ASC',
        )
    );
    foreach ( $res['items'] as $event ) {
        // $event['id'], $event['title'], $event['formatted_date_box']['compact_label'], $event['url']
    }
}
```

### 4.3 `CGT_Cal_Recurrence` (`includes/class-cgt-cal-recurrence.php`)

| Méthode | Signature exacte | Retour |
| :--- | :--- | :--- |
| `has_dynamic_tags` | `public static function has_dynamic_tags( string $text ): bool` | Vrai si la chaîne contient `{anniv}`, `{anniv_f}`, `{ans}`, `{origine}` ou `{annee}`. |
| `event_uses_dynamic_tags` | `public static function event_uses_dynamic_tags( WP_Post $post ): bool` | Vrai si titre, extrait ou contenu contient une balise dynamique. |
| `resolve_origin_year` | `public static function resolve_origin_year( int $post_id, DateTimeImmutable $base_start ): int` | `_cgt_cal_origin_year` (4 chiffres) ou fallback année de `$base_start`. |
| `format_ordinal` | `public static function format_ordinal( int $n, bool $feminine = false ): string` | `1er` / `1re` / `2e` / `65e`… (`''` si `<= 0`). |
| `resolve_tags` | `public static function resolve_tags( string $text, int $occurrence_year, int $origin_year, bool $trim = false ): string` | Texte résolu (protection stricte `delta <= 0` et nettoyage espaces doubles). |
| `get_recurrence_config` | `public static function get_recurrence_config( int $post_id ): array` | `array{freq, interval, until, count, exdates, origin_year, is_recurring}`. |
| `parse_exdates` | `public static function parse_exdates( string $raw ): array` | Liste triée et dédupliquée de dates `YYYY-MM-DD` exclues (`EXDATE`). |
| `expand_occurrences` | `public static function expand_occurrences( DateTimeImmutable $base_start, DateTimeImmutable $base_end, array $config, DateTimeImmutable $window_start, DateTimeImmutable $window_end, bool $is_all_day = false, int $max_occurrences = 200 ): array` | Liste des occurrences `[start, end]` dans la fenêtre (respecte `until`, `count` et `exdates`). |
| `get_next_occurrence` | `public static function get_next_occurrence( DateTimeImmutable $base_start, DateTimeImmutable $base_end, array $config, bool $is_all_day = false, ?DateTimeImmutable $reference = null ): array` | Prochaine occurrence `[start, end]` (ou dernière occurrence valide si la série finie est passée). |
| `resolve_occurrence_for_date` | `public static function resolve_occurrence_for_date( DateTimeImmutable $base_start, DateTimeImmutable $base_end, array $config, string $ymd, bool $is_all_day = false ): ?array` | Occurrence correspondant à `YYYY-MM-DD` ou `null` (y compris si exclue par `exdates`). |
| `build_rrule` | `public static function build_rrule( array $config, DateTimeZone $tz ): string` | Règle RFC 5545 `FREQ=...;INTERVAL=...[;UNTIL=...|;COUNT=...]`. |
| `build_exdate_line` | `public static function build_exdate_line( array $exdates, DateTimeImmutable $base_start, bool $is_all_day ): string` | Ligne RFC 5545 `EXDATE;VALUE=DATE:...` ou `EXDATE:...Z` (vide si aucune date exclue). |

### 4.4 `CGT_Cal_ICS_Service` (`includes/class-cgt-cal-ics-service.php`)

| Méthode | Ligne | Signature exacte | Retour |
| :--- | :--- | :--- | :--- |
| `get_event_ics_url` | `24` | `public static function get_event_ics_url( int $event_id, string $occurrence_date = '' ): string` | `https://.../?cgt_ics=event&id={event_id}[&occurrence=YYYY-MM-DD]` |
| `get_feed_ics_url` | `37` | `public static function get_feed_ics_url( string $type_slug = '' ): string` | `https://.../?cgt_ics=feed[&type={slug}]` |
| `build_ics_document` | `104` | `public static function build_ics_document( array $events, string $calendar_name ): string` | Contenu iCalendar RFC 5545 complet (`\r\n`). |

### 4.5 `CGT_Cal_Push_Service`, `CGT_Cal_Push_FCM`, `CGT_Cal_Push_Webhook`

| Classe & Méthode | Ligne | Signature exacte | Retour |
| :--- | :--- | :--- | :--- |
| `CGT_Cal_Push_Service::register_device` | `29` | `public static function register_device( array $params )` | `array{registered: bool, device_id: int, provider: string, platform: string, topics: array, updated_utc: string}\|WP_Error` |
| `CGT_Cal_Push_Service::unregister_device` | `129` | `public static function unregister_device( string $push_token ): bool` | `true` si la requête UPDATE a abouti. |
| `CGT_Cal_Push_Service::queue_event_notification` | `160` | `public static function queue_event_notification( int $event_id, string $type = 'new_event', string $custom_title = '', string $custom_body = '', bool $async = true )` | `int` (`log_id`) ou `WP_Error`. |
| `CGT_Cal_Push_Service::queue_custom_notification` | `221` | `public static function queue_custom_notification( string $title, string $body, string $type = 'announcement', array $topics = array( 'all' ), bool $async = false )` | `int` (`log_id`) ou `WP_Error`. |
| `CGT_Cal_Push_Service::dispatch_log` | `262` | `public static function dispatch_log( int $log_id ): array` | `array{status: string, ...}` (`locked`, `already_done`, `skipped`, `sent`, `partial`, `failed`). |
| `CGT_Cal_Push_Service::get_device_stats` | `382` | `public static function get_device_stats(): array` | `array{total_active: int, by_provider: array, by_platform: array}`. |
| `CGT_Cal_Push_Service::get_recent_logs` | `419` | `public static function get_recent_logs( int $limit = 30 ): array` | Dernières lignes de `cgt_cal_push_logs` (`1..200`). |
| `CGT_Cal_Push_FCM::is_configured` | `24` | `public static function is_configured(): bool` | `true` si FCM activé, `openssl_sign` présent et JSON valide. |
| `CGT_Cal_Push_FCM::send_to_tokens` | `42` | `public static function send_to_tokens( array $devices, array $notification, array $data_payload ): array` | `array{sent: int, failed: int, invalid_hashes: array<int, string>, errors: array<int, string>}`. |
| `CGT_Cal_Push_Webhook::is_configured` | `18` | `public static function is_configured(): bool` | `true` si Webhook activé et URL valide. |
| `CGT_Cal_Push_Webhook::send_batch` | `37` | `public static function send_batch( array $devices, array $notification, array $data_payload, int $log_id, string $type ): array` | `array{sent: int, failed: int, error: string}`. |

### 4.6 `CGT_Cal_Settings`, `CGT_Cal_Post_Type`, `CGT_Cal_Activator`, `CGT_Cal_Frontend`, `CGT_Cal_GitHub_Updater`

| Classe & Méthode | Ligne | Signature exacte | Description |
| :--- | :--- | :--- | :--- |
| `CGT_Cal_Settings::get_defaults` | `32` | `public static function get_defaults(): array` | Valeurs par défaut de `cgt_cal_settings`. |
| `CGT_Cal_Settings::get_secret_defaults` | `81` | `public static function get_secret_defaults(): array` | Valeurs par défaut de `cgt_cal_push_secrets`. |
| `CGT_Cal_Settings::get_all` | `94` | `public static function get_all(): array` | Options fusionnées via `wp_parse_args()`. |
| `CGT_Cal_Settings::get` | `110` | `public static function get( string $key, $default = null )` | Lit une clé de réglage avec valeur de repli. |
| `CGT_Cal_Settings::save` | `124` | `public static function save( array $input ): array` | Assainit et persiste `cgt_cal_settings` (`autoload = true`). |
| `CGT_Cal_Settings::get_secrets` | `191` | `public static function get_secrets(): array` | Lit `cgt_cal_push_secrets` fusionné avec ses défauts. |
| `CGT_Cal_Settings::save_secrets` | `206` | `public static function save_secrets( array $input ): array` | Enregistre les secrets avec `autoload = false`. |
| `CGT_Cal_Settings::get_calendar_url` | `248` | `public static function get_calendar_url(): string` | Permalien de la page Calendrier (fallback `home_url('/calendrier/')`). |
| `CGT_Cal_Settings::get_preset_locations` | `274` | `public static function get_preset_locations(): array` | Lieux favoris nettoyés (`name`, `address`, `map_url`). |
| `CGT_Cal_Post_Type::sync_event_index` | `265` | `public static function sync_event_index( int $post_id ): void` | Met à jour ou supprime la ligne dans `cgt_cal_index`. |
| `CGT_Cal_Post_Type::rebuild_full_index` | `333` | `public static function rebuild_full_index(): int` | Réindexe tous les `cgt_event` et retourne le nombre traité. |
| `CGT_Cal_Post_Type::bump_cache_generation` | `357` | `public static function bump_cache_generation(): void` | Met à jour `cgt_cal_last_changed` (`microtime(true)`). |
| `CGT_Cal_Activator::table_index` | `19` | `public static function table_index(): string` | `{$wpdb->prefix}cgt_cal_index` |
| `CGT_Cal_Activator::table_push_devices` | `27` | `public static function table_push_devices(): string` | `{$wpdb->prefix}cgt_cal_push_devices` |
| `CGT_Cal_Activator::table_push_logs` | `35` | `public static function table_push_logs(): string` | `{$wpdb->prefix}cgt_cal_push_logs` |
| `CGT_Cal_Frontend::enqueue_assets` | `67` | `public static function enqueue_assets(): void` | Enqueue CSS/JS front + objet `window.cgtCalFront` (idempotent). |
| `CGT_Cal_Frontend::is_calendar_page` | `117` | `public static function is_calendar_page(): bool` | Vrai sur la page dédiée au calendrier. |
| `CGT_Cal_Frontend::render_calendar_board` | `272` | `public static function render_calendar_board( array $options = array() ): string` | Rendu HTML complet du plateau colonnes/liste + modale. |
| `CGT_Cal_Frontend::render_upcoming_grid` | `443` | `public static function render_upcoming_grid( int $count = 3, string $title = '' ): string` | Rendu HTML de la grille compacte de prochains rendez-vous. |
| `CGT_Cal_Frontend::render_compact_card` | `497` | `public static function render_compact_card( array $event ): void` | Affiche une carte compacte `<article class="cgt-cal-card">`. |
| `CGT_Cal_Frontend::svg_icon` | `690` | `public static function svg_icon( string $name, int $size = 16 ): string` | Retourne un `<svg>` inline (`calendar`, `clock`, `pin`, `doc`, `link`, `edit`, `download`). |
| `CGT_Cal_GitHub_Updater::get_status` | `269` | `public static function get_status(): array` | Statut complet de la dernière vérification GitHub Releases. |

### 4.7 Constantes de classe utiles

| Constante | Valeur | Fichier |
| :--- | :--- | :--- |
| `CGT_Cal_Post_Type::POST_TYPE` | `'cgt_event'` | `includes/class-cgt-cal-post-type.php:15` |
| `CGT_Cal_Post_Type::TAXONOMY` | `'cgt_event_type'` | `includes/class-cgt-cal-post-type.php:16` |
| `CGT_Cal_Settings::OPTION_KEY` | `'cgt_cal_settings'` | `includes/class-cgt-cal-settings.php:17` |
| `CGT_Cal_Settings::SECRETS_KEY` | `'cgt_cal_push_secrets'` | `includes/class-cgt-cal-settings.php:18` |
| `CGT_Cal_Push_Service::CRON_HOOK` | `'cgt_cal_dispatch_push_job'` | `includes/push/class-cgt-cal-push-service.php:14` |
| `CGT_Cal_GitHub_Updater::API_LATEST_RELEASE_URL` | `'https://api.github.com/repos/Union-Locale-CGT-Foix-Haute-Ariege/cgt-wp-calendar/releases/latest'` | `includes/class-cgt-cal-github-updater.php:30` |
