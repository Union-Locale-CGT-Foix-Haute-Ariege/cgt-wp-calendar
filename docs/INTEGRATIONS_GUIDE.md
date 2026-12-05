# GUIDE D'INTÉGRATION ÉCOSYSTÈME UL CGT — `cgt-wp-calendar`

> **Version documentée :** `1.1.0`  
> Ce guide fournit des modèles de code prêts à l'emploi pour connecter `cgt-wp-calendar` aux autres briques de l'Union Locale CGT Foix Haute-Ariège : `cgt-wp-theme`, `cgt-wp-sondages`, le futur `cgt-wp-mailer`, `cgt-mobile-app` et les alertes souveraines (Nextcloud Talk / UnifiedPush / `ntfy`).

---

## 1. INTÉGRATION AVEC `cgt-wp-theme`

### 1.1 Points de branchement PHP natifs

`cgt-wp-calendar` se greffe automatiquement sur les emplacements prévus dans `cgt-wp-theme` (sans modifier le thème) :

| Point d'accroche | Fichier du thème | Comportement de `cgt-wp-calendar` |
| :--- | :--- | :--- |
| `do_action( 'cgt_fha_after_local_news' )` | `front-page.php:120` | Injecte `.cgt-cal-home-block` avec les `home_events_count` prochains rendez-vous si `home_inject_enabled === 1` (`CGT_Cal_Frontend::render_home_agenda_section()`). |
| `do_action( 'cgt_fha_after_page_content', $slug )` | `page.php:54` | Repli automatique si une page porte le slug `calendar_page_slug` (`calendrier`) sans `[cgt_calendar]` et sans surcharge `template_include`. |
| `template_include` *(prio 20)* | Core WP | Fournit `templates/page-calendar.php` (conteneur large `.cgt-container` 1160 px au lieu de `.cgt-container--narrow` 860 px) et `templates/single-event.php` (`/evenement/<slug>/`). |
| `nav_menu_css_class` | Core WP | Ajoute `current-menu-ancestor` à l'item de menu Calendrier lorsqu'on consulte un évènement unitaire. |

### 1.2 Variables CSS héritées & classes `.cgt-*`

Dans `assets/css/frontend.css`, les blocs `.cgt-cal-page-wrap` et `.cgt-cal-single-wrap` héritent les variables CSS de `cgt-wp-theme` avec valeurs de repli autonomes :

```css
/* Variables consommées depuis cgt-wp-theme (avec repli dans frontend.css) */
--cgt-red: #d20012;
--cgt-red-dark: #a8000e;
--cgt-red-soft: rgba(210, 0, 18, 0.08);
--bg-main: #ffffff;
--bg-soft: #f1f3f5;
--bg-topbar: #1c1e21;
--text-main: #1a1a1a;
--text-muted: #4a5568;
--border-card: #cbd5e1;
--border-subtle: #e2e8f0;
--radius-btn: 8px;
--radius-card: 12px;
--radius-panel: 14px;
--radius-pill: 999px;
--shadow-card: 0 4px 14px rgba(15, 23, 42, 0.05);
--shadow-float: 0 10px 25px rgba(15, 23, 42, 0.07);
--transition-fast: 180ms ease;
```

**Classes du thème réutilisées directement par les gabarits du plugin :**
- Structure & héro : `.cgt-container`, `.cgt-page-hero`, `.cgt-page-hero__title`, `.cgt-breadcrumb`, `.cgt-article-wrap`, `.cgt-section__footer`
- Boutons : `.cgt-btn`, `.cgt-btn--primary`, `.cgt-btn--outline-dark`, `.cgt-btn--subtle`
- Partage : `.cgt-share-box`, `.cgt-share-box__label`, `.cgt-share-box__actions`, `.cgt-share-btn`
- Préfixe propre au calendrier : `.cgt-cal-*` (`.cgt-cal-app`, `.cgt-cal-board`, `.cgt-cal-card`, `.cgt-cal-vignette`, `.cgt-cal-modal`, `.cgt-cal-reg-form`).

---

## 2. INTÉGRATION NATIVE AVEC `cgt-wp-sondages`

Depuis la v1.1.0, `cgt-wp-calendar` ne possède plus de module d'inscription interne et intègre un **pont natif en lecture seule** vers `cgt-wp-sondages` (sans aucune dépendance bloquante si `cgt-wp-sondages` est désactivé).

### 2.1 Sélecteur à 3 modes dans la métabox `cgt_event`

Dans la fiche d'un évènement (*Détails de l'évènement & Diffusion > 5. Inscriptions & Réservations*) :
1. **Automatique / Campagne `cgt-wp-sondages`** (`_cgt_cal_reg_mode = 'auto'`, défaut) :
   - **Priorité 1 :** détecte automatiquement toute campagne liée côté `cgt-wp-sondages` via le filtre `apply_filters( 'cgt_calendar_event_registration', null, $post_id )`.
   - **Priorité 2 :** permet de sélectionner en lecture seule une campagne ouverte retournée par `cgt_sondages_get_open_campaigns()` (`_cgt_cal_reg_campaign_id`), avec raccourci vers la création dans *Sondages & Inscriptions*.
   - **Priorité 3 :** repli sur `_cgt_cal_reg_external_url` si renseigné.
2. **Lien externe libre** (`_cgt_cal_reg_mode = 'external'`) : URL manuelle (`https://`, `mailto:`, `tel:`) + libellé personnalisé.
3. **Aucune inscription** (`_cgt_cal_reg_mode = 'none'`) : masque le bouton d'inscription même si une campagne pointe vers cet évènement.

### 2.2 Invalidation de cache automatique

`CGT_Cal_Post_Type::init()` écoute sans couplage fort les actions `cgt_sondages_campaign_saved`, `cgt_sondages_after_submission`, `cgt_sondages_after_submission_update` et `cgt_sondages_after_submission_cancel` pour mettre à jour instantanément les places restantes et `cgt_cal_index.registration_enabled`.

### 2.3 Exemple : lister les évènements à venir depuis `cgt-wp-sondages`

```php
/**
 * Retourne les prochains évènements publiés pour associer une campagne sondage/inscription à un cgt_event.
 *
 * @return array<int, array{id: int, title: string, date: string, url: string}>
 */
function cgt_sondages_get_calendar_events_options(): array {
    if ( ! class_exists( 'CGT_Cal_Event_Service' ) ) {
        return array();
    }

    $result = CGT_Cal_Event_Service::query_events(
        array(
            'include_past' => false,
            'status'       => 'scheduled',
            'per_page'     => 50,
            'page'         => 1,
            'order'        => 'ASC',
        )
    );

    $options = array();
    foreach ( $result['items'] as $ev ) {
        $options[] = array(
            'id'    => (int) $ev['id'],
            'title' => (string) $ev['title'],
            'date'  => (string) $ev['formatted_date_box']['compact_label'],
            'url'   => (string) $ev['url'],
        );
    }

    return $options;
}
```

#### B. Synchroniser l'URL d'inscription externe d'un `cgt_event` lorsqu'une campagne `cgt-wp-sondages` lui est rattachée

```php
/**
 * Configure automatiquement le bouton d'inscription d'un évènement cgt_event
 * vers une campagne cgt-wp-sondages (mode externe) et réindexe SQL + cache REST.
 */
function cgt_sondages_attach_to_calendar_event( int $event_id, string $campaign_url, string $button_label = "S'inscrire" ): bool {
    if ( ! class_exists( 'CGT_Cal_Post_Type' ) ) {
        return false;
    }

    $post = get_post( $event_id );
    if ( ! $post instanceof WP_Post || CGT_Cal_Post_Type::POST_TYPE !== $post->post_type ) {
        return false;
    }

    update_post_meta( $event_id, '_cgt_cal_reg_enabled', 1 );
    update_post_meta( $event_id, '_cgt_cal_reg_mode', 'external' );
    update_post_meta( $event_id, '_cgt_cal_reg_external_url', esc_url_raw( $campaign_url ) );
    update_post_meta( $event_id, '_cgt_cal_reg_label', sanitize_text_field( $button_label ) );

    // Met à jour cgt_cal_index.registration_enabled et invalide le cache versionné (cgt_cal_last_changed).
    CGT_Cal_Post_Type::sync_event_index( $event_id );
    CGT_Cal_Post_Type::bump_cache_generation();

    return true;
}
```

#### C. Exposer `registration_url` et les places restantes côté REST ou cartes agenda

`EventDto['registration']` expose déjà `mode`, `external_url`, `max_seats`, `registered_count`, `remaining_seats` et `is_open`.  
Si `cgt-wp-sondages` (ou un module compagnon) souhaite ajouter un champ plat `registration_url` sur les réponses `/wp-json/cgt-calendar/v1/events*` sans modifier le code de `cgt-wp-calendar` :

```php
add_filter( 'rest_post_dispatch', function ( WP_HTTP_Response $response, WP_REST_Server $server, WP_REST_Request $request ) {
    $route = $request->get_route();
    if ( 0 !== strpos( $route, '/cgt-calendar/v1/events' ) || 200 !== $response->get_status() ) {
        return $response;
    }

    $data = $response->get_data();
    $inject_url = static function ( array $event ): array {
        if ( ! isset( $event['id'] ) ) {
            return $event;
        }
        $reg = $event['registration'] ?? null;
        if ( is_array( $reg ) && ! empty( $reg['enabled'] ) ) {
            $event['registration_url'] = 'external' === ( $reg['mode'] ?? '' )
                ? (string) ( $reg['external_url'] ?? '' )
                : (string) ( $event['url'] ?? '' );
        } else {
            $event['registration_url'] = '';
        }
        return $event;
    };

    if ( isset( $data['id'] ) && is_array( $data ) ) {
        $response->set_data( $inject_url( $data ) );
    } elseif ( isset( $data['updated'] ) && is_array( $data['updated'] ) ) {
        $data['updated'] = array_map( $inject_url, $data['updated'] );
        $response->set_data( $data );
    } elseif ( is_array( $data ) ) {
        $response->set_data( array_map( $inject_url, $data ) );
    }

    return $response;
}, 10, 3 );
```

#### D. Afficher un badge de places restantes ou un bouton « S'inscrire » sur un rendu tiers (ou widget)

```php
if ( class_exists( 'CGT_Cal_Event_Service' ) ) {
    $ev = CGT_Cal_Event_Service::get_event_dto( $event_id );
    if ( is_array( $ev ) && is_array( $ev['registration'] ) && ! empty( $ev['registration']['enabled'] ) ) {
        $reg    = $ev['registration'];
        $target = 'external' === $reg['mode'] ? (string) $reg['external_url'] : (string) $ev['url'];

        echo '<div class="cgt-cal-card__reg-cta">';
        if ( ! empty( $reg['is_open'] ) ) {
            printf(
                '<a href="%s" class="cgt-btn cgt-btn--primary">%s</a>',
                esc_url( $target ),
                esc_html( (string) $reg['label'] )
            );
        } else {
            echo '<span class="cgt-cal-reg-closed">' . esc_html__( 'Complet ou clôturé', 'cgt-wp-calendar' ) . '</span>';
        }
        if ( null !== $reg['remaining_seats'] ) {
            printf(
                ' <span class="cgt-cal-seats-pill">%d place(s) restante(s)</span>',
                (int) $reg['remaining_seats']
            );
        }
        echo '</div>';
    }
}
```

---

## 3. INTÉGRATION AVEC LE FUTUR `cgt-wp-mailer` (ROUNDCUBE / NEWSLETTERS)

`cgt-wp-mailer` doit lire les prochains évènements **en lecture seule** via `CGT_Cal_Event_Service::get_upcoming_events()` ou `CGT_Cal_Event_Service::query_events()` (zéro requête SQL directe sur `wp_posts`/`wp_postmeta`).

### Générateur de bloc HTML email compatible Roundcube / Thunderbird / Gmail

Roundcube et les webmails suppriment les `<style>` complexes, CSS Grid et Flexbox. Le snippet ci-dessous génère une carte **table-based à styles inline** directement à partir d'un `EventDto` :

```php
/**
 * Génère une carte HTML email (table-based inline CSS) compatible Roundcube pour un évènement.
 *
 * @param array<string, mixed> $event DTO issu de CGT_Cal_Event_Service::get_event_dto().
 */
function cgt_mailer_render_calendar_event_card( array $event ): string {
    $title      = esc_html( (string) ( $event['title'] ?? '' ) );
    $date_lbl   = esc_html( (string) ( $event['formatted_date_box']['date_label'] ?? '' ) );
    $time_lbl   = esc_html( (string) ( $event['formatted_date_box']['time_label'] ?? '' ) );
    $excerpt    = esc_html( (string) ( $event['excerpt'] ?? '' ) );
    $event_url  = esc_url( (string) ( $event['url'] ?? '' ) );
    $ics_url    = esc_url( (string) ( $event['ics_url'] ?? '' ) );
    $loc_name   = trim( (string) ( $event['location']['name'] ?? '' ) );
    $loc_addr   = trim( (string) ( $event['location']['address'] ?? '' ) );
    $loc_line   = esc_html( implode( ' — ', array_filter( array( $loc_name, $loc_addr ) ) ) );
    $accent     = esc_attr( (string) ( $event['cover_image']['fallback_color'] ?? '#d20012' ) );
    $aud_label  = esc_html( (string) ( $event['audience']['label'] ?? 'Public' ) );

    $reg_btn = '';
    if ( is_array( $event['registration'] ?? null ) && ! empty( $event['registration']['enabled'] ) && ! empty( $event['registration']['is_open'] ) ) {
        $reg_url = 'external' === (string) $event['registration']['mode']
            ? (string) $event['registration']['external_url']
            : (string) $event['url'];
        $reg_lbl = (string) $event['registration']['label'];
        $reg_btn = sprintf(
            '<a href="%s" style="display:inline-block;background:#d20012;color:#ffffff;text-decoration:none;font-weight:700;font-size:13px;padding:9px 16px;border-radius:6px;margin-right:8px;">%s</a>',
            esc_url( $reg_url ),
            esc_html( $reg_lbl )
        );
    }

    ob_start();
    ?>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border:1px solid #cbd5e1;border-left:5px solid <?php echo $accent; ?>;border-radius:8px;background:#ffffff;margin:0 0 14px 0;font-family:Arial,Helvetica,sans-serif;">
        <tr>
            <td style="padding:14px 16px;">
                <div style="font-size:12px;font-weight:700;color:#d20012;text-transform:uppercase;margin-bottom:4px;">
                    <?php echo $date_lbl; ?> • <?php echo $time_lbl; ?> • <?php echo $aud_label; ?>
                </div>
                <div style="font-size:17px;font-weight:700;color:#1a1a1a;margin-bottom:6px;">
                    <a href="<?php echo $event_url; ?>" style="color:#1a1a1a;text-decoration:none;"><?php echo $title; ?></a>
                </div>
                <?php if ( '' !== $loc_line ) : ?>
                    <div style="font-size:13px;color:#4a5568;margin-bottom:8px;">📍 <?php echo $loc_line; ?></div>
                <?php endif; ?>
                <?php if ( '' !== $excerpt ) : ?>
                    <div style="font-size:14px;line-height:1.45;color:#1a1a1a;margin-bottom:12px;"><?php echo $excerpt; ?></div>
                <?php endif; ?>
                <div>
                    <?php echo $reg_btn; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                    <a href="<?php echo $event_url; ?>" style="display:inline-block;border:1px solid #1a1a1a;color:#1a1a1a;text-decoration:none;font-weight:700;font-size:13px;padding:8px 14px;border-radius:6px;margin-right:8px;">Voir la fiche</a>
                    <a href="<?php echo $ics_url; ?>" style="display:inline-block;color:#4a5568;text-decoration:underline;font-size:12px;">Ajouter au calendrier (.ics)</a>
                </div>
            </td>
        </tr>
    </table>
    <?php
    return (string) ob_get_clean();
}

/**
 * Exemple d'utilisation dans cgt-wp-mailer pour insérer les 4 prochains rendez-vous :
 */
function cgt_mailer_build_upcoming_agenda_block( int $limit = 4 ): string {
    if ( ! class_exists( 'CGT_Cal_Event_Service' ) ) {
        return '';
    }
    $events = CGT_Cal_Event_Service::get_upcoming_events( $limit );
    if ( empty( $events ) ) {
        return '';
    }
    $html = '';
    foreach ( $events as $event ) {
        $html .= cgt_mailer_render_calendar_event_card( $event );
    }
    return $html;
}
```

---

## 4. INTÉGRATION AVEC `cgt-mobile-app` (ANDROID / KMP)

1. **Synchronisation :** utiliser le flux `GET /manifest` → `events_generation` → `GET /events` (1re synchro) → `GET /events/sync?since=...` (delta sync). Voir [`API_REST_CONTRACT.md`](API_REST_CONTRACT.md) pour les DTOs `@Serializable` complets.
2. **Topics Push :** récupérer les slugs depuis `manifest.types` (`greve-manifestation`, `assemblee-generale`, etc.) et passer `["all"]` ou la liste sélectionnée dans `POST /push/register`.
3. **Deep-linking notifications FCM :**
   - Canal Android requis : `cgt_events` (couleur `#d20012`).
   - Lire `RemoteMessage.data["event_id"]` ; si `> 0`, rafraîchir via `/events/sync` (ou `GET /events/{id}`) puis ouvrir l'écran détail de l'évènement.
4. **Inscriptions mobiles :** lorsque `event.registration?.enabled == true && event.registration.isOpen`, utiliser `event.registration.registrationUrl` (ou `event.registration.externalUrl`) — ou si `event.registration.source == "cgt-wp-sondages"` et `campaignSlug != null`, soumettre nativement via `POST /wp-json/ul-cgt/v1/sondages/{campaignSlug}/submit` avec `"source": "mobile"`.

---

## 5. ALERTES EXTERNES SOUVERAINES (NEXTCLOUD TALK / NTFY / UNIFIEDPUSH)

### 5.1 Option A — Via le connecteur Webhook HMAC-SHA256 natif

Dans **Calendrier > Réglages > Notifications Push**, activer le **Connecteur 2 : Webhook JSON signé** vers l'URL d'une passerelle intermédiaire (ex. script PHP/Node/Kotlin sur le serveur UL) qui vérifie `X-CGT-Signature` puis transmet vers **Nextcloud Talk** (`POST /ocs/v2.php/apps/spreed/api/v1/chat/{token}`) ou **ntfy**.

**Exemple minimal de récepteur PHP vérifiant `X-CGT-Signature` avant de poster sur Nextcloud Talk :**

```php
<?php
$rawBody   = file_get_contents( 'php://input' );
$signature = $_SERVER['HTTP_X_CGT_SIGNATURE'] ?? '';
$secret    = getenv( 'CGT_WEBHOOK_SECRET' );

$expected = 'sha256=' . hash_hmac( 'sha256', $rawBody, $secret );
if ( ! hash_equals( $expected, $signature ) ) {
    http_response_code( 403 );
    exit( 'Signature invalide' );
}

$payload = json_decode( $rawBody, true );
$message = sprintf(
    "**%s**\n%s\n%s",
    $payload['notification']['title'] ?? 'Nouveau rendez-vous',
    $payload['notification']['body'] ?? '',
    $payload['event']['url'] ?? ''
);
// Relayer $message vers l'API OCS Nextcloud Talk avec Bearer / Basic Auth bot.
```

### 5.2 Option B — Directement en WordPress lors de la publication d'un évènement

```php
add_action( 'transition_post_status', function ( string $new_status, string $old_status, WP_Post $post ): void {
    if ( 'cgt_event' !== $post->post_type || 'publish' !== $new_status || 'publish' === $old_status ) {
        return;
    }
    if ( ! class_exists( 'CGT_Cal_Event_Service' ) ) {
        return;
    }

    $event = CGT_Cal_Event_Service::get_event_dto( (int) $post->ID );
    if ( ! is_array( $event ) ) {
        return;
    }

    // Exemple : notifier un salon militant Nextcloud Talk de manière non bloquante
    wp_remote_post(
        'https://cloud.cgt-fha.fr/ocs/v2.php/apps/spreed/api/v1/chat/TOKEN_SALON',
        array(
            'timeout'  => 4,
            'blocking' => false,
            'headers'  => array(
                'OCS-APIRequest' => 'true',
                'Content-Type'   => 'application/json',
                'Authorization'  => 'Basic ' . base64_encode( 'bot-agenda:APP_PASSWORD' ),
            ),
            'body'     => wp_json_encode(
                array(
                    'message' => sprintf(
                        "📅 Nouvel évènement : %s (%s)\n%s",
                        $event['title'],
                        $event['formatted_date_box']['compact_label'],
                        $event['url']
                    ),
                )
            ),
        )
    );
}, 25, 3 );
```
